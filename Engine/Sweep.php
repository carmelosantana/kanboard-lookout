<?php

namespace Kanboard\Plugin\Lookout\Engine;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lookout\Model\Monitors;
use Throwable;

/** One run: ask everything that is due, ask again where it failed, record what changed, then send what is owed. */
final class Sweep extends Base
{
    /** Longer than this without a run, and the server may have been off. */
    private const GAP = 180;
    private const WITNESSES = 5;
    /** Seconds of a run kept for the alerts: a fifth of it, within these. */
    private const FOR_ALERTS = [3, 10];

    /** @return array{status: 'done'|'more'|'failed', summary: string} */
    public function run(int $deadline, string $trigger): array
    {
        $settings = $this->lookoutSettings;
        $now = $this->now();
        $last = $settings->kept('ran_at');
        $settings->keep('ran_at', $now);
        if ($last > 0 && $now - $last > self::GAP) {
            // Jobs could not reach a server that was off. They get their grace again.
            $this->db->execute("UPDATE lookout_monitors SET next_at = ? + grace_s WHERE kind = 'beat' AND state = 'up' AND next_at < ? + grace_s", [$now, $now]);
        }

        // What an earlier run had no time for goes first, because slow sites could use up the time again.
        $length = max(0, $deadline - $now);
        $this->lookoutAlerts->catchUp($now, $now + intdiv($length, 2));
        $checked = 0;
        if ($settings->stoppedAt('checks') === 0) {
            $end = $deadline - max(self::FOR_ALERTS[0], min(self::FOR_ALERTS[1], intdiv($length, 5)));
            $this->lookoutSites->sync($now, $end);
            $checked = $this->check($this->due($now), $end, $trigger === 'cli');
            $this->lookoutBeats->overdue($this->now());
        }
        $this->lookoutAlerts->run($this->now(), $deadline);
        $this->lookoutHistory->roll($this->now(), $deadline);

        return ['status' => 'done', 'summary' => $settings->stoppedAt('checks') > 0 ? e('Stopped by the administrator') : e('%d checked', $checked)];
    }

    /**
     * Asks each monitor once, and with $wait a second time where the first answer was a failure.
     *
     * @param list<array> $monitors
     * @return int how many got an answer
     */
    public function check(array $monitors, int $deadline, bool $wait): int
    {
        $round = $this->ask($monitors, $deadline);
        $ours = $this->ours($monitors, $round, $deadline);
        $again = [];
        foreach ($monitors as $i => $monitor) {
            if (isset($round[$i]) && $this->record($monitor, $round[$i], $ours) === 'again') {
                $again[] = (int) $monitor['id'];
            }
        }
        if ($again !== [] && $wait && $deadline - $this->now() > Judge::RECHECK) {
            ($this->lookoutSleep)(Judge::RECHECK);
            $monitors = array_values(array_filter(array_map($this->lookoutMonitors->find(...), $again), static fn (?array $m): bool => $m !== null && $m['state'] === 'again' && $m['paused_at'] === null));
            foreach ($this->ask($monitors, $deadline) as $i => $result) {
                $this->record($monitors[$i], $result, false);
            }
        }

        return count($round);
    }

    /** @return list<array> */
    private function due(int $now): array
    {
        $due = $this->db->table(Monitors::TABLE)->columns(Monitors::TABLE . '.*')->join('projects', 'id', 'project_id')
            ->eq('projects.is_active', 1)->eq(Monitors::TABLE . '.kind', 'web')->isNull(Monitors::TABLE . '.paused_at')->lte(Monitors::TABLE . '.next_at', $now)
            ->asc(Monitors::TABLE . '.next_at')->asc(Monitors::TABLE . '.id')->limit($this->lookoutSettings->limit('per_minute') + 500)->findAll();
        $stopped = [];
        $due = array_filter($due, function (array $m) use (&$stopped): bool {
            return !($stopped[$m['project_id']] ??= $this->lookoutSettings->project((int) $m['project_id'])['stopped'] > 0);
        });

        return array_slice(array_values($due), 0, $this->lookoutSettings->limit('per_minute'));
    }

    /**
     * One request for every address and set of options, however many monitors want it. Every check there is comes
     * through here, so this is where a stopped or closed project drops out. The pool looks again before each request.
     *
     * @return array<int, array> results by position in $monitors. A monitor without one was not checked.
     */
    private function ask(array $monitors, int $deadline): array
    {
        $specs = $wanted = $results = [];
        $may = [];
        foreach ($monitors as $i => $monitor) {
            $project = (int) $monitor['project_id'];
            if (!($may[$project] ??= $this->lookoutSettings->mayCheck($project))) {
                continue;
            }
            $options = Monitors::options($monitor);
            $key = md5($monitor['url'] . "\n" . json_encode($options) . ($options['headers'] === [] ? '' : "\n" . $monitor['project_id']));
            $wanted[$key][] = $i;
            if (!array_key_exists($key, $specs)) {
                try {
                    $specs[$key] = ['url' => $monitor['url'], 'headers' => $this->lookoutSecrets->headers($monitor), 'projects' => []] + $options;
                } catch (Throwable) {
                    $specs[$key] = null;
                }
            }
            if ($specs[$key] !== null && !in_array($project, $specs[$key]['projects'], true)) {
                $specs[$key]['projects'][] = $project;
            }
        }
        $answers = array_filter($specs) === [] ? [] : ($this->lookoutAsk)(array_filter($specs), $deadline);
        foreach ($wanted as $key => $list) {
            $answer = $specs[$key] === null ? ['ok' => false, 'error' => 'headers', 'status' => 0, 'ms' => null, 'cert_until' => null, 'hops' => [], 'ip' => null] : $answers[$key] ?? null;
            if ($answer !== null) {
                $results += array_fill_keys($list, $answer);
            }
        }

        return $results;
    }

