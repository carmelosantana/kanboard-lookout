<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;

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

    public function view(array $page): array
    {
        $now = ($this->lookoutClock)();
        $project = (int) $page['project_id'];
        $services = $this->lookoutShown->services($page);
        $keys = array_column($services, 'public_key', 'monitor_id');
        $engine = $this->lookoutOverview->engine($now);
        $stalled = $engine['stale'] || $this->lookoutOverview->stopped($project) !== null;
        $notices = $this->notices($project, $keys, $now);
        $groups = [];
        foreach ($services as $service) {
            $groups[$service['team']][] = $this->service($service, $stalled, $now);
        }

        return [
            'now' => Take::iso($now),
            'page' => [
                'title' => $page['title'], 'intro' => $page['intro'], 'home' => $page['home'] === '' ? null : ['label' => preg_replace('~\Awww\.~', '', (string) parse_url($page['home'], PHP_URL_HOST)), 'url' => $page['home']],
                'address' => $this->container['porchPages']->address($page), 'takes_reports' => $this->lookoutShown->settings((int) $page['id'])['reports'],
            ],
            'checks' => ['last_at' => $engine['ran_at'] === 0 ? null : Take::iso($engine['ran_at']), 'stalled' => $stalled],
            'groups' => array_map(static fn (string $name, array $all): array => ['name' => $name, 'services' => $all], array_map(strval(...), array_keys($groups)), array_values($groups)),
            'open' => array_values(array_filter($notices, static fn (array $n): bool => !in_array($n['stage'], ['over', 'announced'], true))),
            'upcoming' => array_reverse(array_values(array_filter($notices, static fn (array $n): bool => $n['stage'] === 'announced'))),
            'past' => array_values(array_filter($notices, static fn (array $n): bool => $n['stage'] === 'over')),
        ];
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
     * What this page tells: what a person showed, and outages nobody wrote about yet as the bare fact they are.
     *
     * @param array<int, string> $keys monitor => public key
     * @return list<array> the latest first
     */
    private function notices(int $project, array $keys, int $now): array
    {
        $issues = $this->db->table(Issues::TABLE)->eq('project_id', $project)->gt('started_at', $now - 400 * 86400)->desc('started_at')->desc('id')->limit(self::PAST)->findAll();
        $covered = [];
        $notices = [];
        foreach ($issues as $issue) {
            $all = $this->lookoutIssues->monitorIds((int) $issue['id']);
            $mine = array_values(array_intersect_key($keys, array_flip($all)));
            $shown = (int) $issue['shown'] === 1;
            // About something this page does not show, or a draft, or an outage somebody chose to write about but has not shown.
            if (($all !== [] && $mine === []) || (!$shown && ($issue['kind'] === 'planned' || $issue['title'] !== '' || $mine === []))) {
                continue;
            }
            if ($shown && $issue['kind'] === 'planned' && $issue['stage'] === 'under_way') {
                $covered = [...$covered, ...$all];
            }
            $notices[] = ['mine' => $all] + $this->notice($issue, $mine, $shown, $now);
        }

        $notices = [...$notices, ...$this->older($project, $keys, $now)];
        usort($notices, static fn (array $a, array $b): int => $b['started_at'] <=> $a['started_at']);

        // Planned work that is under way explains its own outage.
        return array_values(array_map(static fn (array $n): array => array_diff_key($n, ['mine' => 0]), array_filter($notices, static fn (array $n): bool => $n['key'] !== null || $n['stage'] === 'over' || array_diff($n['mine'], $covered) !== [])));
    }

    /** Outages from before Lookout kept issues. @return list<array> */
    private function older(int $project, array $keys, int $now): array
    {
        $incidents = $keys === [] ? [] : $this->db->table(Incidents::TABLE)->eq('project_id', $project)->in('monitor_id', array_keys($keys))->gt('started_at', $now - 400 * 86400)->desc('started_at')->limit(self::PAST)->findAll();
        $known = $incidents === [] ? [] : array_flip($this->db->table('lookout_issue_incidents')->in('incident_id', array_column($incidents, 'id'))->findAllByColumn('incident_id'));

        return array_map(fn (array $i): array => ['mine' => [(int) $i['monitor_id']]] + $this->notice([
            'id' => 0, 'kind' => 'outage', 'stage' => $i['ended_at'] === null ? 'looking' : 'over', 'promise_at' => null, 'kept' => 0, 'late' => 0,
        ] + $i, [$keys[(int) $i['monitor_id']]], false, $now), array_values(array_filter($incidents, static fn (array $i): bool => !isset($known[$i['id']]))));
    }

    private function notice(array $issue, array $services, bool $shown, int $now): array
    {
        $id = (int) $issue['id'];
        $planned = $issue['kind'] === 'planned';
        $over = $issue['stage'] === 'over';
        $updates = $shown ? array_map(static fn (array $u): array => ['at' => Take::iso($u['at']), 'stage' => $u['stage'], 'text' => $u['body'], 'edited' => $u['edited_at'] !== null], $this->lookoutIssues->updates($id, false)) : [];
        $promise = $over || $issue['stage'] === 'announced' ? null : ($planned ? $issue['ended_at'] : $issue['promise_at']);
        $kept = (int) $issue['kept'];
        $late = (int) $issue['late'];

        return [
            'key' => $shown ? $issue['public_key'] : null, 'kind' => $issue['kind'], 'title' => $shown ? $issue['title'] : null, 'stage' => $shown || $over ? $issue['stage'] : null, 'services' => $services,
            'started_at' => Take::iso($issue['started_at']), 'ended_at' => $over || $planned ? Take::iso($issue['ended_at']) : null, 'promise_at' => $shown ? Take::iso($promise) : null, 'overdue' => $shown && $promise !== null && (int) $promise < $now,
            'someone_since' => $over ? null : Take::iso($issue['taken_at']), 'told_first' => $this->lookoutReports->first($issue), 'promises' => $shown && $kept + $late > 0 ? ['kept' => $kept, 'late' => $late] : null, 'updates' => $updates,
            'works_since' => $over ? null : Take::iso($this->lookoutIssues->worksSince($issue)),
        ];
    }
}
