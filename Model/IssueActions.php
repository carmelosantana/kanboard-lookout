<?php

namespace Kanboard\Plugin\Lookout\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/** Everything a person or an agent can ask for about issues, planned work and the board. The page, the API and the MCP tools all come through here. */
final class IssueActions extends Base
{
    public const PAGE_SIZE = 50;
    /** Minutes until the next update, at most: a week. */
    public const PROMISE = 10080;
    /** Planned work: up to two weeks long and a year ahead. */
    private const LONGEST = 14 * 86400;
    private const AHEAD = 366 * 86400;

    public function issues(mixed $projectId, mixed $open = false, mixed $before = 0): array
    {
        $project = $this->lookoutAccess->need('read', $projectId);
        $query = $this->db->table(Issues::TABLE)->eq('project_id', $project)->desc('id')->limit(self::PAGE_SIZE + 1);
        if ($open) {
            $query->neq('stage', 'over');
        }
        if (Take::whole($before, 'before') > 0) {
            $query->lt('id', (int) $before);
        }
        $rows = $query->findAll();

        return ['issues' => array_map($this->brief(...), array_slice($rows, 0, self::PAGE_SIZE)), 'more' => count($rows) > self::PAGE_SIZE];
    }

    public function issue(mixed $id): array
    {
        return $this->view($this->lookoutAccess->issue('read', $id));
    }

    /** @param mixed $starts and $ends only for planned work, as a time such as 2027-01-18T05:00:00Z or seconds since 1970 */
    public function create(mixed $projectId, mixed $kind, mixed $title, mixed $monitors = [], mixed $stage = null, mixed $text = '', mixed $next = null, mixed $show = false, mixed $starts = null, mixed $ends = null): array
    {
        $project = $this->lookoutAccess->need($show ? 'show' : 'draft', $projectId);
        $now = $this->now();
        if (!is_string($kind) || !isset(Issues::STAGES[$kind])) {
            throw new InvalidArgumentException('kind is one of ' . implode(', ', array_keys(Issues::STAGES)) . '.');
        }
        $title = Take::line($title, Issues::TITLE, e('Give it a title of up to %d characters.', Issues::TITLE));
        $text = Take::text($text, Issues::TEXT, true);
        $values = ['kind' => $kind, 'title' => $title, 'shown' => (int) (bool) $show, 'stage' => $this->stage($kind, $stage ?? Issues::STAGES[$kind][0], ['over'])];
        $values += $kind === 'planned' ? $this->window($starts, $ends, $now) + ['holds' => 0] : ['started_at' => $starts === null ? $now : min($now, Take::time($starts, 'starts_at'))];
        if ($kind === 'planned') {
            $values['holds'] = (int) (!$this->lookoutAccess->isAgent() || ($show && $values['ended_at'] - max($now, $values['started_at']) <= 60 * Access::AGENT_HOLD));
        }
        $next = $kind === 'planned' ? null : $this->next($next);
        $monitors = $this->ours($project, $monitors);

        $id = $this->lookoutTurns->take(function () use ($project, $values, $monitors, $text, $next, $now): int {
            $user = $this->lookoutAccess->userId();
            $id = $this->lookoutIssues->add($project, $values, $monitors, $user, $now);
            if ($text !== '') {
                $this->lookoutIssues->write($this->lookoutIssues->find($id), $values['stage'], $text, $next, $user, $now);
            }

            return $id;
        });
        $task = $this->lookoutLane->card($this->lookoutIssues->find($id));
        if ($task !== null) {
            $this->lookoutLane->held($task, $project, fn () => $this->lookoutIssues->set($this->lookoutIssues->find($id), ['task_id' => $task]));
        }

        return $this->issue($id);
    }

    /** An update for visitors. They read it at once if the issue is shown, or if $show says to show it. */
    public function write(mixed $id, mixed $stage, mixed $text, mixed $next = null, mixed $show = null, mixed $title = null): array
    {
        $text = Take::text($text, Issues::TEXT);
        $this->lookoutTurns->take(function () use ($id, $stage, $text, $next, $show, $title): void {
            $issue = $this->lookoutAccess->issue($show ? 'show' : 'draft', $id);
            $stage = $this->stage($issue['kind'], $stage ?? $issue['stage']);
            $next = $issue['kind'] === 'planned' ? null : $this->next($next);
            $changes = $this->shown($issue, $show ? true : null, $title);
            if ($stage !== 'over' || $issue['stage'] === 'over') { // the end can always be told
                $this->room($issue, false);
            }
            if ($stage === 'under_way' && $issue['stage'] === 'announced') {
                $this->agentMayHold($issue, $this->now(), (int) $issue['ended_at']);
            }
            $this->change($issue, $changes);
            $this->lookoutIssues->write($this->lookoutIssues->find((int) $issue['id']), $stage, $text, $next, $this->lookoutAccess->userId(), $this->now());
        });

        return $this->issue($id);
    }

