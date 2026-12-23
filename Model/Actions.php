<?php

namespace Kanboard\Plugin\Lookout\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use Kanboard\Plugin\Lookout\Net\AddressGuard;

/**
 * Everything a person or an agent can ask for, with the check on who is asking. The page, the API and the MCP tools all
 * come through here. Replies never hold a header, a Vault name, a heartbeat address or a query string.
 */
final class Actions extends Base
{
    public const PAGE_SIZE = 100;
    public const RANGES = ['24h' => 86400, '7d' => 7 * 86400, '30d' => 30 * 86400, '90d' => 90 * 86400];
    private const LONGEST = 1440;
    private const CHECKS_A_MINUTE = 10;
    /** First checks right away, enough for two full pastes. The next run does the rest. */
    private const FIRST_A_MINUTE = 40;
    private const LOOKUPS_A_MINUTE = 30;
    /** Kept to count them, and news to nobody. */
    private const QUIET = ['asked', 'first', 'lookup'];
    /** Seconds to look up the names in one paste. */
    private const LOOKUP = 6;

    // --- Reading -----------------------------------------------------------------------------------------------------

    public function monitors(mixed $projectId, mixed $after = 0): array
    {
        $project = $this->lookoutAccess->need('read', $projectId);
        $rows = $this->db->table(Monitors::TABLE)->eq('project_id', $project)->gt('id', self::whole($after, 'after'))->asc('id')->limit(self::PAGE_SIZE + 1)->findAll();

        return ['monitors' => array_map($this->view(...), array_slice($rows, 0, self::PAGE_SIZE)), 'more' => count($rows) > self::PAGE_SIZE] + $this->stops($project);
    }

    public function monitor(mixed $id): array
    {
        $monitor = $this->lookoutAccess->monitor('read', $id);
        $day = $monitor['kind'] === 'web' ? $this->lookoutHistory->availability([(int) $monitor['id']], 86400, $this->now())[$monitor['id']] : null;

        return $this->view($monitor) + ['up_24h' => $day['percent'] ?? null] + $this->stops((int) $monitor['project_id']);
    }

    public function history(mixed $id, mixed $range = '24h'): array
    {
        $monitor = $this->lookoutAccess->monitor('read', $id);
        $length = is_string($range) ? self::RANGES[$range] ?? null : null;
        if ($length === null) {
            throw new InvalidArgumentException('range is one of ' . implode(', ', array_keys(self::RANGES)) . '.');
        }
        $sum = $this->lookoutHistory->availability([(int) $monitor['id']], $length, $this->now())[$monitor['id']];

        return [
            'id' => (int) $monitor['id'], 'range' => $range, 'up' => $sum['percent'], 'up_seconds' => $sum['up_s'], 'down_seconds' => $sum['down_s'],
            'maintenance_seconds' => $sum['held_s'], 'unknown_seconds' => max(0, $length - $sum['up_s'] - $sum['down_s'] - $sum['held_s']),
            'series' => array_map(static fn (array $p): array => ['at' => self::time($p['at']), 'ms' => $p['ms'], 'failed' => $p['failed']], $this->lookoutHistory->series($monitor, $length, $this->now())),
        ];
    }

    public function incidents(mixed $projectId, mixed $open = false, mixed $before = 0): array
    {
        $project = $this->lookoutAccess->need('read', $projectId);
        $query = $this->db->table(Incidents::TABLE)->eq('project_id', $project)->desc('id')->limit(self::PAGE_SIZE + 1);
        if ($open) {
            $query->isNull('ended_at');
        }
        if (self::whole($before, 'before') > 0) {
            $query->lt('id', (int) $before);
        }
        $rows = $query->findAll();

        return ['incidents' => array_map($this->incidentView(...), array_slice($rows, 0, self::PAGE_SIZE)), 'more' => count($rows) > self::PAGE_SIZE];
    }

    public function incident(mixed $id): array
    {
        $incident = $this->lookoutAccess->incident('read', $id);

        return $this->incidentView($incident) + ['timeline' => array_map($this->eventView(...), $this->lookoutEvents->ofIncident((int) $incident['id']))];
    }

