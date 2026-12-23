<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lookout\Engine\Judge;

/** What the pages show: a project's monitors with the worst first, and the one sentence above them. */
final class Overview extends Base
{
    public const BEATS = 60;
    private const TROUBLE = ['down', 'again', 'unchecked', 'new', 'up', 'maintenance', 'paused'];
    /** The runs come once a minute. Longer than this without one, and nobody is looking. */
    private const STALE = 180;

    /** @return list<array{m: array, status: string, reason: string, up: ?string, beats: list<array>, calm: bool}> */
    public function rows(int $projectId, int $now): array
    {
        $monitors = $this->lookoutMonitors->forProject($projectId);
        $stopped = $this->stopped($projectId) !== null;
        $up = $this->lookoutHistory->availability(array_map(static fn (array $m): int => (int) $m['id'], $monitors), 86400, $now);
        $rows = [];
        foreach ($monitors as $m) {
            $status = Monitors::status($m, $now, $stopped);
            $reason = $this->reason($m, $status, $now);
            $rows[] = [
                'm' => $m, 'status' => $status, 'reason' => $reason, 'up' => $m['kind'] === 'web' ? $up[$m['id']]['percent'] : null,
                'beats' => $this->beats($m, $now), 'calm' => in_array($status, ['up', 'maintenance', 'paused'], true) && !self::certificateEnds($m, $now),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => [array_search($a['status'], self::TROUBLE, true), $a['calm'], mb_strtolower($a['m']['name'])] <=> [array_search($b['status'], self::TROUBLE, true), $b['calm'], mb_strtolower($b['m']['name'])]);

        return $rows;
    }

    /**
     * The last checks as evenly spaced beats, so a time nobody looked shows as one too.
     *
     * @return list<array{at: int, kind: 'up'|'down'|'held'|'none', ms: ?int, height: int}>
     */
    public function beats(array $m, int $now): array
    {
        $every = max(60, (int) $m['every_s']);
        $first = (intdiv($now, $every) - self::BEATS + 1) * $every;
        $slots = [];
        $usual = max(1, (int) ($m['good_ms'] ?? 1));
        foreach ($this->db->table('lookout_checks')->eq('monitor_id', $m['id'])->gte('at', $first)->asc('at')->columns('at', 'ok', 'held', 'ms')->findAll() as $check) {
            $slot = intdiv((int) $check['at'] - $first, $every);
            $kind = $check['held'] ? 'held' : ($check['ok'] ? 'up' : 'down');
            if (($slots[$slot]['kind'] ?? '') !== 'down') { // the worst of a slot is what it shows
                $slots[$slot] = ['at' => (int) $check['at'], 'kind' => $kind, 'ms' => $check['ok'] && $check['ms'] !== null ? (int) $check['ms'] : null];
            }
        }
        $speeds = array_filter(array_column($slots, 'ms'), static fn (?int $ms): bool => $ms !== null);
        if ($speeds !== []) {
            sort($speeds);
            $usual = max(1, $speeds[intdiv(count($speeds), 2)]);
        }
        $beats = [];
        for ($i = 0; $i < self::BEATS; ++$i) {
            $slot = $slots[$i] ?? ['at' => $first + $i * $every, 'kind' => 'none', 'ms' => null];
            $beats[] = $slot + ['height' => $slot['kind'] === 'up' && $slot['ms'] !== null ? max(36, min(92, (int) round(64 * $slot['ms'] / $usual))) : 0];
        }

        return $beats;
    }

    public function reason(array $m, string $status, int $now): string
    {
        $error = ucfirst(Words::error($m['error'], (int) $m['status']));
        $text = match ($status) {
            'paused' => e('Paused %s ago', Words::span($now - (int) $m['paused_at'])),
            'unchecked' => $m['error'] !== null && $m['error'] !== 'unchecked' && in_array($m['error'], Judge::REFUSED, true) ? $error : e('No recent check'),
            'maintenance' => e('Until %s', $this->helper->dt->datetime($m['held_until'])),
            'down' => $error,
            'again' => $error . ' · ' . e('Checking again'),
            'new' => match (true) {
                $m['kind'] === 'beat' => e('Waiting for the first call'),
                $m['checked_at'] === null => e('The first check is on its way'),
                default => $error . ' · ' . e('Never worked, so alerts are off'),
            },
            default => match (true) {
                self::certificateEnds($m, $now) => e('Certificate ends in %s', Words::span((int) $m['cert_until'] - $now)),
                $m['kind'] === 'beat' => e('Called %s ago', Words::span($now - (int) $m['beat_at'])),
                default => Words::shown(preg_replace('~^https?://|/$~', '', $m['url'])),
            },
        };

        return $text . ((int) $m['muted_until'] > $now ? ' · ' . e('Muted until %s', $this->helper->dt->time($m['muted_until'])) : '');
    }

    public static function certificateEnds(array $m, int $now): bool
    {
        return $m['cert_until'] !== null && (int) $m['cert_until'] - $now < Alerts::CERT_DAYS * 86400;
    }

    /** When and by what the checks here were stopped. @return ?array{at: int, all: bool} */
    public function stopped(int $projectId): ?array
    {
        $all = $this->lookoutSettings->stoppedAt('checks');
        $here = $this->lookoutSettings->project($projectId)['stopped'];

        return $all > 0 ? ['at' => $all, 'all' => true] : ($here > 0 ? ['at' => $here, 'all' => false] : null);
    }

    /** @return array{ran_at: int, stale: bool} */
    public function engine(int $now): array
    {
        $ran = $this->lookoutSettings->kept('ran_at');

        return ['ran_at' => $ran, 'stale' => $now - $ran > self::STALE];
    }

    /**
     * One sentence for the whole project. `lead` and `strong` follow each other, `bad` colours the second.
     *
     * @return array{lead: string, strong: string, bad: bool, detail: string, incident: ?array}
     */
    public function verdict(int $projectId, array $rows, int $now): array
    {
        $say = static fn (string $strong, string $detail, string $lead = '', bool $bad = false, ?array $incident = null): array => ['lead' => $lead, 'strong' => $strong, 'bad' => $bad, 'detail' => $detail, 'incident' => $incident];
        $stopped = $this->stopped($projectId);
        $engine = $this->engine($now);
        $by = [];
        foreach ($rows as $row) {
            $by[$row['status']][] = $row;
        }
        $names = static fn (array $rows): string => implode(', ', array_map(static fn (array $r): string => $r['m']['name'], array_slice($rows, 0, 3))) . (count($rows) > 3 ? ' ' . e('and %d more', count($rows) - 3) : '');

        if ($stopped !== null) {
            return $say(e('Nothing is being checked.'), e('An administrator stopped the checks on %s. Nobody knows the state of these sites until they are back.', $this->helper->dt->datetime($stopped['at'])));
        }
        if ($rows === []) {
            return $say(e('Add your first site.'), e('Type an address. Lookout checks it every minute and tells this project when it stops working.'));
        }
        if ($engine['stale']) {
            return $engine['ran_at'] === 0
                ? $say(e('The first run has not come yet.'), e('Checks run once a minute through Foreman. If this stays, ask an administrator to look at its schedule.'))
                : $say(e('Checks stopped %s ago.', Words::span($now - $engine['ran_at'])), e('The state of these sites is unknown. Ask an administrator to look at Foreman\'s schedule.'), '', true);
        }
        if (isset($by['down'])) {
            usort($by['down'], static fn (array $a, array $b): int => (int) $a['m']['state_since'] <=> (int) $b['m']['state_since']);
            $first = $by['down'][0]['m'];
            $incident = $this->db->table(Incidents::TABLE)->eq('monitor_id', $first['id'])->isNull('ended_at')->findOne() ?: null;
            $since = (int) ($incident['spells'] ?? 2) === 1 ? (int) $incident['started_at'] : (int) $first['state_since'];
            $detail = e('It %s. The first failure was at %s.', Words::error($first['error'], (int) $first['status']), $this->helper->dt->time($since));

            return count($by['down']) === 1
                ? $say(e('down for %s.', Words::span($now - $since)), $detail, e('%s has been', $first['name']), true, $incident)
                : $say(e('%d monitors are down.', count($by['down'])), $names($by['down']) . '. ' . e('The first one failed at %s.', $this->helper->dt->time($since)), '', true, $incident);
        }
        if (isset($by['again'])) {
            return $say(e('%s failed once.', $by['again'][0]['m']['name']), e('It is checked again before anyone is told.'));
        }
        if (isset($by['unchecked'])) {
            return $say(e('%d of %d are not being checked.', count($by['unchecked']), count($rows)), $names($by['unchecked']) . '. ' . e('Everything else works.'));
        }
        $ending = array_filter($rows, static fn (array $r): bool => $r['status'] === 'up' && !$r['calm']);
        if ($ending !== []) {
            return $say(e('Everything works, but a certificate ends soon.'), $names(array_values($ending)) . '.');
        }
        if (isset($by['new'])) {
            $never = array_values(array_filter($by['new'], static fn (array $r): bool => $r['m']['checked_at'] !== null));

            return $never !== [] ? $say(e('%s has never worked.', $never[0]['m']['name']), e('Check the address. Alerts start after the first success.'))
                : $say(e('Waiting for the first answer.'), $names($by['new']) . '.');
        }
        $quiet = count($by['paused'] ?? []) + count($by['maintenance'] ?? []);

        return count($by['up'] ?? []) === 0 ? $say(e('Nothing is being watched right now.'), e('Every monitor here is paused or in maintenance.'))
            : $say(count($rows) === 1 ? e('%s is up.', $rows[0]['m']['name']) : ($quiet === 0 ? e('All %d are up.', count($rows)) : e('%d of %d are up.', count($by['up']), count($rows))),
                $quiet > 0 ? e('The others are paused or in maintenance.') : e('Two failures 20 seconds apart count as an outage.'));
    }
}