    /** @param mixed $changes any of title, monitor_ids, starts_at and ends_at */
    public function edit(mixed $id, mixed $changes): array
    {
        $changes = is_array($changes) ? array_filter($changes, static fn (mixed $v): bool => $v !== null) : [];
        if ($changes === [] || array_diff(array_keys($changes), ['title', 'monitor_ids', 'starts_at', 'ends_at']) !== []) {
            throw new InvalidArgumentException('Send any of title, monitor_ids, starts_at, ends_at.');
        }
        $this->lookoutTurns->take(fn () => $this->editNow($this->lookoutAccess->issue('draft', $id), $changes));

        return $this->issue($id);
    }

    private function editNow(array $issue, array $changes): void
    {
        $values = isset($changes['title']) ? ['title' => Take::line($changes['title'], Issues::TITLE, e('Give it a title of up to %d characters.', Issues::TITLE))] : [];
        $monitors = isset($changes['monitor_ids']) ? $this->ours((int) $issue['project_id'], $changes['monitor_ids']) : null;
        if (isset($changes['starts_at']) || isset($changes['ends_at'])) {
            if ($issue['kind'] !== 'planned' || $issue['stage'] === 'over') {
                throw new InvalidArgumentException(e('Only planned work has a time that can be changed.'));
            }
            $values += $this->window($changes['starts_at'] ?? (int) $issue['started_at'], $changes['ends_at'] ?? (int) $issue['ended_at'], $this->now(), $issue['stage'] === 'under_way');
        }
        if ($issue['kind'] === 'planned') {
            if ($monitors !== null || isset($values['ended_at'])) {
                $this->agentMayHold($issue, $issue['stage'] === 'under_way' ? $this->now() : max($this->now(), $values['started_at'] ?? (int) $issue['started_at']), $values['ended_at'] ?? (int) $issue['ended_at']);
            }
            if (!$this->lookoutAccess->isAgent() && $issue['stage'] !== 'over') {
                $values['holds'] = 1; // a person looked at the plan
            }
            $this->lookoutIssues->pass($issue, $values, $monitors, $this->now());

            return;
        }
        if ($monitors !== null) {
            $this->lookoutIssues->concern((int) $issue['id'], $monitors);
            $values['everywhere'] = (int) ($monitors === []);
        }
        $this->lookoutIssues->set($issue, $values);
    }

    /** Puts right what an update says. Visitors see that it was changed. */
    public function correct(mixed $id, mixed $update, mixed $text): array
    {
        $text = Take::text($text, Issues::TEXT);
        $this->lookoutTurns->take(function () use ($id, $update, $text): void {
            $issue = $this->lookoutAccess->issue('draft', $id);
            $row = $this->db->table('lookout_updates')->eq('id', Take::whole($update, 'update_id'))->eq('issue_id', $issue['id'])->eq('team', 0)->findOne();
            if (!$row) {
                throw new InvalidArgumentException(e('There is no such update.'));
            }
            if ($row['body'] !== $text) {
                $this->db->table('lookout_updates')->eq('id', $row['id'])->update(['body' => $text, 'edited_at' => $this->now()]);
                $this->lookoutShown->refresh((int) $issue['project_id']);
            }
        });

        return $this->issue($id);
    }

    /** A note for the team. It is never on a page. */
    public function note(mixed $id, mixed $text): array
    {
        $issue = $this->lookoutAccess->issue('note', $id);
        $text = Take::text($text, Issues::TEXT);
        $this->lookoutTurns->take(function () use ($issue, $text): void {
            $this->room($issue, true);
            $this->lookoutIssues->note($issue, $text, $this->lookoutAccess->userId(), $this->now());
        });

        return $this->issue($id);
    }

    public function take(mixed $id): array
    {
        $this->lookoutIssues->take($this->lookoutAccess->issue('take', $id), $this->lookoutAccess->userId(), $this->now());

        return $this->issue($id);
    }

