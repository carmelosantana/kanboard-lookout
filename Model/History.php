<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lookout\Engine\Timeline;

/** Checks over time: sums them into hours and days, forgets the old ones, and reads them back. */
final class History extends Base
{
    /** Sums every hour and day that has ended since the last run, then tidies up once an hour. */
    public function roll(int $now, int $deadline): void
    {
        $settings = $this->lookoutSettings;
        $done = $settings->kept('rolled_hour');
        $last = intdiv($now, 3600) * 3600 - 3600;
        if ($done >= $last) {
            return;
        }
        $from = $done === 0 ? $last : max($done + 3600, $last - $settings->limit('keep_checks') * 86400);
        for ($hour = $from; $hour <= $last; $hour += 3600) {
            if (($this->lookoutClock)() >= $deadline) {
                return; // the next run goes on from here
            }
            $this->sum('lookout_hours', 'hour', $hour, 3600);
            if (($hour + 3600) % 86400 === 0) {
                $this->sum('lookout_days', 'day', $hour + 3600 - 86400, 86400);
            }
            $settings->keep('rolled_hour', $hour);
        }
        $this->prune($now);
    }

    private function sum(string $table, string $column, int $from, int $length): void
    {
        $this->db->startTransaction();
        foreach ($this->db->table(Monitors::TABLE)->eq('kind', 'web')->columns('id', 'every_s')->findAll() as $monitor) {
            $sum = $this->measure((int) $monitor['id'], (int) $monitor['every_s'], $from, $from + $length);
            if ($sum !== null) {
                $this->db->table($table)->eq('monitor_id', $monitor['id'])->eq($column, $from)->remove();
                $this->db->table($table)->insert(['monitor_id' => $monitor['id'], $column => $from] + $sum);
            }
        }
        $this->db->closeTransaction();
    }

    /** @return array{up_s: int, down_s: int, held_s: int, checks: int, ms_mid: ?int, ms_high: ?int}|null */
    private function measure(int $id, int $every, int $from, int $to): ?array
    {
        $checks = $this->db->table('lookout_checks')->eq('monitor_id', $id)->gte('at', $from - 2 * $every)->lt('at', $to)->asc('at')->columns('at', 'ok', 'held', 'ms')->findAll();
        $inside = array_filter($checks, static fn (array $c): bool => $c['at'] >= $from);
        $sum = Timeline::measure(array_map(static fn (array $c): array => [(int) $c['at'], (bool) $c['ok'], (bool) $c['held']], $checks), $every, $from, $to);
        if (array_sum($sum) === 0) {
            return null;
        }
        [$mid, $high] = Timeline::speeds(array_values(array_map(static fn (array $c): int => (int) $c['ms'], array_filter($inside, static fn (array $c): bool => (bool) $c['ok'] && $c['ms'] !== null))));

        return $sum + ['checks' => count($inside), 'ms_mid' => $mid, 'ms_high' => $high];
    }

    private function prune(int $now): void
    {
        $settings = $this->lookoutSettings;
        $year = $now - $settings->limit('keep_days') * 86400;
        $this->db->table('lookout_checks')->lt('at', $now - $settings->limit('keep_checks') * 86400)->remove();
        $this->db->table('lookout_hours')->lt('hour', $now - $settings->limit('keep_hours') * 86400)->remove();
        $this->db->table('lookout_days')->lt('day', $year)->remove();
        // What a person wrote about stays, and so do the outages that say when it was.
        $written = $this->db->table(Issues::TABLE)->columns('id')->beginOr()->neq('shown', 0)->neq('title', '')->closeOr();
        $this->db->table(Incidents::TABLE)->notNull('ended_at')->lt('ended_at', $year)
            ->notInSubquery('id', $this->db->table('lookout_issue_incidents')->columns('incident_id')->inSubquery('issue_id', $written))->remove();
        $this->db->table(Events::TABLE)->lt('at', $year)->remove();
        $this->db->table(Reports::TABLE)->lt('at', $year)->remove(); // the card stays
        $this->db->table('lookout_outbox')->notNull('sent_at')->lt('sent_at', $year)->remove();
    }

