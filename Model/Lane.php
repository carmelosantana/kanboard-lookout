<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;

/** The swimlane with a card for every issue. It is made when the first card comes, and it may be renamed or closed. */
final class Lane extends Base
{
    public const NAME = 'Issues';

    /** Where a new card goes, as values for core's task creation. Empty: the project's usual place. @return array{swimlane_id?: int} */
    public function place(int $project): array
    {
        $settings = $this->lookoutSettings->project($project);
        if (!$settings['lane']) {
            return [];
        }
        $lane = $this->saved($project, $settings['lane_id']) ?? $this->named($project);
        if ($lane === null) {
            $this->swimlaneModel->create($project, self::NAME, e('What Lookout found and what visitors reported.'));
            $lane = $this->named($project); // also when somebody else made it in the same moment
        }
        if ($lane === null || (int) $lane['is_active'] !== 1) {
            return [];
        }
        if ((int) $lane['id'] !== $settings['lane_id']) {
            $this->lookoutSettings->saveProject($project, ['lane_id' => (int) $lane['id']]);
        }

        return ['swimlane_id' => (int) $lane['id']];
    }

    /** What the lane is called now, or would be. */
    public function name(int $project): string
    {
        return $this->saved($project, $this->lookoutSettings->project($project)['lane_id'])['name'] ?? self::NAME;
    }

    /** A card for something a person wrote. The board is the team's, so it may say what visitors don't read. */
    public function card(array $issue): ?int
    {
        $project = (int) $issue['project_id'];
        $place = $this->place($project);
        if ($place === []) {
            return null;
        }
        $task = (int) $this->taskCreationModel->create($place + [
            'project_id' => $project, 'title' => $this->lookoutIssues->name($issue), 'color_id' => $issue['kind'] === 'planned' ? 'blue' : 'red',
            'description' => implode("\n\n", array_column($this->lookoutIssues->updates((int) $issue['id'], false), 'body')) . "\n\n" . $this->link($issue),
        ] + ($issue['kind'] === 'planned' ? ['date_started' => (int) $issue['started_at'], 'date_due' => (int) $issue['ended_at']] : []));

        return $task > 0 ? $task : null;
    }

    /** For a card's text. Whoever follows it needs the right to read the issue. */
    public function link(array $issue): string
    {
        return '[' . e('Open the issue') . '](' . $this->helper->url->to('LookoutController', 'issue', ['plugin' => 'Lookout', 'project_id' => $issue['project_id'], 'id' => $issue['id']], '', true) . ')';
    }

    /** A card went to another project, so it is not ours any more. Whatever had it can get a new one here. */
    public function left(int $task): void
    {
        $project = (int) $this->db->table('tasks')->eq('id', $task)->findOneColumn('project_id');
        foreach ([Issues::TABLE, Incidents::TABLE, Reports::TABLE] as $table) {
            $this->db->table($table)->eq('task_id', $task)->neq('project_id', $project)->update(['task_id' => null]);
        }
    }

    private function saved(int $project, int $id): ?array
    {
        return $id === 0 ? null : ($this->db->table('swimlanes')->eq('id', $id)->eq('project_id', $project)->findOne() ?: null);
    }

    private function named(int $project): ?array
    {
        return $this->swimlaneModel->getByName($project, self::NAME) ?: null;
    }
}