    public function show(mixed $id, mixed $show, mixed $title = null): array
    {
        $this->lookoutTurns->take(function () use ($id, $show, $title): void {
            $issue = $this->lookoutAccess->issue('show', $id);
            $this->change($issue, $this->shown($issue, (bool) $show, $title));
        });

        return $this->issue($id);
    }

    public function remove(mixed $id): array
    {
        return $this->lookoutTurns->take(function () use ($id): array {
            $issue = $this->lookoutAccess->issue('draft', $id);
            $this->lookoutIssues->remove($issue);

            return ['removed' => (int) $issue['id']];
        });
    }

    // --- The board ---------------------------------------------------------------------------------------------------

    public function board(mixed $projectId): array
    {
        $project = $this->lookoutAccess->need('read', $projectId);
        $settings = $this->lookoutSettings->project($project);
        $columns = array_map(static fn (array $c): array => ['column_id' => (int) $c['id'], 'title' => $c['title'], 'stage' => $settings['stages'][(int) $c['id']] ?? null], $this->columnModel->getAll($project));

        return ['lane' => $settings['lane'], 'swimlane_id' => $settings['lane_id'] ?: null, 'columns' => $columns];
    }

    /** @param mixed $stages column id => stage. A column that is left out changes nothing. Null keeps them as they are */
    public function setBoard(mixed $projectId, mixed $lane = null, mixed $stages = null): array
    {
        $project = $this->lookoutAccess->need('board', $projectId);
        $changes = $lane === null ? [] : ['lane' => (bool) $lane];
        if ($stages !== null) {
            $this->lookoutAccess->need('show', $project); // a card in such a column speaks to visitors
            $known = array_map(intval(...), array_column($this->columnModel->getAll($project), 'id'));
            $changes['stages'] = [];
            foreach (is_array($stages) ? array_filter($stages, static fn (mixed $s): bool => $s !== null && $s !== '') : throw new InvalidArgumentException('stages maps column ids to stages.') as $column => $stage) {
                if (!in_array((int) $column, $known, true)) {
                    throw new InvalidArgumentException(e('That column is not on this board.'));
                }
                $changes['stages'][(int) $column] = $this->stage('outage', $stage, ['over']);
            }
        }
        if ($changes === []) {
            throw new InvalidArgumentException('Send lane, stages or both.');
        }
        $this->lookoutSettings->saveProject($project, $changes);

        return $this->board($project);
    }

    /** Says what one column means. `nothing` or null: moving a card there changes nothing. The other columns stay as they are. */
    public function setColumn(mixed $projectId, mixed $column, mixed $stage): array
    {
        $project = $this->lookoutAccess->need('board', $projectId);
        $column = Take::whole($column, 'column_id');

        return $this->lookoutTurns->take(fn (): array => $this->setBoard($project, null, [$column => $stage === 'nothing' ? null : $stage] + $this->lookoutSettings->project($project)['stages']));
    }

    // --- Shared ------------------------------------------------------------------------------------------------------

    /** @return array{shown?: int, title?: string} */
    private function shown(array $issue, mixed $show, mixed $title): array
    {
        $changes = $title === null || $title === '' ? [] : ['title' => Take::line($title, Issues::TITLE, e('Give it a title of up to %d characters.', Issues::TITLE))];
        if ($show !== null) {
            $changes['shown'] = $show ? 1 : -1;
        }
        if ($show && ($changes['title'] ?? $issue['title']) === '') {
            throw new InvalidArgumentException(e('Give it a title first. Visitors read it.'));
        }

        return $changes;
    }

    private function change(array $issue, array $changes): void
    {
        $this->lookoutIssues->set($issue, $changes);
        if (($changes['shown'] ?? 0) === 1 && (int) $issue['shown'] !== 1) {
            $this->lookoutIssues->joined($issue, $this->now());
        }
    }

    /** Planned work that sets maintenance is maintenance, and an agent's ends within the hour. @param int $from when the sites are held, which is now once the work has begun */
    private function agentMayHold(array $issue, int $from, int $until): void
    {
        if ((int) $issue['holds'] === 1 && $until - $from > 60 * Access::AGENT_HOLD && $this->lookoutAccess->isAgent()) {
            throw new AccessDeniedException();
        }
    }

    private function stage(string $kind, mixed $stage, array $without = []): string
    {
        $all = array_values(array_diff(Issues::STAGES[$kind], $without));
        if (!is_string($stage) || !in_array($stage, $all, true)) {
            throw new InvalidArgumentException(in_array($stage, $without, true) ? e('Only a person can say that it is over, with an update.') : 'stage is one of ' . implode(', ', $all) . '.');
        }

        return $stage;
    }