    /** Whether the silence is ours. When too few sites were due to tell, a few others are asked as witnesses. */
    private function ours(array $monitors, array $round, int $deadline): bool
    {
        $silent = array_filter($round, static fn (array $r): bool => Judge::silent($r['error']));
        $since = $this->lookoutSettings->kept('ours_since');
        if ($silent === []) {
            if ($since > 0 && array_filter(array_column($round, 'ok')) !== []) {
                $this->isBack($since);
            }

            return false;
        }
        $evidence = array_values(array_filter($round, static fn (int $i): bool => $monitors[$i]['state'] === 'up', ARRAY_FILTER_USE_KEY));
        if (count(array_unique(array_column($evidence, 'ip'))) < 3) {
            $others = $this->db->table(Monitors::TABLE)->eq('kind', 'web')->eq('state', 'up')->isNull('paused_at')->isNull('error')
                ->notIn('host', array_values(array_unique(array_column($monitors, 'host'))))->desc('checked_at')->limit(self::WITNESSES)->findAll();
            $evidence = [...$evidence, ...array_values($this->ask($others, $deadline))];
        }
        $ours = Judge::ours($evidence);
        if ($ours && $since === 0) {
            $this->lookoutSettings->keep('ours_since', $this->now());
            $this->logger->warning('Lookout: most addresses went silent at once, so nothing is marked down until our own network answers.');
        } elseif (!$ours && $since > 0) {
            $this->isBack($since);
        }

        return $ours;
    }

    /** The next alerts tell the administrators. */
    private function isBack(int $since): void
    {
        foreach (['ours_from' => $since, 'ours_until' => $this->now(), 'ours_told' => 0, 'ours_since' => 0] as $name => $value) {
            $this->lookoutSettings->keep($name, $value);
        }
    }

    /** Writes one answer down. Returns the monitor's state after it. */
    private function record(array $monitor, array $result, bool $ours): string
    {
        $id = (int) $monitor['id'];
        $at = $this->now();
        $every = (int) $monitor['every_s'];
        $state = $monitor['state'];
        $next = Judge::nextAt($at, $every, $id);
        $refused = Judge::refused($result, $this->lookoutSettings->stoppedAt('private') > 0);
        if ($refused || ($ours && Judge::silent($result['error']))) {
            $this->lookoutMonitors->update($monitor, ['error' => $refused ? $result['error'] : 'unchecked', 'next_at' => $next]);

            return $state;
        }

        $ok = $result['ok'];
        $held = (int) $monitor['held_until'] > $at;
        $since = (int) $monitor['state_since'];
        $to = $state;
        if ($ok || !$held) {
            // A first failure too long ago proves nothing about now, and one a moment ago is not a second look yet.
            $from = $state === 'again' && $at - $since > 2 * max(60, $every) ? 'up' : $state;
            $to = !$ok && $from === 'again' && $at - $since < Judge::RECHECK ? 'again' : Judge::next($from, $ok);
            $fresh = $to !== $from || $from !== $state;
        }

        $this->db->startTransaction();
        $changed = $this->db->execute('UPDATE lookout_monitors SET state = ?, state_since = ?, checked_at = ?, next_at = ?, ms = ?, status = ?, error = ?, cert_until = ? WHERE id = ? AND state = ? AND (checked_at IS NULL OR checked_at < ?)', [
            $to, $fresh ?? false ? $at : $since, $at, $to === 'again' ? $at + Judge::RECHECK : $next, $result['ms'], $result['status'] ?: null, $result['error'],
            $result['cert_until'] ?? ($ok ? null : $monitor['cert_until']), $id, $state, $at,
        ])->rowCount();
        if ($changed === 1) {
            $this->db->table('lookout_checks')->insert(['monitor_id' => $id, 'at' => $at, 'ok' => (int) $ok, 'held' => (int) $held, 'ms' => $result['ms'], 'status' => $result['status'] ?: null, 'error' => $result['error']]);
            if ($ok) {
                $this->lookoutMonitors->update($monitor, ['good_at' => $at, 'good_ms' => $result['ms']]);
            }
            if ($to === 'down' && $state !== 'down') {
                $this->lookoutIncidents->open($monitor, $since, $at, $result['error'], $result['status'] ?: null);
            } elseif ($to === 'up' && $state === 'down') {
                $this->lookoutIncidents->end($monitor, $at);
            } elseif ($to === 'up' && $state === 'new') {
                $this->lookoutEvents->add($monitor, 'first_ok', '', $at);
            }
        }
        $this->db->closeTransaction();

        return $to;
    }

    private function now(): int
    {
        return ($this->lookoutClock)();
    }
}
