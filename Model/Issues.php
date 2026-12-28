<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;

/**
 * What is wrong, or planned, in people's words. An outage makes one by itself. It is the team's own until someone shows
 * it to visitors, and it says nothing to them that a person did not write.
 */
final class Issues extends Base
{
    public const TABLE = 'lookout_issues';
    public const STAGES = ['outage' => ['looking', 'fixing', 'watching', 'over'], 'planned' => ['announced', 'under_way', 'over']];
    public const TITLE = 120;
    public const TEXT = 2000;
    /** So many updates, and as many notes. */
    public const UPDATES = 200;
    /** Cards that move leave the rest for words. */
    private const CARDS = 150;
    /** Sites that fail this soon after each other are one issue, as long as nobody wrote about it. */
    private const TOGETHER = 300;

    // --- From the checks ---------------------------------------------------------------------------------------------

    /** An outage was confirmed, or came back. Runs inside the transaction that records it. */
    public function follow(array $monitor, int $incident, int $started, int $at): void
    {
        $issue = $this->ofIncident($incident);
        if ($issue !== null) {
            $this->set($issue, ['taken_by' => null, 'taken_at' => null] + ($issue['stage'] === 'over' ? ['stage' => 'looking', 'ended_at' => null] : []));

            return;
        }
        $issue = $this->db->table(self::TABLE)->eq('project_id', $monitor['project_id'])->eq('kind', 'outage')->eq('shown', 0)->eq('title', '')->isNull('ended_at')->gte('started_at', $started - self::TOGETHER)->desc('id')->findOne();
        $id = $issue ? (int) $issue['id'] : $this->insert((int) $monitor['project_id'], ['kind' => 'outage', 'seen' => 1, 'stage' => 'looking', 'started_at' => $started], $at, 0);
        $this->concern($id, [...($issue ? $this->monitorIds($id) : []), (int) $monitor['id']]);
        $this->db->table('lookout_issue_incidents')->insert(['incident_id' => $incident, 'issue_id' => $id]);
        $this->lookoutReports->join($id, (int) $monitor['id'], $at);
        $this->lookoutShown->refresh((int) $monitor['project_id']);
    }

    /** An outage ended. What nobody wrote about ends with the last of its outages; the rest is for a person to close. */
    public function recovered(int $incident, int $at): void
    {
        $issue = $this->ofIncident($incident);
        if ($issue === null) {
            return;
        }
        if ($issue['ended_at'] === null && !$this->isWritten($issue) && $this->openIncidents((int) $issue['id']) === []) {
            $this->set($issue, ['stage' => 'over', 'ended_at' => $at]);
        }
        $this->lookoutShown->refresh((int) $issue['project_id']);
    }

    /** Planned work begins and ends by the clock. It stays open while one of its sites is down. */
    public function tick(int $now): void
    {
        foreach ($this->db->table(self::TABLE)->eq('kind', 'planned')->neq('stage', 'over')->lte('started_at', $now)->findAll() as $issue) {
            $end = (int) $issue['ended_at'];
            if ($issue['stage'] === 'announced') {
                $this->set($issue, ['stage' => 'under_way']);
                $issue['stage'] = 'under_way';
                $this->hold($issue, $end, $now);
            }
            if ($end <= $now && array_all($this->monitors((int) $issue['id']), static fn (array $m): bool => $m['error'] === null || $m['paused_at'] !== null)) {
                $this->set($issue, ['stage' => 'over']);
            }
        }
    }

    /** Failures until then are part of the work. Nobody's longer maintenance gets shorter. */
    private function hold(array $issue, int $until, int $now): void
    {
        foreach ((int) $issue['holds'] === 1 ? $this->monitors((int) $issue['id']) : [] as $monitor) {
            if ($until > $now && (int) $monitor['held_until'] < $until) {
                $this->lookoutMonitors->update($monitor, ['held_until' => $until, 'held_by' => (int) $issue['created_by']]);
                $this->lookoutEvents->add($monitor, 'held', (string) $until, $now, (int) $issue['created_by']);
            }
        }
    }