    /** @return ?int minutes until the next update */
    private function next(mixed $minutes): ?int
    {
        if ($minutes === null || $minutes === '' || (int) $minutes === 0) {
            return null;
        }
        $minutes = Take::whole($minutes, 'next_minutes');
        if ($minutes > self::PROMISE) {
            throw new InvalidArgumentException(e('Promise the next update within a week.'));
        }

        return $minutes;
    }

    /** @return array{started_at: int, ended_at: int} */
    private function window(mixed $starts, mixed $ends, int $now, bool $running = false): array
    {
        [$from, $to] = [Take::time($starts, 'starts_at'), Take::time($ends, 'ends_at')];
        if ($to <= $from || $to - $from > self::LONGEST) {
            throw new InvalidArgumentException(e('The end has to be after the start, and within two weeks of it.'));
        }
        if ($running && $from > $now) {
            throw new InvalidArgumentException(e('This work has begun, so its start can\'t be later than now.'));
        }
        if ($to <= $now || $from > $now + self::AHEAD || (!$running && $from < $now - 86400)) {
            throw new InvalidArgumentException(e('Choose a time that is still ahead.'));
        }

        return ['started_at' => $from, 'ended_at' => $to];
    }

    /** Monitors of this project. @return list<int> */
    private function ours(int $project, mixed $ids): array
    {
        $known = array_map(intval(...), array_column($this->lookoutMonitors->forProject($project), 'id'));
        $ids = is_array($ids) ? array_values(array_unique(array_map(static fn (mixed $id): int => is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0, $ids))) : throw new InvalidArgumentException('monitor_ids is a list.');
        if (array_diff($ids, $known) !== []) {
            throw new InvalidArgumentException(e('Choose monitors of this project.'));
        }

        return $ids;
    }

    private function room(array $issue, bool $team): void
    {
        if (!$this->lookoutIssues->hasRoom($issue, $team)) {
            throw new InvalidArgumentException($team ? e('This issue has reached its number of notes.') : e('This issue has reached its number of updates.'));
        }
    }

    private function brief(array $i): array
    {
        $late = $i['kind'] === 'planned' ? ($i['stage'] === 'over' ? null : $i['ended_at']) : $i['promise_at'];

        return [
            'id' => (int) $i['id'], 'project_id' => (int) $i['project_id'], 'kind' => $i['kind'], 'title' => $this->lookoutIssues->name($i), 'stage' => $i['stage'], 'shown' => (int) $i['shown'] === 1, 'written' => $i['title'] !== '', 'maintenance' => (int) $i['holds'] === 1,
            'monitor_ids' => $this->lookoutIssues->monitorIds((int) $i['id']), 'started_at' => Take::iso($i['started_at']), 'ended_at' => Take::iso($i['ended_at']), 'next_update_by' => Take::iso($i['promise_at']),
            'overdue' => $late !== null && (int) $late < $this->now(), 'promises' => ['kept' => (int) $i['kept'], 'late' => (int) $i['late']], 'works_since' => Take::iso($this->lookoutIssues->worksSince($i)),
            'taken_by' => $this->who((int) $i['taken_by']), 'taken_at' => Take::iso($i['taken_at']), 'task_id' => $i['task_id'] === null ? null : (int) $i['task_id'], 'reports' => $this->lookoutReports->count((int) $i['id']),
        ];
    }

    private function view(array $i): array
    {
        $id = (int) $i['id'];

        return $this->brief($i) + [
            'updates' => array_map(static fn (array $u): array => ['id' => (int) $u['id'], 'at' => Take::iso($u['at']), 'stage' => $u['stage'], 'text' => $u['body'], 'edited_at' => Take::iso($u['edited_at'])], $this->lookoutIssues->updates($id, false)),
            'notes' => array_map(fn (array $u): array => ['id' => (int) $u['id'], 'at' => Take::iso($u['at']), 'by' => $this->who((int) $u['user_id']), 'text' => $u['body']], $this->lookoutIssues->updates($id, true)),
            'incident_ids' => array_map(static fn (array $o): int => (int) $o['id'], $this->lookoutIssues->incidents($id)),
        ];
    }

    private function who(int $user): ?string
    {
        return $user === 0 ? null : ($this->db->table('users')->eq('id', $user)->findOneColumn('username') ?: null);
    }

    private function now(): int
    {
        return ($this->lookoutClock)();
    }
}
