<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;

/** What happened, in order. It feeds an incident's timeline and the change cursor agents read. */
final class Events extends Base
{
    public const TABLE = 'lookout_events';

    /** @param array{id: int, project_id: int} $monitor */
    public function add(array $monitor, string $kind, string $body, int $now, int $user = 0, ?int $incident = null): void
    {
        $this->db->table(self::TABLE)->insert([
            'project_id' => $monitor['project_id'], 'monitor_id' => $monitor['id'], 'incident_id' => $incident, 'at' => $now,
            'kind' => $kind, 'user_id' => $user, 'body' => $body,
        ]);
    }

    /** @return list<array> */
    public function after(int $projectId, int $id, int $limit): array
    {
        return $this->db->table(self::TABLE)->eq('project_id', $projectId)->gt('id', $id)->asc('id')->limit($limit)->findAll();
    }

    public function last(int $projectId): int
    {
        return (int) $this->db->table(self::TABLE)->eq('project_id', $projectId)->desc('id')->findOneColumn('id');
    }

    /** @return list<array> */
    public function ofIncident(int $incidentId): array
    {
        return $this->db->table(self::TABLE)->eq('incident_id', $incidentId)->asc('id')->findAll();
    }
}
