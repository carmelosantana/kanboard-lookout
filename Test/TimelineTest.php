<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Plugin\Lookout\Engine\Timeline;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Engine/Timeline.php';

/** Uptime is measured in time, and time nobody checked is its own thing. */
class TimelineTest extends TestCase
{
    public function testACheckSpeaksForTheTimeUntilTheNextOne(): void
    {
        $sum = Timeline::measure([[0, true], [60, true], [120, false], [180, true]], 60, 0, 240);

        $this->assertSame(['up_s' => 180, 'down_s' => 60, 'held_s' => 0], $sum);
    }

    public function testAMissedRunIsUnknownNotUp(): void
    {
        // The scheduler stopped after 60 and came back at 600. One late check is fine; beyond that nobody knows.
        $sum = Timeline::measure([[0, true], [60, true], [600, true]], 60, 0, 660);

        $this->assertSame(240, $sum['up_s'], '0–60, 60–180 (two intervals) and 600–660');
        $this->assertSame(0, $sum['down_s']);
    }

    public function testCronJitterIsNotAGap(): void
    {
        $this->assertSame(121, Timeline::measure([[0, true], [61, true]], 60, 0, 121)['up_s']);
    }

    public function testMaintenanceIsHeldApart(): void
    {
        $sum = Timeline::measure([[0, true], [60, false, true], [120, false, true], [180, true]], 60, 0, 240);

        $this->assertSame(['up_s' => 120, 'down_s' => 0, 'held_s' => 120], $sum);
    }

    public function testACheckBeforeTheWindowReachesIntoIt(): void
    {
        $this->assertSame(30, Timeline::measure([[70, false], [130, true]], 60, 100, 160)['down_s']);
        $this->assertSame(['up_s' => 0, 'down_s' => 0, 'held_s' => 0], Timeline::measure([], 60, 0, 100));
        $this->assertSame(0, Timeline::measure([[200, true]], 60, 0, 100)['up_s'], 'nothing from the future');
    }

    public function testPercentNeverRoundsAnOutageAway(): void
    {
        $this->assertSame('100%', Timeline::percent(86400, 0));
        $this->assertSame('99.999%', Timeline::percent(2_592_000, 20));
        $this->assertSame('>99.999%', Timeline::percent(2_592_000, 1));
        $this->assertSame('99.86%', Timeline::percent(86280, 120));
        $this->assertSame('0%', Timeline::percent(0, 60));
        $this->assertNull(Timeline::percent(0, 0), 'never checked is not zero');
    }

    public function testMiddleAndSlowestResponse(): void
    {
        $this->assertSame([null, null], Timeline::speeds([]));
        $this->assertSame([5, 5], Timeline::speeds([5]));
        $this->assertSame([50, 95], Timeline::speeds(range(1, 100)));
    }
}