    /** What happened after the cursor. A reader keeps the new cursor and asks again after `retry_after` seconds. */
    public function changes(mixed $projectId, mixed $cursor = 0): array
    {
        $project = $this->lookoutAccess->need('read', $projectId);
        $cursor = self::whole($cursor, 'cursor');
        $rows = $this->lookoutEvents->after($project, $cursor, self::PAGE_SIZE + 1);
        $more = count($rows) > self::PAGE_SIZE;
        $rows = array_slice($rows, 0, self::PAGE_SIZE);
        $open = $this->db->table(Incidents::TABLE)->eq('project_id', $project)->isNull('ended_at')->exists();

        return [
            'changes' => array_map($this->eventView(...), array_values(array_filter($rows, static fn (array $e): bool => !in_array($e['kind'], self::QUIET, true)))),
            'cursor' => $rows === [] ? $cursor : (int) end($rows)['id'], 'more' => $more, 'retry_after' => $open ? 30 : 60,
        ];
    }

    // --- Following an incident ----------------------------------------------------------------------------------------

    public function take(mixed $id): array
    {
        $incident = $this->lookoutAccess->incident('take', $id);
        $this->lookoutIncidents->take($incident, $this->lookoutAccess->userId(), $this->now());

        return $this->incident($id);
    }

    public function note(mixed $id, mixed $text): array
    {
        $incident = $this->lookoutAccess->incident('note', $id);
        $why = is_string($text) ? $this->lookoutIncidents->note($incident, $text, $this->lookoutAccess->userId(), $this->now()) : 'empty';
        if ($why !== null) {
            throw new InvalidArgumentException(match ($why) {
                'empty' => e('Write something first.'),
                'long' => e('A note can be up to %d characters long.', Incidents::NOTE),
                default => e('This incident has reached its number of notes.'),
            });
        }

        return $this->incident($id);
    }

    /** Asks the site right away, for a person who just fixed something. */
    public function checkNow(mixed $id): array
    {
        $monitor = $this->lookoutAccess->monitor('check', $id);
        if ($monitor['kind'] !== 'web') {
            throw new InvalidArgumentException(e('A job calls us, so there is nothing to check.'));
        }
        if ($monitor['paused_at'] !== null || $this->stops((int) $monitor['project_id']) !== []) {
            throw new InvalidArgumentException(e('Checks are paused here.'));
        }
        $this->lookoutTurns->take(function () use ($monitor): void {
            $now = $this->now();
            if ($this->db->table(Events::TABLE)->eq('monitor_id', $monitor['id'])->eq('kind', 'asked')->gt('at', $now - 60)->exists()) {
                throw new InvalidArgumentException(e('Someone checked this less than a minute ago.'));
            }
            if ($this->lately('asked') >= self::CHECKS_A_MINUTE) {
                throw new InvalidArgumentException(e('That was %d checks in a minute. Wait a little.', self::CHECKS_A_MINUTE));
            }
            $this->lookoutEvents->add($monitor, 'asked', '', $now, $this->lookoutAccess->userId());
        });
        $this->start([$monitor]);

        return $this->monitor($id) + ($this->lookoutAccess->isMcp() ? ['retry_after' => 30] : []);
    }

    // --- Managing ----------------------------------------------------------------------------------------------------

