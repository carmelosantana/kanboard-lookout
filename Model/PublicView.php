<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;
use PicoDb\Table;

/**
 * Everything a visitor may know, and nothing else. The page, the feed, the JSON, the badge and the copy are all made from
 * this one list, so what is not put in here can't reach any of them: no monitor's name or address, no error, no task, no
 * note and no person.
 */
final class PublicView extends Base
{
    public const DAYS = 90;
    /** Notices that are over, on the page and in the history. */
    private const PAST = 100;
    /** Days until what is over is no longer told. */
    private const BACK = 400;

    public function view(array $page): array
    {
        $now = ($this->lookoutClock)();
        $project = (int) $page['project_id'];
        $services = $this->lookoutShown->services($page);
        $engine = $this->lookoutOverview->engine($now);
        $stalled = $engine['stale'] || $this->lookoutOverview->stopped($project) !== null;

        return $this->frame($page, $services, fn (array $service): array => $this->service($service, $stalled, $now), $now) + [
            'checks' => ['last_at' => $engine['ran_at'] === 0 ? null : Take::iso($engine['ran_at']), 'stalled' => $stalled],
        ] + $this->sorted($this->notices($page, $services, $now));
    }

    /**
     * Enough for a form, a receipt or one notice, without a look at the days and hours of every site. Nobody keeps those
     * pages, so each costs what it costs.
     */
    public function small(array $page, bool $open = false): array
    {
        $now = ($this->lookoutClock)();
        $services = $this->lookoutShown->services($page);

        return $this->frame($page, $services, static fn (array $s): array => ['key' => $s['public_key'], 'name' => $s['name']], $now)
            + $this->sorted($open ? $this->notices($page, $services, $now, true) : []);
    }

    /** The notice with this key, if a person showed it and it is about something on this page. */
    public function notice(array $page, string $key): ?array
    {
        $issue = preg_match('/\A[a-z2-9]{8}\z/', $key) === 1 ? $this->db->table(Issues::TABLE)->eq('public_key', $key)->eq('project_id', $page['project_id'])->eq('shown', 1)->findOne() : null;

        return $issue ? $this->tell($page, [$issue], $this->keys($this->lookoutShown->services($page)), ($this->lookoutClock)())[0] ?? null : null;
    }

    /** The outages of an issue that this page knows of, or null when a person made it and the checks saw nothing. @return ?list<array> */
    public function facts(array $page, array $issue): ?array
    {
        return (int) $issue['seen'] !== 1 ? null : $this->ours($this->lookoutIssues->incidents((int) $issue['id']), $this->keys($this->lookoutShown->services($page)));
    }

    private function frame(array $page, array $services, callable $each, int $now): array
    {
        $groups = [];
        foreach ($services as $service) {
            $groups[$service['team']][] = $each($service);
        }

        return [
            'now' => Take::iso($now),
            'page' => [
                'title' => $page['title'], 'intro' => $page['intro'], 'home' => $page['home'] === '' ? null : ['label' => preg_replace('~\Awww\.~', '', (string) parse_url($page['home'], PHP_URL_HOST)), 'url' => $page['home']],
                'address' => $this->container['porchPages']->address($page), 'takes_reports' => $this->lookoutShown->settings((int) $page['id'])['reports'],
            ],
            'groups' => array_map(static fn (string $name, array $all): array => ['name' => $name, 'services' => $all], array_map(strval(...), array_keys($groups)), array_values($groups)),
        ];
    }

    private function sorted(array $notices): array
    {
        return [
            'open' => array_values(array_filter($notices, static fn (array $n): bool => !in_array($n['stage'], ['over', 'announced'], true))),
            'upcoming' => array_reverse(array_values(array_filter($notices, static fn (array $n): bool => $n['stage'] === 'announced'))),
            'past' => array_values(array_filter($notices, static fn (array $n): bool => $n['stage'] === 'over')),
        ];
    }

    /** @return array<int, string> monitor => public key */
    private function keys(array $services): array
    {
        return array_column($services, 'public_key', 'monitor_id');
    }

    /** @param list<array> $incidents @return list<array> those of sites on the page */
    private function ours(array $incidents, array $keys): array
    {
        return array_values(array_filter($incidents, static fn (array $i): bool => isset($keys[(int) $i['monitor_id']])));
    }