    /**
     * How long each monitor was up over the last $length seconds. `known` is the share of that time anyone looked.
     *
     * @param list<int> $ids
     * @return array<int, array{up_s: int, down_s: int, held_s: int, percent: ?string, known: float}>
     */
    public function availability(array $ids, int $length, int $now): array
    {
        $zero = ['up_s' => 0, 'down_s' => 0, 'held_s' => 0];
        $sums = array_fill_keys($ids, $zero);
        if ($ids === []) {
            return [];
        }
        // Days where they are whole, hours after that, and the checks themselves for the hours not summed yet and for what
        // comes before the first whole one. Where those checks are gone, the window starts at the first whole part.
        $settings = $this->lookoutSettings;
        $byDay = $length > $settings->limit('keep_hours') * 86400;
        $from = $now - $length;
        $whole = (int) ceil($from / ($byDay ? 86400 : 3600)) * ($byDay ? 86400 : 3600);
        $open = max($from, min(intdiv($now, 3600) * 3600, $settings->kept('rolled_hour') + 3600));
        $first = $length <= $settings->limit('keep_checks') * 86400 && $whole < $open;
        $cut = $byDay ? intdiv($open, 86400) * 86400 : $whole;
        foreach ([['lookout_days', 'day', $whole, $cut], ['lookout_hours', 'hour', $cut, $open]] as [$table, $column, $start, $end]) {
            if ($start < $end) {
                foreach ($this->db->table($table)->in('monitor_id', $ids)->gte($column, $start)->lt($column, $end)->findAll() as $row) {
                    foreach ($zero as $part => $_) {
                        $sums[$row['monitor_id']][$part] += (int) $row[$part];
                    }
                }
            }
        }
        foreach ($this->db->table(Monitors::TABLE)->in('id', $ids)->columns('id', 'every_s')->findAll() as $monitor) {
            foreach ([[$open, $now], ...($first ? [[$from, $whole]] : [])] as [$start, $end]) {
                foreach (array_intersect_key($this->measure((int) $monitor['id'], (int) $monitor['every_s'], $start, $end) ?? $zero, $zero) as $part => $seconds) {
                    $sums[$monitor['id']][$part] += $seconds;
                }
            }
        }
        $length = $first || $whole >= $open ? $length : $now - $whole;

        return array_map(static fn (array $s): array => $s + ['percent' => Timeline::percent($s['up_s'], $s['down_s']), 'known' => min(1.0, (float) (array_sum($s) / $length))], $sums);
    }

    /** The last checks of each monitor, oldest first, for the strip of beats. @return array<int, list<array>> */
    public function beats(array $ids, int $count): array
    {
        $beats = [];
        foreach ($ids as $id) {
            $beats[$id] = array_reverse($this->db->table('lookout_checks')->eq('monitor_id', $id)->desc('at')->limit($count)->columns('at', 'ok', 'held', 'ms', 'status', 'error')->findAll());
        }

        return $beats;
    }

    /**
     * Response time in even steps, at most about 120 of them. A step nobody checked has no time.
     *
     * @return list<array{at: int, ms: ?int, high: ?int, failed: int}>
     */
    public function series(array $monitor, int $length, int $now): array
    {
        $every = (int) $monitor['every_s'];
        $from = $now - $length;
        if ($length > 2 * 86400) {
            [$table, $column, $step] = $length > $this->lookoutSettings->limit('keep_hours') * 86400 ? ['lookout_days', 'day', 86400] : ['lookout_hours', 'hour', 3600];
            $points = [];
            foreach ($this->db->table($table)->eq('monitor_id', $monitor['id'])->gte($column, $from)->asc($column)->findAll() as $row) {
                $points[intdiv((int) $row[$column] - $from, $step)][] = ['ms' => $row['ms_mid'], 'high' => $row['ms_high'], 'failed' => (int) ((int) $row['down_s'] > 0)];
            }
            $group = max(1, (int) ceil($length / $step / 120));
        } else {
            $step = max($every, 60 * (int) ceil($length / 120 / 60));
            $points = [];
            foreach ($this->db->table('lookout_checks')->eq('monitor_id', $monitor['id'])->gte('at', $from)->lt('at', $now)->asc('at')->findAll() as $row) {
                $points[intdiv((int) $row['at'] - $from, $step)][] = ['ms' => $row['ok'] ? $row['ms'] : null, 'high' => $row['ok'] ? $row['ms'] : null, 'failed' => (int) !$row['ok']];
            }
            $group = 1;
        }
        $series = [];
        for ($i = 0; $i * $step < $length; $i += $group) {
            $rows = array_merge(...array_values(array_intersect_key($points, array_flip(range($i, $i + $group - 1)))));
            $ms = array_map(intval(...), array_values(array_filter(array_column($rows, 'ms'), static fn ($v): bool => $v !== null)));
            $high = array_filter(array_column($rows, 'high'), static fn ($v): bool => $v !== null);
            $series[] = ['at' => $from + $i * $step, 'ms' => Timeline::speeds($ms)[0], 'high' => $high === [] ? null : (int) max($high), 'failed' => array_sum(array_column($rows, 'failed'))];
        }

        return $series;
    }

    /** One entry for each of the last days, UTC. A day without checks is null. @return array<int, ?array> */
    public function days(int $id, int $count, int $now): array
    {
        $today = intdiv($now, 86400) * 86400;
        $days = array_fill_keys(range($today - ($count - 1) * 86400, $today, 86400), null);
        foreach ($this->db->table('lookout_days')->eq('monitor_id', $id)->gte('day', array_key_first($days))->findAll() as $row) {
            $days[(int) $row['day']] = array_map(intval(...), array_intersect_key($row, ['up_s' => 1, 'down_s' => 1, 'held_s' => 1]));
        }
        $monitor = $this->lookoutMonitors->find($id);
        $days[$today] = $monitor === null ? null : $this->measure($id, (int) $monitor['every_s'], $today, $now);

        return $days;
    }
}