    /** @return array{results: list<array>, retry_after: int} one result for each address, in order */
    public function create(mixed $projectId, mixed $addresses, mixed $every = null): array
    {
        $project = $this->lookoutAccess->need('create', $projectId);
        if (!is_array($addresses) || $addresses === [] || count($addresses) > Monitors::PASTE || array_filter($addresses, is_string(...)) !== $addresses) {
            throw new InvalidArgumentException(Words::refused('many'));
        }
        $this->countLookup($project);
        $results = $made = [];
        $urls = array_filter(array_map(static fn (string $l): ?string => Monitors::address(explode('|', mb_substr($l, 0, 2200), 2)[0]), $addresses));
        $this->lookoutResolver->begin(microtime(true) + self::LOOKUP, AddressGuard::names($urls)); // all names at once
        foreach (array_values($addresses) as $line) {
            $added = $this->lookoutMonitors->add($project, mb_substr($line, 0, 2200), $this->now(), ['every' => self::every($every), 'user' => $this->lookoutAccess->userId()]);
            $result = isset($added['refused']) ? ['refused' => $added['refused'], 'reason' => Words::refused($added['refused'])] : [];
            if (isset($added['id'])) {
                $monitor = $this->lookoutMonitors->find($added['id']);
                $result['monitor'] = $this->view($monitor);
                if ($result === ['monitor' => $result['monitor']]) {
                    $made[] = $monitor;
                }
            }
            $results[] = $result;
        }
        $this->lookoutResolver->end();
        if (!$this->lookoutAccess->isPage()) {
            $this->start($this->claim($made)); // the page asks for the first check itself, so the person isn't kept waiting
        }

        return ['results' => $results, 'retry_after' => 60];
    }

    /** The first check of monitors that were just added. @return list<array> */
    public function first(mixed $ids): array
    {
        $monitors = $this->several('create', $ids);
        $this->start($this->claim(array_filter($monitors, static fn (array $m): bool => $m['kind'] === 'web' && $m['checked_at'] === null && $m['paused_at'] === null)));

        return array_map($this->view(...), array_map(fn (array $m): array => $this->lookoutMonitors->find((int) $m['id']), $monitors));
    }

    /** @param array{name?: string, every?: int} $changes from the page also how the site is asked */
    public function update(mixed $ids, array $changes): array
    {
        $known = ['name', 'every', ...($this->lookoutAccess->isPage() ? ['grace', 'method', 'timeout', 'expect', 'text', 'headers'] : [])];
        $changes = array_filter($changes, static fn (mixed $v): bool => $v !== null);
        if ($changes === [] || array_diff(array_keys($changes), $known) !== []) {
            throw new InvalidArgumentException('Send ' . implode(', ', $known) . '.');
        }
        $monitors = $this->several(array_diff(array_keys($changes), ['name', 'every']) === [] ? 'update' : 'request', $ids);
        if (isset($changes['name']) && count($monitors) > 1) {
            throw new InvalidArgumentException(e('Only one monitor at a time can be renamed.'));
        }
        foreach ($monitors as $monitor) {
            $why = $this->lookoutMonitors->edit($monitor, $changes, $this->lookoutAccess->userId());
            if ($why !== null) {
                throw new InvalidArgumentException(Words::refused($why));
            }
        }

        return $this->views($monitors);
    }

    public function pause(mixed $ids, bool $pause): array
    {
        $monitors = $this->several('pause', $ids);
        $now = $this->now();
        foreach ($monitors as $m) {
            if (($m['paused_at'] !== null) === $pause) {
                continue;
            }
            $this->lookoutMonitors->update($m, $pause
                ? ['paused_at' => $now, 'paused_by' => $this->lookoutAccess->userId()]
                : ['paused_at' => null, 'paused_by' => null, 'error' => $m['state'] === 'new' ? $m['error'] : 'unchecked', // until the next answer
                    'next_at' => $m['kind'] === 'beat' ? $now + (int) $m['every_s'] + (int) $m['grace_s'] : $now] + ($m['state'] === 'again' ? ['state' => 'up'] : []));
            $this->lookoutEvents->add($m, $pause ? 'paused' : 'resumed', '', $now, $this->lookoutAccess->userId());
        }

        return $this->views($monitors);
    }

    /** Keeps checking and recording, but tells nobody. Zero minutes ends it. */
    public function mute(mixed $ids, mixed $minutes): array
    {
        return $this->quiet('mute', $ids, self::minutes($minutes), 'muted_until', 'muted_by');
    }

    /** Planned work: failures in it are not an outage. Zero minutes ends it. */
    public function maintenance(mixed $ids, mixed $minutes): array
    {
        $minutes = self::minutes($minutes);
        if ($minutes > Access::AGENT_HOLD && $this->lookoutAccess->isAgent()) {
            throw new AccessDeniedException();
        }

        return $this->quiet('maintenance', $ids, $minutes, 'held_until', 'held_by');
    }

