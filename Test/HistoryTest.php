<?php

namespace Kanboard\Plugin\Lookout\Test;

require_once __DIR__ . '/LookoutTestCase.php';

class HistoryTest extends LookoutTestCase
{
    private const HOUR = self::NOW - self::NOW % 3600;

    public function testAFinishedHourIsSummedUpOnce(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $this->checks($id, self::HOUR, 60, fn (int $i): bool => $i < 45);
        $this->roll(self::HOUR + 3600);
        $this->roll(self::HOUR + 3700);

        $rows = $this->container['db']->table('lookout_hours')->findAll();
        $this->assertCount(1, $rows);
        $this->assertSame([self::HOUR, 2700, 900, 0, 60], array_map(intval(...), [$rows[0]['hour'], $rows[0]['up_s'], $rows[0]['down_s'], $rows[0]['held_s'], $rows[0]['checks']]));
        $this->assertSame([122, 142], [(int) $rows[0]['ms_mid'], (int) $rows[0]['ms_high']]);
    }

    public function testHoursMissedWhileNothingRanAreCaughtUpAndADayIsClosed(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $day = self::NOW - self::NOW % 86400;
        $this->checks($id, $day, 60 * 24, fn (int $i): bool => $i >= 60);
        $this->container['lookoutSettings']->keep('rolled_hour', $day - 3600);
        $this->roll($day + 86400 + 60);

        $this->assertSame(24, $this->container['db']->table('lookout_hours')->count());
        $sum = $this->container['db']->table('lookout_days')->findOne();
        $this->assertSame([$day, 82800, 3600], array_map(intval(...), [$sum['day'], $sum['up_s'], $sum['down_s']]));
    }

    public function testOldRowsGoAndOpenIncidentsStay(): void
    {
        $db = $this->container['db'];
        $project = $this->project();
        $id = $this->site($project, 'shop.example');
        $old = self::NOW - 15 * 86400;
        $this->checks($id, $old, 3, fn (): bool => true);
        $this->checks($id, self::NOW - 60, 1, fn (): bool => true);
        $db->table('lookout_hours')->insert(['monitor_id' => $id, 'hour' => self::NOW - 91 * 86400]);
        $db->table('lookout_days')->insert(['monitor_id' => $id, 'day' => self::NOW - 401 * 86400]);
        foreach ([null, self::NOW - 401 * 86400] as $ended) {
            $db->table('lookout_incidents')->insert(['project_id' => $project, 'monitor_id' => $id, 'started_at' => 1, 'confirmed_at' => 1, 'ended_at' => $ended]);
        }
        $this->roll(self::NOW);

        $this->assertCount(1, $this->rows('checks'));
        $this->assertSame([0, 0], [$db->table('lookout_hours')->lt('hour', self::NOW - 90 * 86400)->count(), $db->table('lookout_days')->count()]);
        $this->assertCount(1, $this->rows('incidents'));
        $this->assertNull($this->rows('incidents')[0]['ended_at']);
    }

    public function testAvailabilityCountsUnknownTimeApartAndIncludesTheOpenHour(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $this->checks($id, self::HOUR - 3600, 30, fn (int $i): bool => $i !== 0);
        $this->roll(self::HOUR);
        $this->checks($id, self::HOUR, 10, fn (): bool => true);

        $sum = $this->container['lookoutHistory']->availability([$id], 86400, self::HOUR + 600)[$id];
        $this->assertSame(60, $sum['down_s']);
        $this->assertSame(29 * 60 + 60 + 600, $sum['up_s'], 'a check speaks for two intervals at most');
        $this->assertSame('97.56%', $sum['percent']);
        $this->assertLessThan(0.1, $sum['known'], 'most of the day was never checked');
    }

    /** A window rarely starts on the hour, and what was checked before the first whole one counts too. */
    public function testAWindowThatStartsWithinAnHourLosesNothing(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $now = self::HOUR + 720;
        $this->checks($id, $now - 25 * 3600, 25 * 60, fn (int $i): bool => $i >= 60 && $i !== 70);
        $this->container['lookoutSettings']->keep('rolled_hour', self::HOUR - 26 * 3600);
        $this->roll($now);

        $day = $this->container['lookoutHistory']->availability([$id], 86400, $now)[$id];
        $this->assertSame([86340, 60, 1.0], [$day['up_s'], $day['down_s'], $day['known']]);

        // Past the days that keep every check only whole hours are left, so the share is of those.
        $this->container['db']->table('lookout_hours')->insert(['monitor_id' => $id, 'hour' => self::HOUR - 30 * 86400 + 3600, 'up_s' => 3600]);
        $month = $this->container['lookoutHistory']->availability([$id], 30 * 86400, $now)[$id];
        $this->assertEqualsWithDelta((25 * 3600 + 3600) / (30 * 86400 - 2880), $month['known'], .0001);
    }

    public function testBeatsAreTheLatestChecksOldestFirst(): void
    {
        $project = $this->project();
        $one = $this->site($project, 'a.example');
        $two = $this->site($project, 'b.example');
        $this->checks($one, self::HOUR, 70, fn (int $i): bool => $i !== 69);
        $beats = $this->container['lookoutHistory']->beats([$one, $two], 60);

        $this->assertCount(60, $beats[$one]);
        $this->assertSame([self::HOUR + 600, self::HOUR + 69 * 60], [(int) $beats[$one][0]['at'], (int) $beats[$one][59]['at']]);
        $this->assertSame(0, (int) $beats[$one][59]['ok']);
        $this->assertSame([], $beats[$two]);
    }

    public function testTheSeriesLeavesGapsWhereNothingWasChecked(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $this->checks($id, self::HOUR, 5, fn (): bool => true);
        $this->checks($id, self::HOUR + 1800, 5, fn (int $i): bool => $i !== 2);

        $series = $this->container['lookoutHistory']->series($this->monitor($id), 3600, self::HOUR + 3600);
        $this->assertSame(self::HOUR, $series[0]['at']);
        $this->assertNotNull($series[0]['ms']);
        $gap = array_filter($series, static fn (array $p): bool => $p['ms'] === null);
        $this->assertNotEmpty($gap);
        $this->assertSame(1, array_sum(array_column($series, 'failed')));
    }

    private function roll(int $now): void
    {
        $this->container['lookoutHistory']->roll($now, $now + 55);
    }

    private function checks(int $id, int $from, int $count, \Closure $ok): void
    {
        $db = $this->container['db'];
        $db->startTransaction();
        for ($i = 0; $i < $count; ++$i) {
            $db->table('lookout_checks')->insert(['monitor_id' => $id, 'at' => $from + 60 * $i, 'ok' => (int) $ok($i), 'ms' => $ok($i) ? 100 + $i : null]);
        }
        $db->closeTransaction();
    }
}
