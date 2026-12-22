<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Plugin\Lookout\Engine\Judge;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Engine/Judge.php';

class JudgeTest extends TestCase
{
    public function testStates(): void
    {
        $this->assertSame(['up', 'up', 'up', 'up'], array_map(fn (string $s): string => Judge::next($s, true), ['new', 'up', 'again', 'down']));
        $this->assertSame(['new', 'again', 'down', 'down'], array_map(fn (string $s): string => Judge::next($s, false), ['new', 'up', 'again', 'down']));
    }

    public function testRunsStayOnTheirIntervalAndSpreadOut(): void
    {
        $this->assertSame(1_800_000_060, Judge::nextAt(1_800_000_001, 60, 7));
        $this->assertSame(1_800_000_060, Judge::nextAt(1_800_000_000, 60, 7));
        $times = array_map(fn (int $id): int => Judge::nextAt(1_800_000_000, 300, $id), range(1, 5));
        $this->assertCount(5, array_unique($times));
        foreach ($times as $at) {
            $this->assertSame(0, $at % 60);
            $this->assertTrue($at > 1_800_000_000 && $at <= 1_800_000_300);
        }
    }

    public function testOurOwnOutageNeedsThreeAddressesAndMoreThanHalf(): void
    {
        $r = fn (string $ip, ?string $error): array => ['ip' => $ip, 'error' => $error];
        $this->assertTrue(Judge::ours([$r('1', 'timeout'), $r('2', 'dns'), $r('3', null)]));
        $this->assertFalse(Judge::ours([$r('1', 'timeout'), $r('2', 'dns')]));
        $this->assertFalse(Judge::ours([$r('1', 'timeout'), $r('2', 'status'), $r('3', null)]), 'an answer proves the network works');
        $this->assertFalse(Judge::ours([$r('1', 'timeout'), $r('1', 'timeout'), $r('1', 'timeout'), $r('2', null)]));
        $this->assertFalse(Judge::ours([$r('1', 'timeout'), $r('2', 'timeout'), $r('3', null), $r('4', null)]), 'exactly half is not more than half');
    }
}