    private function release(array $issue, int $now): void
    {
        foreach ((int) $issue['holds'] === 1 ? $this->monitors((int) $issue['id']) : [] as $monitor) {
            if ((int) $monitor['held_until'] === (int) $issue['ended_at'] && (int) $monitor['held_until'] > $now) {
                $this->lookoutMonitors->update($monitor, ['held_until' => null, 'held_by' => null]);
                $this->lookoutEvents->add($monitor, 'held_end', '', $now);
            }
        }
    }

    // --- From people -------------------------------------------------------------------------------------------------

    /** @param array{kind: string, title: string, stage: string, started_at: int, ended_at?: ?int, holds?: int} $values @param list<int> $monitors none: it is about no site in particular */
    public function add(int $project, array $values, array $monitors, int $user, int $now): int
    {
        $id = $this->insert($project, $values + ['everywhere' => (int) ($monitors === [])], $now, $user);
        $this->concern($id, $monitors);
        if (($values['shown'] ?? 0) === 1) {
            $this->joined($this->find($id), $now);
        }
        $this->tick($now);
        $this->lookoutShown->refresh($project);

        return $id;
    }

    /** It is on the page now, so the latest reports about its sites belong to it. */
    public function joined(array $issue, int $now): void
    {
        foreach ($issue['kind'] === 'outage' ? $this->monitorIds((int) $issue['id']) : [] as $monitor) {
            $this->lookoutReports->join((int) $issue['id'], $monitor, $now);
        }
    }

    /** One public update. The promise before it is judged, and the next one starts. */
    public function write(array $issue, string $stage, string $text, ?int $minutes, int $user, int $now): void
    {
        $this->db->table('lookout_updates')->insert(['issue_id' => $issue['id'], 'at' => $now, 'stage' => $stage, 'team' => 0, 'user_id' => $user, 'body' => $text]);
        $promise = $issue['promise_at'] === null ? [] : ($now <= (int) $issue['promise_at'] ? ['kept' => (int) $issue['kept'] + 1] : ['late' => (int) $issue['late'] + 1]);
        $over = $stage === 'over';
        $changes = $promise + ['stage' => $stage, 'promise_at' => $over || $minutes === null ? null : $now + 60 * $minutes];
        if ($issue['kind'] === 'outage') {
            $changes['ended_at'] = $over ? $now : null;
        } elseif ($over) {
            $this->release($issue, $now);
            $changes['ended_at'] = $now;
        } elseif ($stage === 'under_way' && $issue['stage'] === 'announced') {
            $changes['started_at'] = min((int) $issue['started_at'], $now);
            $this->hold($issue, (int) $issue['ended_at'], $now);
        }
        $this->set($issue, $changes);
    }

    /** New times or sites for planned work. Sites that are held for it already follow along. @param ?list<int> $monitors */
    public function pass(array $issue, array $values, ?array $monitors, int $now): void
    {
        $running = $issue['stage'] === 'under_way';
        if ($running) {
            $this->release($issue, $now);
        }
        if ($monitors !== null) {
            $this->concern((int) $issue['id'], $monitors);
            $values['everywhere'] = (int) ($monitors === []);
        }
        $this->set($issue, $values);
        $issue = $this->find((int) $issue['id']);
        if ($running) {
            $this->hold($issue, (int) $issue['ended_at'], $now);
        }
        $this->tick($now);
    }

    /** Words only the project reads. */
    public function note(array $issue, string $text, int $user, int $now): void
    {
        $this->db->table('lookout_updates')->insert(['issue_id' => $issue['id'], 'at' => $now, 'stage' => $issue['stage'], 'team' => 1, 'user_id' => $user, 'body' => $text]);
    }