    public function remove(mixed $ids): array
    {
        $monitors = $this->several('remove', $ids);
        foreach ($monitors as $monitor) {
            $this->lookoutSites->forget($monitor);
            $this->lookoutMonitors->remove($monitor, $this->lookoutAccess->userId(), $this->now());
        }

        return ['removed' => array_map(static fn (array $m): int => (int) $m['id'], $monitors)];
    }

    // --- Shared ------------------------------------------------------------------------------------------------------

    /** Adding sites waits for name servers, so one person can't do it without end. */
    public function countLookup(int $project): void
    {
        $this->lookoutTurns->take(function () use ($project): void {
            if ($this->lately('lookup') >= self::LOOKUPS_A_MINUTE) {
                throw new InvalidArgumentException(e('That was a lot at once. Wait a minute.'));
            }
            $this->lookoutEvents->add(['id' => 0, 'project_id' => $project], 'lookup', '', $this->now(), $this->lookoutAccess->userId());
        });
    }

    /** Of these new monitors, the ones this request may check itself: nobody began yet, and it isn't too many. @return list<array> */
    private function claim(array $monitors): array
    {
        return $monitors === [] ? [] : $this->lookoutTurns->take(function () use ($monitors): array {
            $left = self::FIRST_A_MINUTE - $this->lately('first');
            $mine = [];
            foreach ($monitors as $monitor) {
                if (count($mine) < $left && !$this->db->table(Events::TABLE)->eq('monitor_id', $monitor['id'])->eq('kind', 'first')->exists()) {
                    $this->lookoutEvents->add($monitor, 'first', '', $this->now(), $this->lookoutAccess->userId());
                    $mine[] = $monitor;
                }
            }

            return $mine;
        });
    }

    /** How often this person did it in the last minute. */
    private function lately(string $kind): int
    {
        return $this->db->table(Events::TABLE)->eq('kind', $kind)->eq('user_id', $this->lookoutAccess->userId())->gt('at', $this->now() - 60)->count();
    }

    /** Every id is checked before anything changes. @return non-empty-list<array> */
    private function several(string $action, mixed $ids): array
    {
        $most = $this->lookoutAccess->isPage() ? 100 : 20;
        if (!is_array($ids) || $ids === [] || count($ids) > $most) {
            throw new InvalidArgumentException(e('Choose between 1 and %d monitors.', $most));
        }

        return array_map(fn (mixed $id): array => $this->lookoutAccess->monitor($action, $id), array_values(array_unique($ids, SORT_REGULAR)));
    }

    private function quiet(string $action, mixed $ids, int $minutes, string $until, string $by): array
    {
        $monitors = $this->several($action, $ids);
        $end = $minutes === 0 ? null : $this->now() + 60 * $minutes;
        foreach ($monitors as $m) {
            $this->lookoutMonitors->update($m, [$until => $end, $by => $end === null ? null : $this->lookoutAccess->userId()]);
            $this->lookoutEvents->add($m, ($action === 'mute' ? 'muted' : 'held') . ($end === null ? '_end' : ''), (string) $end, $this->now(), $this->lookoutAccess->userId());
        }

        return $this->views($monitors);
    }

    /** Checks now, or right after the reply when an MCP client is waiting for it. The next run is the fallback. */
    private function start(array $monitors): void
    {
        if ($monitors === []) {
            return;
        }
        $work = function () use ($monitors): void {
            $this->lookoutSweep->check($monitors, $this->now() + 25, false);
        };
        if (!$this->lookoutAccess->isMcp()) {
            $work();
        } elseif (isset($this->container['mcpServerAfterResponse'])) {
            ($this->container['mcpServerAfterResponse'])($work);
        } else {
            foreach ($monitors as $m) {
                $this->lookoutMonitors->update($m, ['next_at' => $this->now()]);
            }
        }
    }

    private function views(array $monitors): array
    {
        return ['monitors' => array_map(fn (array $m): array => $this->view($this->lookoutMonitors->find((int) $m['id'])), $monitors)];
    }

