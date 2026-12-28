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
    /** How many more of a project's sites are asked when too few were due to tell. */
    private const MORE = 5;
    /** Seconds of a run kept for the alerts: a fifth of it, within these. */
    private const FOR_ALERTS = [3, 10];
    /** Seconds of a run for Footfall's new sites, at most. */
    private const FOR_NEW = 6;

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
        $this->lookoutIssues->tick($now);
        $this->lookoutAlerts->catchUp($now, $now + intdiv($length, 2));
        $checked = 0;
        if ($settings->stoppedAt('checks') === 0) {
            $end = $deadline - max(self::FOR_ALERTS[0], min(self::FOR_ALERTS[1], intdiv($length, 5)));
            // Looking for new sites gets a part of what is left, so the ones already watched keep theirs.
            $this->lookoutSites->sync($now, $this->now() + min(self::FOR_NEW, intdiv(max(0, $end - $this->now()), 3)));
            $checked = $this->check($this->due($now), $end, $trigger === 'cli');
            $this->lookoutBeats->overdue($this->now());
            $this->lookoutIssues->tick($this->now()); // planned work that ended is over once its sites answered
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
        $without = array_column(array_diff_key($monitors, $round), 'id');
        if ($without !== []) { // they stay due, behind those that wait already
            $this->db->table(Monitors::TABLE)->in('id', $without)->update(['turn_at' => $this->now()]);
        }
        $ours = $this->ours($monitors, $round, $deadline);
        $again = [];
        foreach ($monitors as $i => $monitor) {
            if (isset($round[$i]) && $this->record($monitor, $round[$i], $ours[(int) $monitor['project_id']] ?? false) === 'again') {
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
        $stopped = array_values(array_filter($this->db->table('lookout_projects')->findAllByColumn('project_id'), fn (mixed $id): bool => $this->lookoutSettings->project((int) $id)['stopped'] > 0));

        return $this->db->execute("SELECT m.* FROM lookout_monitors m JOIN projects p ON p.id = m.project_id
            WHERE p.is_active = ? AND m.kind = 'web' AND m.paused_at IS NULL AND m.next_at <= ?" . ($stopped === [] ? '' : ' AND m.project_id NOT IN (' . implode(', ', array_map(intval(...), $stopped)) . ')') . '
            ORDER BY CASE WHEN m.turn_at > m.next_at THEN m.turn_at ELSE m.next_at END, m.id LIMIT ' . $this->lookoutSettings->limit('per_minute'), [1, $now])->fetchAll(\PDO::FETCH_ASSOC);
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

    /**
     * Whether silence is our own network's. The administrator's witnesses decide it for everyone. Without them each
     * project is judged by its own sites alone, so nobody's sites can hide somebody else's outage.
     *
     * @return array<int, bool> by project
     */
    private function ours(array $monitors, array $round, int $deadline): array
    {
        $ours = $evidence = $hosts = $matters = [];
        foreach ($round as $i => $result) {
            $project = (int) $monitors[$i]['project_id'];
            $silent = Judge::silent($result['error']);
            $ours[$project] = ($ours[$project] ?? false) || $silent;
            $hosts[$project][] = $monitors[$i]['host'];
            $matters[$project] = ($matters[$project] ?? false) || ($silent && in_array($monitors[$i]['state'], ['up', 'again'], true));
            if ($monitors[$i]['state'] === 'up') {
                $evidence[$project][] = $result;
            }
        }

        $since = $this->lookoutSettings->kept('ours_since');
        $works = array_filter($matters) !== [] || $since > 0 ? $this->networkWorks($deadline) : null;
        if ($works === false && $since === 0) {
            $this->lookoutSettings->keep('ours_since', $this->now());
            $this->logger->warning('Lookout: no witness answers, so nothing is marked down until our own network does.');
        } elseif ($since > 0 && ($works === true || $this->lookoutSettings->witnesses() === [])) {
            $this->isBack($since);
        }
        if ($works !== null) {
            $ours = array_map(static fn (bool $silent): bool => $silent && !$works, $ours);
        } else {
            // A site that was down before proves nothing new, unless we are waiting for our own network to come back.
            foreach ($ours as $project => $silent) {
                $ours[$project] = $silent && ($matters[$project] || $this->lookoutSettings->project($project)['silent'] > 0);
            }
            $more = [];
            foreach (array_keys(array_filter($ours)) as $project) {
                if (count(array_unique(array_column($evidence[$project] ?? [], 'ip'))) < 3) {
                    array_push($more, ...$this->db->table(Monitors::TABLE)->eq('project_id', $project)->eq('kind', 'web')->eq('state', 'up')->isNull('paused_at')->isNull('error')
                        ->notIn('host', array_values(array_unique($hosts[$project])))->desc('checked_at')->limit(self::MORE)->findAll());
                }
            }
            foreach ($this->ask($more, $deadline) as $i => $result) {
                $evidence[(int) $more[$i]['project_id']][] = $result;
            }
            foreach (array_keys(array_filter($ours)) as $project) {
                $ours[$project] = Judge::ours($evidence[$project] ?? []);
            }
        }
        foreach ($ours as $project => $silent) {
            // While the witnesses decide, their word is kept for the whole server and not for each project.
            $silent = $silent && $works === null;
            $was = $this->lookoutSettings->project($project)['silent'] > 0;
            if ($silent !== $was) {
                $this->lookoutSettings->saveProject($project, ['silent' => $silent ? $this->now() : 0]);
            }
        }

        return $ours;
    }

    /** Asks the administrator's witnesses. One answer of any kind is proof. Null when none could be asked. */
    private function networkWorks(int $deadline): ?bool
    {
        $specs = array_map(static fn (string $url): array => ['url' => $url, 'projects' => []] + Monitors::options(['options' => '{}']), $this->lookoutSettings->witnesses());
        $answers = array_filter($specs === [] ? [] : ($this->lookoutAsk)($specs, $deadline), static fn (array $a): bool => !Judge::refused($a));

        return $answers === [] ? null : array_any($answers, static fn (array $a): bool => !Judge::silent($a['error']));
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