    private function service(array $shown, bool $stalled, int $now): array
    {
        $monitor = $shown['monitor'];
        $id = (int) $monitor['id'];
        $web = $monitor['kind'] === 'web';
        $state = match (Monitors::status($monitor, $now, $stalled)) {
            'up', 'again' => 'up', // one failure is not an outage yet
            'down' => 'down',
            'maintenance' => 'planned',
            'new' => 'new',
            default => 'unknown',
        };
        $days = $web ? $this->days($id, (int) $monitor['created_at'], $now) : [];
        [$up, $down] = [array_sum(array_column($days, 'up_s')), array_sum(array_column($days, 'down_s'))];

        return [
            'key' => $shown['public_key'], 'name' => $shown['name'], 'about' => $shown['about'], 'kind' => $web ? 'web' : 'job', 'state' => $state,
            'since' => $state === 'down' ? Take::iso($monitor['state_since']) : null,
            'uptime_90d' => $up + $down === 0 ? null : ($down === 0 ? '100' : number_format(min(9999, floor(10000 * $up / ($up + $down))) / 100, 2, '.', '')),
            'watched_days' => count(array_filter($days, static fn (array $d): bool => $d['known'] && $d['up_s'] + $d['down_s'] + $d['planned_s'] > 0)), 'days' => $days,
            'speed' => $web && (int) $shown['speed'] === 1 ? $this->speed($id, $now) : null,
        ];
    }

    /** One entry for each of the last 90 days, UTC. What nobody checked is `unknown_s`, never up. Only days before we began are not `known`. @return list<array> */
    private function days(int $id, int $since, int $now): array
    {
        $days = [];
        foreach ($this->lookoutHistory->days($id, self::DAYS, $now) as $day => $sum) {
            $length = min($day + 86400, $now) - max($day, min($since, $day + 86400));
            $before = $sum === null && $day + 86400 <= $since;
            $sum ??= ['up_s' => 0, 'down_s' => 0, 'held_s' => 0];
            $days[] = ['day' => gmdate('Y-m-d', $day)] + ($before ? ['known' => false] : [
                'known' => true, 'down_s' => $sum['down_s'], 'planned_s' => $sum['held_s'], 'up_s' => $sum['up_s'], 'unknown_s' => max(0, $length - $sum['up_s'] - $sum['down_s'] - $sum['held_s']),
            ]);
        }

        return $days;
    }

    /** The middle response time of each of the last 24 whole hours. @return list<?int> */
    private function speed(int $id, int $now): array
    {
        $last = intdiv($now, 3600) * 3600 - 3600;
        $hours = array_fill_keys(range($last - 23 * 3600, $last, 3600), null);
        foreach ($this->db->table('lookout_hours')->eq('monitor_id', $id)->gte('hour', array_key_first($hours))->lte('hour', $last)->findAll() as $row) {
            $hours[(int) $row['hour']] = $row['ms_mid'] === null ? null : (int) $row['ms_mid'];
        }

        return array_values($hours);
    }

    /**
     * What this page tells: what a person showed, and outages of its sites that nobody showed yet as the bare fact they are.
     *
     * @param bool $open only what is not over
     * @return list<array> the latest first
     */
    private function notices(array $page, array $services, int $now, bool $open = false): array
    {
        $keys = $this->keys($services);
        $since = $now - self::BACK * 86400;
        $issues = fn () => $this->db->table(Issues::TABLE)->eq('project_id', $page['project_id'])->desc('started_at')->desc('id');
        // Only what this page may tell is asked for. So a draft or another site's trouble takes nobody's place, and what is not over needs none.
        $shown = function () use ($issues, $keys): Table {
            $query = $issues()->eq('shown', 1)->beginOr()->eq('everywhere', 1);

            return ($keys === [] ? $query : $query->inSubquery('id', $this->db->table('lookout_issue_monitors')->columns('issue_id')->in('monitor_id', array_keys($keys))))->closeOr();
        };
        $found = $shown()->neq('stage', 'over')->findAll();
        if ($keys !== []) {
            $down = $this->db->table('lookout_issue_incidents')->columns('issue_id')->inSubquery('incident_id', $this->outages($keys, true)->columns('id'));
            $found = [...$found, ...$issues()->eq('shown', 0)->eq('kind', 'outage')->inSubquery('id', $down)->findAll()];
        }
        $over = $open ? [] : $this->past((int) $page['project_id'], array_keys($keys), $since);
        $found = [...$found, ...($over === [] ? [] : $issues()->in('id', $over)->findAll())];
        $notices = [...$this->tell($page, array_values(array_column($found, null, 'id')), $keys, $now), ...($keys === [] ? [] : $this->older($keys, $since, $open))];
        usort($notices, static fn (array $a, array $b): int => $b['started_at'] <=> $a['started_at']);
        $past = 0;

        return array_values(array_filter($notices, static function (array $n) use (&$past): bool {
            return $n['stage'] !== 'over' || ++$past <= self::PAST;
        }));
    }

