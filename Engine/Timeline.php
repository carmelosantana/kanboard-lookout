<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Lookout\Engine;

/** Turns checks into time: how long a site was up, down or in maintenance. What is left over is unknown. */
final class Timeline
{
    /** A check speaks for at most this many intervals. One late run is normal; more means nobody looked. */
    private const REACH = 2;

    /**
     * @param list<array{0: int, 1: bool, 2?: bool}> $checks time, whether it was up, and whether it was in maintenance,
     *     oldest first. One from before $from may lead.
     * @return array{up_s: int, down_s: int, held_s: int}
     */
    public static function measure(array $checks, int $every, int $from, int $to): array
    {
        $sum = ['up_s' => 0, 'down_s' => 0, 'held_s' => 0];
        foreach ($checks as $i => [$at, $ok]) {
            $start = max($from, $at);
            $end = min($to, $checks[$i + 1][0] ?? $to, $at + self::REACH * $every);
            if ($end <= $start) {
                continue;
            }
            $sum[($checks[$i][2] ?? false) ? 'held_s' : ($ok ? 'up_s' : 'down_s')] += $end - $start;
        }

        return $sum;
    }

    /** 100% only when nothing was down. Null when nothing was checked. */
    public static function percent(int $up, int $down): ?string
    {
        if ($up + $down === 0) {
            return null;
        }
        if ($down === 0) {
            return '100%';
        }
        $value = 100 * $up / ($up + $down);
        if ($value > 99.9994) {
            return '>99.999%';
        }
        $digits = $value >= 99.995 ? 3 : 2;

        return rtrim(rtrim(number_format(floor($value * 10 ** $digits) / 10 ** $digits, $digits, '.', ''), '0'), '.') . '%';
    }

    /** The middle and the 95th percentile. @param list<int> $ms @return array{?int, ?int} */
    public static function speeds(array $ms): array
    {
        if ($ms === []) {
            return [null, null];
        }
        sort($ms);
        $at = static fn (float $share): int => $ms[max(0, (int) ceil($share * count($ms)) - 1)];

        return [$at(0.5), $at(0.95)];
    }
}
