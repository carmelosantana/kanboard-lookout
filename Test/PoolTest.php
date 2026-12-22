<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Plugin\Lookout\Net\AddressGuard;
use Kanboard\Plugin\Lookout\Net\Pool;
use Kanboard\Plugin\Lookout\Net\Probe;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Net/AddressGuard.php';
require_once __DIR__ . '/../Net/Probe.php';
require_once __DIR__ . '/../Net/Pool.php';

/** The pool against a real server on this machine. */
class PoolTest extends TestCase
{
    /** @var resource */
    private static $server;
    private static int $port;

    public static function setUpBeforeClass(): void
    {
        self::$server = proc_open([PHP_BINARY, __DIR__ . '/fixtures/site.php'], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::$port = (int) fgets($pipes[1]);
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
    }

    public function testReadsRealAnswers(): void
    {
        $results = $this->check(['ok' => ['/ok', ['title' => true]], 'moved' => ['/moved'], 'broken' => ['/broken'], 'metadata' => ['/metadata']]);

        $this->assertSame([true, 200, 'Fine'], [$results['ok']['ok'], $results['ok']['status'], $results['ok']['title']]);
        $this->assertGreaterThanOrEqual(0, $results['ok']['ms']);
        $this->assertSame([true, 200], [$results['moved']['ok'], $results['moved']['status']]);
        $this->assertStringEndsWith('/ok', $results['moved']['hops'][0]['to']);
        $this->assertSame([false, 502, 'status'], [$results['broken']['ok'], $results['broken']['status'], $results['broken']['error']]);
        $this->assertSame([false, 'blocked'], [$results['metadata']['ok'], $results['metadata']['error']]);
    }

    public function testRunsSideBySideButOnlyTwoPerAddress(): void
    {
        $results = $this->check(array_fill(0, 6, ['/slow/80']));

        $this->assertSame(array_fill(0, 6, true), array_column($results, 'ok'));
        $this->assertSame('2', $this->check([['/most', ['title' => true]]])[0]['title'], 'the most the site ever saw at once');
    }

    public function testASlowSiteTimesOutAlone(): void
    {
        $results = $this->check(['slow' => ['/slow/3000', ['timeout' => 1]], 'ok' => ['/ok']]);

        $this->assertSame([false, 'timeout'], [$results['slow']['ok'], $results['slow']['error']]);
        $this->assertTrue($results['ok']['ok']);
    }

    public function testNobodyListening(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $guard = new AddressGuard(['127.0.0.0/8'], null, [$port]);

        $this->assertSame('connect', (new Pool())->run([new Probe(['url' => "http://127.0.0.1:$port/"], $guard)])[0]['error']);
    }

    public function testReadsOnlyTheStartOfABigPage(): void
    {
        $before = memory_get_peak_usage();
        $result = $this->check([['/big', ['title' => true]]])[0];

        $this->assertSame([true, 200, 'Big page'], [$result['ok'], $result['status'], $result['title']]);
        $this->assertLessThan(3_000_000, memory_get_peak_usage() - $before);
    }

    public function testWorkPastTheDeadlineIsLeftUnchecked(): void
    {
        $results = (new Pool())->run([$this->probe('/slow/300'), $this->probe('/slow/300'), $this->probe('/ok')], microtime(true) + 0.1);

        $this->assertSame([0, 1], array_keys($results), 'started work finishes, and the rest has no result');
    }

    public function testTheKillSwitchIsReadBeforeEveryRequest(): void
    {
        $asked = 0;
        $results = (new Pool(static function () use (&$asked): bool {
            return ++$asked > 1;
        }))->run([$this->probe('/ok'), $this->probe('/ok'), $this->probe('/ok')]);

        $this->assertCount(1, $results);
    }

    public function testAStopHalfwayThroughARedirectLeavesNoVerdict(): void
    {
        $asked = 0;
        $results = (new Pool(static function () use (&$asked): bool {
            return ++$asked > 1;
        }))->run([$this->probe('/moved')]);

        $this->assertSame([], $results);
    }

    /** @param array<array{0: string, 1?: array}> $paths */
    private function check(array $paths): array
    {
        return (new Pool())->run(array_map(fn (array $p): Probe => $this->probe($p[0], $p[1] ?? []), $paths));
    }

    private function probe(string $path, array $spec = []): Probe
    {
        // The fixture sits on a private address, which a text check refuses, so its rules are in ProbeTest.
        return new Probe($spec + ['url' => 'http://127.0.0.1:' . self::$port . $path], new AddressGuard(['127.0.0.0/8'], null, [self::$port, 80]));
    }
}
