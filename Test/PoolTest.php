<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Plugin\Lookout\Net\AddressGuard;
use Kanboard\Plugin\Lookout\Net\Outside;
use Kanboard\Plugin\Lookout\Net\Pool;
use Kanboard\Plugin\Lookout\Net\Probe;
use Kanboard\Plugin\Lookout\Net\Resolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Net/AddressGuard.php';
require_once __DIR__ . '/../Net/Probe.php';
require_once __DIR__ . '/../Net/Pool.php';
require_once __DIR__ . '/../Net/Outside.php';
require_once __DIR__ . '/../Net/Resolver.php';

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
        $results = $this->check(['ok' => ['/ok', ['text' => 'Fine']], 'moved' => ['/moved'], 'broken' => ['/broken'], 'metadata' => ['/metadata']]);

        $this->assertSame([true, 200], [$results['ok']['ok'], $results['ok']['status']]);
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
        $this->assertSame(202, $this->check([['/most']])[0]['status'], 'the most the site ever saw at once');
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

        $this->assertSame('connect', $this->pool(port: $port)->run([$this->probe('/')])[0]['error']);
    }

    public function testReadsOnlyTheStartOfABigPage(): void
    {
        $before = memory_get_peak_usage();
        $result = $this->check([['/big']])[0];

        $this->assertSame([true, 200], [$result['ok'], $result['status']]);
        $this->assertLessThan(3_000_000, memory_get_peak_usage() - $before);
    }

    public function testWorkPastTheDeadlineIsLeftUnchecked(): void
    {
        $results = $this->pool()->run([$this->probe('/slow/300'), $this->probe('/slow/300'), $this->probe('/ok')], microtime(true) + 0.1);

        $this->assertSame([0, 1], array_keys($results), 'started work finishes, and the rest has no result');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function floods(): iterable
    {
        yield 'a small download that unpacks to a big page' => ['/bomb', true];
        yield 'a download that unpacks to nothing' => ['/hollow', true];
        yield 'headers without end' => ['/headers', false];
        yield 'big pages behind redirects' => ['/chain/0', true];
    }

    #[DataProvider('floods')]
    public function testAFloodIsCutOff(string $path, bool $ok): void
    {
        $before = memory_get_peak_usage();
        $result = $this->check([[$path, ['timeout' => 10]]])[0];

        $this->assertSame([$ok, $ok ? null : 'dropped'], [$result['ok'], $result['error']]);
        $this->assertLessThan(2_000, $result['ms'], 'ended by size, not by the clock');
        $this->assertLessThan(3_000_000, memory_get_peak_usage() - $before);
    }

    public function testAWebhooksAnswerIsNeitherKeptNorReadToTheEnd(): void
    {
        $send = static fn (string $path): bool => Outside::send(self::guard()->check('http://site.example' . $path), '{}', 5, [CURLOPT_CONNECT_TO => ['::127.0.0.1:' . self::$port]]);

        $this->assertTrue($send('/ok'));
        $this->assertFalse($send('/broken'));
        $this->assertFalse($send('/moved'), 'a redirect is not followed');
        $began = microtime(true);
        $this->assertTrue($send('/endless'), 'it was accepted, whatever comes after');
        $this->assertFalse($send('/headers'));
        $this->assertLessThan(2, microtime(true) - $began);
    }

    public function testAProjectThatStopsLosesOnlyItsOwnChecks(): void
    {
        $results = $this->pool(skip: static fn (int $key): bool => $key === 1)->run([$this->probe('/ok'), $this->probe('/ok'), $this->probe('/ok')]);

        $this->assertSame([0, 2], array_keys($results));
    }

    public function testANameThatCanNotBeLookedUpInTimeIsNotAnAnswer(): void
    {
        $guard = new AddressGuard([], static function (): array {
            usleep(150_000);

            return [];
        }, own: []);
        $slow = static fn (): Probe => new Probe(['url' => 'http://slow.example/'], $guard);

        $this->assertSame([], $this->pool()->run([$slow(), $slow()], microtime(true) + 0.1));
        $this->assertSame('dns', $this->pool()->run([$slow()], microtime(true) + 5)[0]['error']);
    }

    public function testNamesThatNeverAnswerHoldUpNobodyElse(): void
    {
        $names = proc_open([PHP_BINARY, __DIR__ . '/fixtures/names.php'], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        try {
            $resolver = new Resolver('nameserver 127.0.0.1', '', (int) fgets($pipes[1]));
            $guard = new AddressGuard([], $resolver->of(...), own: []);
            $probe = static fn (string $url, int $timeout = 10): Probe => new Probe(['url' => $url, 'timeout' => $timeout], $guard);
            $pool = new Pool(null, null, [CURLOPT_CONNECT_TO => ['::127.0.0.1:' . self::$port]], $resolver);

            $end = microtime(true) + 1;
            $resolver->begin($end);
            $results = $pool->run([...array_map(static fn (int $i): Probe => $probe("http://dead$i.example/"), range(1, 60)), 'fine' => $probe('http://s1.example/ok')], $end);
            $this->assertSame(['fine'], array_keys($results), 'and those there was no time for are not called broken');
            $this->assertTrue($results['fine']['ok']);

            $end = microtime(true) + 20;
            $resolver->begin($end);
            $results = $pool->run(['slow' => $probe('http://s2.example/slow/1500', 2), 'lost' => $probe('http://s3.example/lost'), 'lost too' => $probe('http://s4.example/lost')], $end);
            $this->assertTrue($results['slow']['ok'], 'a redirect to such a name takes no time from others under way');
            $this->assertSame(['dns', 'dns'], [$results['lost']['error'], $results['lost too']['error']]);
        } finally {
            proc_terminate($names);
            proc_close($names);
        }
    }

    public function testTheKillSwitchIsReadBeforeEveryRequest(): void
    {
        $asked = 0;
        $results = $this->pool(static function () use (&$asked): bool {
            return ++$asked > 1;
        })->run([$this->probe('/ok'), $this->probe('/ok'), $this->probe('/ok')]);

        $this->assertCount(1, $results);
    }

    public function testAStopHalfwayThroughARedirectLeavesNoVerdict(): void
    {
        $asked = 0;
        $results = $this->pool(static function () use (&$asked): bool {
            return ++$asked > 1;
        })->run([$this->probe('/moved')]);

        $this->assertSame([], $results);
    }

    /** @param array<array{0: string, 1?: array}> $paths */
    private function check(array $paths): array
    {
        return $this->pool()->run(array_map(fn (array $p): Probe => $this->probe($p[0], $p[1] ?? []), $paths));
    }

    /** This machine is never called, so the site gets a public address and curl is told where it really is. */
    private function pool(?\Closure $stopped = null, ?\Closure $skip = null, ?int $port = null): Pool
    {
        return new Pool($stopped, $skip, [CURLOPT_CONNECT_TO => ['::127.0.0.1:' . ($port ?? self::$port)]]);
    }

    private function probe(string $path, array $spec = []): Probe
    {
        return new Probe($spec + ['url' => 'http://site.example' . $path], self::guard());
    }

    private static function guard(): AddressGuard
    {
        return new AddressGuard([], static fn (): array => ['93.184.215.14'], own: []);
    }
}