    /** Somebody is on it, and so on its outages. The first to say so is kept. */
    public function take(array $issue, int $user, int $now): void
    {
        $this->db->execute('UPDATE lookout_issues SET taken_by = ?, taken_at = ? WHERE id = ? AND taken_by IS NULL AND stage <> ?', [$user, $now, $issue['id'], 'over']);
        foreach ($this->openIncidents((int) $issue['id']) as $incident) {
            $this->lookoutIncidents->take($incident, $user, $now);
        }
        $this->lookoutShown->refresh((int) $issue['project_id']);
    }

    /** The outage was taken, so its issue is. */
    public function takenWith(int $incident, int $user, int $now): void
    {
        $issue = $this->ofIncident($incident);
        if ($issue !== null) {
            $this->db->execute('UPDATE lookout_issues SET taken_by = ?, taken_at = ? WHERE id = ? AND taken_by IS NULL', [$user, $now, $issue['id']]);
            $this->lookoutShown->refresh((int) $issue['project_id']);
        }
    }

    /**
     * A card was moved. Only columns a manager gave a stage count, and none of them can end an issue. Where visitors read
     * the stage, only somebody who may write to them moves it.
     */
    public function moved(int $task, int $column, int $now): void
    {
        if ($task > 0 && $this->db->table(self::TABLE)->eq('task_id', $task)->exists()) {
            $this->lookoutTurns->take(fn () => $this->movedNow($task, $column, $now));
        }
    }

    private function movedNow(int $task, int $column, int $now): void
    {
        $issue = $this->db->table(self::TABLE)->eq('task_id', $task)->eq('kind', 'outage')->isNull('ended_at')->findOne();
        $stage = $issue ? $this->lookoutSettings->project((int) $issue['project_id'])['stages'][$column] ?? null : null;
        if ($stage === null || $stage === $issue['stage'] || !in_array($stage, ['looking', 'fixing', 'watching'], true)) {
            return;
        }
        if ((int) $issue['shown'] === 1) {
            if (!$this->lookoutAccess->may('show', $issue['project_id']) || !$this->hasRoom($issue, false, self::CARDS)) {
                return;
            }
            $this->db->table('lookout_updates')->insert(['issue_id' => $issue['id'], 'at' => $now, 'stage' => $stage, 'team' => 0, 'user_id' => (int) $this->userSession->getId(), 'body' => '']);
        }
        $this->set($issue, ['stage' => $stage]);
    }

    /** @param array<string, mixed> $values */
    public function set(array $issue, array $values): void
    {
        if ($values !== []) {
            $values += ($values['shown'] ?? 0) === 1 && $issue['shown_at'] === null ? ['shown_at' => ($this->lookoutClock)()] : [];
            $this->db->table(self::TABLE)->eq('id', $issue['id'])->update($values);
        }
        $this->lookoutShown->refresh((int) $issue['project_id']);
    }

    /** @param list<int> $monitors */
    public function concern(int $id, array $monitors): void
    {
        $this->db->table('lookout_issue_monitors')->eq('issue_id', $id)->remove();
        foreach (array_unique($monitors) as $monitor) {
            $this->db->table('lookout_issue_monitors')->insert(['issue_id' => $id, 'monitor_id' => $monitor]);
        }
    }

    public function remove(array $issue): void
    {
        if ($issue['kind'] === 'planned') {
            $this->release($issue, ($this->lookoutClock)());
        }
        $this->db->table('lookout_reports')->eq('issue_id', $issue['id'])->update(['issue_id' => null]);
        $this->db->table(self::TABLE)->eq('id', $issue['id'])->remove();
        $this->lookoutShown->refresh((int) $issue['project_id']);
    }

    /** The card of these outages, new or known, belongs to their issues too. @param list<int> $incidents */
    public function carded(array $incidents, int $task): void
    {
        foreach ($incidents as $incident) {
            $issue = $this->ofIncident($incident);
            if ($issue !== null) {
                $this->db->table(self::TABLE)->eq('id', $issue['id'])->update(['task_id' => $task]);
            }
        }
    }