    /**
     * The latest issues that are over for this page, by when they began for it: what a person ended, and what nobody showed
     * once all outages of its sites are over. It counts as written() and bare() do.
     *
     * @param list<int> $monitors
     * @return list<int>
     */
    private function past(int $project, array $monitors, int $since): array
    {
        $monitors = $monitors === [] ? [0] : $monitors;
        $in = 'IN (' . implode(', ', array_fill(0, count($monitors), '?')) . ')';
        $of = 'FROM lookout_issue_incidents l INNER JOIN lookout_incidents i ON i.id = l.incident_id WHERE l.issue_id = s.id';
        $told = 'SELECT MIN(u.at) FROM lookout_updates u WHERE u.issue_id = s.id AND u.team = 0 AND u.at < s.shown_at';
        $sql = "SELECT id FROM (
                SELECT s.id, CASE WHEN s.seen = 0 THEN s.started_at
                    ELSE COALESCE((SELECT MIN(i.started_at) $of AND i.monitor_id $in), ($told), s.shown_at) END AS began
                FROM lookout_issues s
                WHERE s.project_id = ? AND (
                    (s.shown = 1 AND s.stage = 'over' AND (s.everywhere = 1 OR EXISTS (SELECT 1 FROM lookout_issue_monitors m WHERE m.issue_id = s.id AND m.monitor_id $in)))
                    OR (s.shown = 0 AND s.kind = 'outage' AND EXISTS (SELECT 1 $of AND i.monitor_id $in) AND NOT EXISTS (SELECT 1 $of AND i.ended_at IS NULL AND i.monitor_id $in))
                )
            ) told WHERE began > $since ORDER BY began DESC, id DESC LIMIT " . self::PAST; // a bound number would be text, and SQLite sorts every text after a number