    private function view(array $m): array
    {
        $status = Monitors::status($m, $this->now(), $this->stops((int) $m['project_id']) !== []);
        $error = $m['error'] === 'unchecked' ? null : $m['error'];

        return [
            'id' => (int) $m['id'], 'project_id' => (int) $m['project_id'], 'kind' => $m['kind'] === 'beat' ? 'heartbeat' : 'web', 'name' => $m['name'],
            'url' => $m['kind'] === 'beat' ? null : Words::shown($m['url']),
            'status' => ['unchecked' => 'not_checked', 'again' => 'checking_again', 'new' => $m['checked_at'] === null ? 'not_checked' : 'never_worked'][$status] ?? $status,
            'reason' => $error, 'http_status' => $m['status'] === null ? null : (int) $m['status'], 'ms' => $m['ms'] === null ? null : (int) $m['ms'],
            'checked_at' => self::time($m['checked_at']), 'since' => self::time($m['state_since']), 'every' => (int) $m['every_s'], 'source' => $m['source'] === 'footfall' ? 'footfall' : 'added',
            'certificate_ends' => self::time($m['cert_until']),
            'muted_until' => (int) $m['muted_until'] > $this->now() ? self::time($m['muted_until']) : null,
            'maintenance_until' => (int) $m['held_until'] > $this->now() ? self::time($m['held_until']) : null,
        ];
    }

    private function incidentView(array $i): array
    {
        return [
            'id' => (int) $i['id'], 'monitor_id' => (int) $i['monitor_id'], 'reason' => $i['error'], 'http_status' => $i['status'] === null ? null : (int) $i['status'],
            'started_at' => self::time($i['started_at']), 'ended_at' => self::time($i['ended_at']), 'last_good_at' => self::time($i['good_at']),
            'times_down' => (int) $i['spells'], 'acknowledged_by' => $this->who((int) $i['taken_by']), 'acknowledged_at' => self::time($i['taken_at']),
            'task_id' => $i['task_id'] === null ? null : (int) $i['task_id'],
        ];
    }

    /** `text` is only ever a note or a monitor's name, written by a member of the project. */
    private function eventView(array $e): array
    {
        return ['id' => (int) $e['id'], 'at' => self::time($e['at']), 'kind' => $e['kind'], 'monitor_id' => (int) $e['monitor_id'], 'incident_id' => $e['incident_id'] === null ? null : (int) $e['incident_id'],
            'by' => $this->who((int) $e['user_id'])] + (in_array($e['kind'], ['note', 'added', 'removed'], true) ? ['text' => $e['body']] : []);
    }

    /** @return array{stopped?: string} why nothing here is being checked */
    private function stops(int $projectId): array
    {
        $at = $this->lookoutSettings->stoppedAt('checks') ?: $this->lookoutSettings->project($projectId)['stopped'];

        return $at > 0 ? ['stopped' => 'Checks are stopped by the administrator since ' . self::time($at) . '.'] : [];
    }

    private function who(int $user): ?string
    {
        return $user === 0 ? null : ($this->db->table('users')->eq('id', $user)->findOneColumn('username') ?: null);
    }

    private static function time(mixed $at): ?string
    {
        return $at === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $at);
    }

    private static function whole(mixed $value, string $name): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value) && strlen($value) < 10)) {
            throw new InvalidArgumentException($name . ' is a whole number.');
        }

        return max(0, (int) $value);
    }

    private static function minutes(mixed $value): int
    {
        if ((!is_int($value) && !(is_string($value) && ctype_digit($value))) || (int) $value < 0 || (int) $value > self::LONGEST) {
            throw new InvalidArgumentException(e('Choose up to 24 hours.'));
        }

        return (int) $value;
    }

    private static function every(mixed $every): int
    {
        if ($every !== null && !in_array((int) $every, Monitors::EVERY, true)) {
            throw new InvalidArgumentException(Words::refused('every'));
        }

        return $every === null ? 60 : (int) $every;
    }

    private function now(): int
    {
        return ($this->lookoutClock)();
    }
}
