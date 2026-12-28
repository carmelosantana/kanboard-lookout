<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Plugin\Lookout\Model\Incidents;
use KanboardTests\units\Base;
use PDO;

require_once 'tests/units/Base.php';

/** Limits hold when many requests arrive at the same moment. Real processes on a real database, whichever one is under test. */
class RaceTest extends Base
{
    private const AT_ONCE = 12;

    private array $constants;
    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->constants = ['DB_DRIVER' => DB_DRIVER, 'DB_NAME' => DB_NAME, 'DB_HOSTNAME' => DB_HOSTNAME, 'DB_USERNAME' => DB_USERNAME, 'DB_PASSWORD' => DB_PASSWORD, 'DB_PORT' => DB_PORT, 'PLUGINS_DIR' => PLUGINS_DIR];
        if (DB_DRIVER === 'sqlite') { // the suite's own lives in memory, where no other process can reach it
            $this->file = tempnam(sys_get_temp_dir(), 'lookout');
            $this->constants['DB_FILENAME'] = $this->file;
        }
        $this->assertSame(['ready'], $this->race('prepare', 1));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->file === '' ? [] : ['', '-wal', '-shm'] as $end) {
            @unlink($this->file . $end);
        }
    }

    public function testNoLimitIsPassedAndNothingIsLost(): void
    {
        $added = array_filter($this->race('same'), static fn (string $r): bool => !str_contains($r, 'refused'));
        $this->assertCount(1, $added, 'one address, one monitor');
        $this->assertSame(1, $this->number("SELECT COUNT(*) FROM lookout_monitors WHERE host = 'same.example'"));

        $answers = $this->race('add');
        $this->assertCount(3, array_filter($answers, static fn (string $r): bool => str_starts_with($r, '{"id"')), implode(' ', $answers));
        $this->assertCount(self::AT_ONCE - 3, array_filter($answers, static fn (string $r): bool => $r === '{"refused":"full"}'));
        $this->assertSame(5, $this->number('SELECT COUNT(*) FROM lookout_monitors'));

        $this->assertCount(3, array_keys($this->race('test'), 'null', true), 'three tests in a minute');

        $this->assertCount(1, array_keys($this->race('first'), '1', true), 'one first check');

        for ($i = 2; $i < Incidents::NOTES; ++$i) {
            $this->pdo()->exec("INSERT INTO lookout_events (project_id, monitor_id, incident_id, at, kind, body) VALUES (1, 1, 1, 1, 'note', 'x')");
        }
        $this->assertCount(2, array_keys($this->race('note'), 'null', true), 'two notes were left');

        $this->race('choice');
        $saved = json_decode((string) $this->pdo()->query('SELECT settings FROM lookout_projects WHERE project_id = 1')->fetchColumn(), true);
        $this->assertSame([false, true, false, 7, [7], [7 => 'dns'], 'vault://1/url'], [$saved['task'], $saved['email'], $saved['footfall'], $saved['stopped'], $saved['left'], $saved['refused'], $saved['hook']], 'nobody undoes another\'s choice');

        $this->race('show');
        $this->assertSame(5, $this->number('SELECT COUNT(*) FROM lookout_shown WHERE page_id = 1'), 'an agent that shows five sites at once shows five');
        $this->race('column');
        $saved = json_decode((string) $this->pdo()->query('SELECT settings FROM lookout_projects WHERE project_id = 1')->fetchColumn(), true);
        $this->assertCount(4, $saved['stages'], 'every column kept what was said about it');

        $this->pdo()->exec("INSERT INTO lookout_pages (page_id, project_id, settings) VALUES (1, 1, '{\"reports\":true,\"form\":\"f\"}')");
        for ($i = 0; $i < 19; ++$i) {
            $this->pdo()->exec("INSERT INTO lookout_reports (project_id, page_id, secret_hash, at, state) VALUES (1, 1, 'h$i', " . time() . ", 'received')");
        }
        $taken = array_count_values($this->race('report', 30));
        $this->assertSame($this->number('SELECT COUNT(*) FROM lookout_reports'), 19 + ($taken['303'] ?? 0));
        $this->assertSame((int) $this->race('most', 1)[0], $this->number('SELECT COUNT(*) FROM lookout_reports'));
    }

    public function testNothingIsWrittenOnACardThatIsBeingMovedAway(): void
    {
        $this->assertSame(['ready'], $this->race('cards', 1));
        $cards = fn (): array => $this->pdo()->query('SELECT project_id, title, description FROM tasks ORDER BY id')->fetchAll(PDO::FETCH_NUM);
        $before = $cards();
        // One moves them all and takes its time. Meanwhile one links a report, one tells of a recovery and one takes a new report.
        $said = $this->race('moving', 4);
        $this->assertSame('303', $said[3]);
        $this->assertEquals(array_map(static fn (array $c): array => [2, $c[1], $c[2]], $before), $cards());
        $this->assertSame(0, $this->number('SELECT COUNT(*) FROM comments'));
        $this->assertSame(1, $this->number('SELECT COUNT(*) FROM lookout_reports WHERE id > 1 AND task_id IS NULL'), 'the new report does not keep it');
    }

    /** @return list<string> what each process printed */
    private function race(string $call, int $count = self::AT_ONCE): array
    {
        $at = microtime(true) + ($count > 1 ? 1.0 : 0);
        $running = [];
        for ($i = 0; $i < $count; ++$i) {
            $task = json_encode(['constants' => $this->constants, 'at' => $at, 'now' => (int) $at, 'call' => $call, 'with' => $i]);
            $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/racer.php', $task], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, getcwd());
            $running[] = [$process, $pipes];
        }

        return array_map(function (array $run): string {
            $said = stream_get_contents($run[1][1]);
            $wrong = stream_get_contents($run[1][2]);
            $this->assertSame(0, proc_close($run[0]), $said . $wrong);

            return $said;
        }, $running);
    }

    private function number(string $sql): int
    {
        return (int) $this->pdo()->query($sql)->fetchColumn();
    }

    private function pdo(): PDO
    {
        return DB_DRIVER === 'sqlite' ? new PDO('sqlite:' . $this->file) : $this->container['db']->getConnection();
    }
}
