<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Plugin\Lookout\Net\Resolver;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Net/Resolver.php';

/** Against a real name server on this machine. */
class ResolverTest extends TestCase
{
    /** @var resource */
    private static $server;
    private static int $port;

    public static function setUpBeforeClass(): void
    {
        self::$server = proc_open([PHP_BINARY, __DIR__ . '/fixtures/names.php'], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::$port = (int) fgets($pipes[1]);
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
    }

    public function testFindsEveryAddressOfAName(): void
    {
        $found = $this->resolver()->of('both.example');
        sort($found);

        $this->assertSame(['2606:4700::1111', '93.184.215.14', '93.184.215.15'], $found);
        $this->assertSame(['93.184.215.30'], $this->resolver()->of('alias.example'), 'behind another name');
        $this->assertSame([], $this->resolver()->of('gone.example'));
        $this->assertSame(['93.184.215.20'], $this->resolver()->of('flaky.example'), 'asked again when a packet is lost');
    }

    public function testAForgedAnswerIsIgnored(): void
    {
        $this->assertSame(['93.184.215.30'], $this->resolver()->of('forged.example'));
    }

    public function testShortNamesUseTheSearchListAndTheHostsFileComesFirst(): void
    {
        $this->assertSame(['93.184.215.20'], $this->resolver()->of('nas'));
        $this->assertSame(['10.0.0.9'], $this->resolver("127.0.0.1 localhost\n10.0.0.9 printer both.example # office")->of('both.example'));
    }

    public function testManyNamesShareOneWaitAndADeadOneEndsInTime(): void
    {
        $names = array_map(static fn (int $i): string => "s$i.example", range(1, 150));
        $began = microtime(true);
        $found = $this->resolver()->many([...$names, 'dead.example']);

        $this->assertCount(150, array_filter($found));
        $this->assertSame([], $found['dead.example']);
        $this->assertLessThan(Resolver::SECONDS + 1, microtime(true) - $began);
    }

    public function testNothingLastsBeyondTheDeadline(): void
    {
        $resolver = $this->resolver();
        $began = microtime(true);
        $resolver->begin($began + 0.3, ['dead.example', 'both.example']);
        $this->assertSame([], $resolver->of('dead.example'), 'known to be dead by now, so it is not asked for again');
        $this->assertCount(3, $resolver->of('both.example'));
        $this->assertSame([], $resolver->of('gone.example'));
        $this->assertLessThan(0.8, microtime(true) - $began);

        usleep(300_000);
        $this->assertSame([], $resolver->of('s1.example'), 'the time is up');
        $resolver->end();
        $this->assertSame(['93.184.215.20'], $resolver->of('s1.example'));
    }

    public function testAMalformedAnswerIsNoAnswer(): void
    {
        $head = pack('n6', 7, 0x8180, 1, 1, 0, 0);
        foreach (['', 'x', $head, $head . "\xc0\x0c\0\x01\0\x01", $head . "\x3fabc", $head . "\x01a\0\0", substr_replace($head, "\0\0", 2, 2) . "\x01a\0\0\x01\0\x01"] as $packet) {
            $this->assertNull(Resolver::answer($packet), bin2hex($packet));
        }
        $good = $head . "\x01a\0\0\x01\0\x01\xc0\x0c" . pack('nnNn', 1, 1, 60, 4) . "\x5d\xb8\xd7\x0e";
        $this->assertSame(['93.184.215.14'], Resolver::answer($good)['ips']);
        for ($cut = strlen($good) - 1; $cut > 0; --$cut) {
            $this->assertSame([], Resolver::answer(substr($good, 0, $cut))['ips'] ?? []);
        }
        mt_srand(3);
        for ($i = 0; $i < 3000; ++$i) {
            $bad = $good;
            $bad[mt_rand(0, strlen($bad) - 1)] = chr(mt_rand(0, 255));
            Resolver::answer($bad);
        }
    }

    private function resolver(string $hosts = ''): Resolver
    {
        return new Resolver("nameserver 127.0.0.1\nsearch lan.example\n", $hosts, self::$port);
    }
}