        return array_map(intval(...), $this->db->execute($sql, [...$monitors, $project, ...$monitors, ...$monitors, ...$monitors])->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Outages of these sites that are not over, or those that are. */
    private function outages(array $keys, bool $down): Table
    {
        $query = $this->db->table(Incidents::TABLE)->in('monitor_id', array_keys($keys));

        return $down ? $query->isNull('ended_at') : $query->notNull('ended_at');
    }

    /**
     * An issue belongs to the team and may be about more than this page shows. So its times come from the outages of this
     * page's own sites, and a site that is not here lends it neither a beginning nor an end. What the checks made says so
     * itself, because its outages go when a site is removed.
     *
     * @param list<array> $issues
     * @param array<int, string> $keys
     * @return list<array>
     */
    private function tell(array $page, array $issues, array $keys, int $now): array
    {
        $ids = array_column($issues, 'id');
        if ($ids === []) {
            return [];
        }
        $of = fn (string $table) => $this->db->table($table)->in('issue_id', $ids);
        $monitors = $incidents = $updates = [];
        foreach ($of('lookout_issue_monitors')->asc('monitor_id')->findAll() as $row) {
            $monitors[$row['issue_id']][] = (int) $row['monitor_id'];
        }
        $links = array_column($of('lookout_issue_incidents')->findAll(), 'issue_id', 'incident_id');
        foreach ($links === [] ? [] : $this->db->table(Incidents::TABLE)->in('id', array_keys($links))->asc('id')->findAll() as $row) {
            $incidents[$links[$row['id']]][] = $row;
        }
        $written = array_column(array_filter($issues, static fn (array $i): bool => (int) $i['shown'] === 1), 'id');
        foreach ($written === [] ? [] : $this->db->table('lookout_updates')->in('issue_id', $written)->eq('team', 0)->asc('at')->asc('id')->findAll() as $row) {
            $updates[$row['issue_id']][] = $row;
        }
        $first = $of(Reports::TABLE)->eq('page_id', $page['id'])->beginOr()->isNull('monitor_id');
        $reported = array_map(intval(...), array_column(($keys === [] ? $first : $first->in('monitor_id', array_keys($keys)))->closeOr()->select('issue_id, MIN(at) AS first_at')->groupBy('issue_id')->findAll(), 'first_at', 'issue_id'));

        $covered = $notices = [];
        foreach ($issues as $issue) {
            $id = $issue['id'];
            $all = $monitors[$id] ?? [];
            $facts = (int) $issue['seen'] === 1 ? $this->ours($incidents[$id] ?? [], $keys) : null;
            if ((int) $issue['shown'] !== 1) {
                // A draft, or planned work nobody showed, or something a person took off the page.
                if ((int) $issue['shown'] === 0 && $issue['kind'] === 'outage' && ($facts ?? []) !== []) {
                    $notices[] = [array_column($facts, 'monitor_id'), $this->bare($issue, $facts, $keys, $reported[$id] ?? null)];
                }
                continue;
            }
            $mine = array_values(array_intersect_key($keys, array_flip($all)));
            if ($mine === [] && ($all !== [] || (int) $issue['everywhere'] !== 1)) {
                continue; // about something this page does not show, or about sites that are gone
            }
            if ($issue['stage'] === 'under_way' && (int) $issue['holds'] === 1) {
                $covered = [...$covered, ...$all];
            }
            $notices[] = [[], $this->written($issue, $facts, $mine, $updates[$id] ?? [], $reported[$id] ?? null, $now)];
        }

        // Planned work that is under way explains its own outage.
        return array_column(array_filter($notices, static fn (array $n): bool => $n[1]['key'] !== null || $n[1]['stage'] === 'over' || array_diff($n[0], $covered) !== []), 1);
    }

    /** Outages from before Lookout kept issues. @return list<array> */
    private function older(array $keys, int $since, bool $open): array
    {
        $alone = fn (bool $down): Table => $this->outages($keys, $down)->notInSubquery('id', $this->db->table('lookout_issue_incidents')->columns('incident_id'))->desc('started_at');
        $found = array_column([...$alone(true)->findAll(), ...($open ? [] : $alone(false)->gt('started_at', $since)->limit(self::PAST)->findAll())], null, 'id');

        return array_map(fn (array $i): array => $this->bare(['kind' => 'outage', 'created_at' => 0], [$i], $keys, null), array_values($found));
    }

    /** An outage that nobody has shown anything about. */
    private function bare(array $issue, array $facts, array $keys, ?int $reported): array
    {
        $ended = Issues::allOver($facts);

        return [
            'key' => null, 'kind' => 'outage', 'title' => null, 'stage' => $ended === null ? null : 'over', 'services' => array_values(array_intersect_key($keys, array_flip(array_column($facts, 'monitor_id')))),
            'started_at' => Take::iso(self::first($facts, 'started_at')), 'ended_at' => Take::iso($ended), 'promise_at' => null, 'overdue' => false,
            'someone_since' => $ended === null ? Take::iso(self::first(array_filter($facts, static fn (array $i): bool => $i['ended_at'] === null), 'taken_at')) : null,
            'told_first' => Reports::first($issue, $reported, $facts), 'promises' => null, 'updates' => [], 'works_since' => null,
        ];
    }

    /** @param ?list<array> $facts null: a person made it, and the checks saw nothing */
    private function written(array $issue, ?array $facts, array $services, array $updates, ?int $reported, int $now): array
    {
        $planned = $issue['kind'] === 'planned';
        $over = $issue['stage'] === 'over';
        $promise = $over || $issue['stage'] === 'announced' ? null : ($planned ? $issue['ended_at'] : $issue['promise_at']);
        $kept = (int) $issue['kept'];
        $late = (int) $issue['late'];
        // None of its outages is of a site that is here: then all this page can say is when somebody told it.
        $told = min((int) $issue['shown_at'], (int) ($updates[0]['at'] ?? $issue['shown_at']));
        $began = $facts === null ? $issue['started_at'] : (self::first($facts, 'started_at') ?? $told);
        // A person ends it with an update. Without one it ended with the last of its outages, which may be another site's.
        $said = $facts === null || array_any($updates, static fn (array $u): bool => $u['stage'] === 'over' && (int) $u['at'] === (int) $issue['ended_at']);
        $ended = $said ? $issue['ended_at'] : (Issues::allOver($facts) ?? $told);

        return [
            'key' => $issue['public_key'], 'kind' => $issue['kind'], 'title' => $issue['title'], 'stage' => $issue['stage'], 'services' => $services,
            'started_at' => Take::iso($began), 'ended_at' => $over || $planned ? Take::iso($ended) : null, 'promise_at' => Take::iso($promise), 'overdue' => $promise !== null && (int) $promise < $now,
            'someone_since' => $over ? null : Take::iso($facts === null ? $issue['taken_at'] : self::first($facts, 'taken_at')), 'told_first' => $planned ? null : Reports::first($issue, $reported, $facts),
            'promises' => $kept + $late > 0 ? ['kept' => $kept, 'late' => $late] : null,
            'updates' => array_map(static fn (array $u): array => ['at' => Take::iso($u['at']), 'stage' => $u['stage'], 'text' => $u['body'], 'edited' => $u['edited_at'] !== null], $updates),
            'works_since' => $over || $facts === null ? null : Take::iso(Issues::allOver($facts)),
        ];
    }

    private static function first(array $incidents, string $what): ?int
    {
        $all = array_filter(array_column($incidents, $what), static fn (mixed $at): bool => $at !== null);

        return $all === [] ? null : min(array_map(intval(...), $all));
    }
}