    // --- Reading -----------------------------------------------------------------------------------------------------

    public function find(int $id): ?array
    {
        return $this->db->table(self::TABLE)->eq('id', $id)->findOne() ?: null;
    }

    public function ofIncident(int $incident): ?array
    {
        $id = (int) $this->db->table('lookout_issue_incidents')->eq('incident_id', $incident)->findOneColumn('issue_id');

        return $id === 0 ? null : $this->find($id);
    }

    /** @return list<array> */
    public function incidents(int $id): array
    {
        $ids = array_column($this->db->table('lookout_issue_incidents')->eq('issue_id', $id)->findAll(), 'incident_id');

        return $ids === [] ? [] : $this->db->table(Incidents::TABLE)->in('id', $ids)->asc('id')->findAll();
    }

    /** @return list<array> */
    public function openIncidents(int $id): array
    {
        return array_values(array_filter($this->incidents($id), static fn (array $i): bool => $i['ended_at'] === null));
    }

    /** @return list<int> */
    public function monitorIds(int $id): array
    {
        return array_map(intval(...), array_column($this->db->table('lookout_issue_monitors')->eq('issue_id', $id)->asc('monitor_id')->findAll(), 'monitor_id'));
    }

    /** @return list<array> */
    public function monitors(int $id): array
    {
        $ids = $this->monitorIds($id);

        return $ids === [] ? [] : $this->db->table(Monitors::TABLE)->in('id', $ids)->asc('id')->findAll();
    }

    /** @return list<array> oldest first */
    public function updates(int $id, bool $team): array
    {
        return $this->db->table('lookout_updates')->eq('issue_id', $id)->eq('team', (int) $team)->asc('at')->asc('id')->findAll();
    }

    public function hasRoom(array $issue, bool $team, int $most = self::UPDATES): bool
    {
        return $this->db->table('lookout_updates')->eq('issue_id', $issue['id'])->eq('team', (int) $team)->count() < $most;
    }

    /** Since when every one of its outages is over, or null. */
    public function worksSince(array $issue): ?int
    {
        return $issue['stage'] === 'over' ? null : self::allOver($this->incidents((int) $issue['id']));
    }

    /** When the last of these outages ended, or null while there is one, or none at all. */
    public static function allOver(array $incidents): ?int
    {
        return $incidents === [] || array_any($incidents, static fn (array $i): bool => $i['ended_at'] === null) ? null : max(array_map(static fn (array $i): int => (int) $i['ended_at'], $incidents));
    }

    /** What the team calls it while it has no title. */
    public function name(array $issue): string
    {
        if ($issue['title'] !== '') {
            return $issue['title'];
        }
        $names = array_column($this->monitors((int) $issue['id']), 'name');

        return match (count($names)) {
            0 => e('An outage'),
            1 => e('%s is down', $names[0]),
            2 => e('%s and %s are down', ...$names),
            default => e('%s and %d more are down', $names[0], count($names) - 1),
        };
    }

    /** Whether a person has said anything in it that visitors could read. */
    private function isWritten(array $issue): bool
    {
        return (int) $issue['shown'] !== 0 || $issue['title'] !== '';
    }

    private function insert(int $project, array $values, int $now, int $user): int
    {
        do {
            $key = self::key();
        } while ($this->db->table(self::TABLE)->eq('public_key', $key)->exists());

        return (int) $this->db->table(self::TABLE)->persist($values + (($values['shown'] ?? 0) === 1 ? ['shown_at' => $now] : []) + ['project_id' => $project, 'public_key' => $key, 'created_by' => $user, 'created_at' => $now]);
    }

    /** Eight letters and digits that can't be mistaken for each other. It names a thing in public without counting anything. */
    public static function key(): string
    {
        $from = 'abcdefghjkmnpqrstuvwxyz23456789';
        $key = '';
        while (strlen($key) < 8) {
            $key .= $from[random_int(0, 30)];
        }

        return $key;
    }
}
