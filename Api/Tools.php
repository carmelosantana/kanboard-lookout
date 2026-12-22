<?php

namespace Kanboard\Plugin\Lookout\Api;

use Closure;
use Kanboard\Core\Base;
use Kanboard\Plugin\Lookout\Model\Access;

/** The handlers behind mcp-tools.json. Whoever signed in, an MCP call counts as an agent's. */
final class Tools extends Base
{
    /** @return array<string, Closure> */
    public function handlers(): array
    {
        $do = fn (string $action, Closure $args): Closure => function (array $a) use ($action, $args): array {
            $this->lookoutAccess->via(Access::MCP);

            return $this->lookoutActions->$action(...$args($a));
        };

        return [
            'listMonitors' => $do('monitors', static fn (array $a): array => [$a['project_id'], $a['after'] ?? 0]),
            'getMonitor' => $do('monitor', static fn (array $a): array => [$a['monitor_id']]),
            'getHistory' => $do('history', static fn (array $a): array => [$a['monitor_id'], $a['range'] ?? '24h']),
            'listIncidents' => $do('incidents', static fn (array $a): array => [$a['project_id'], $a['open'] ?? false, $a['before'] ?? 0]),
            'getIncident' => $do('incident', static fn (array $a): array => [$a['incident_id']]),
            'listChanges' => $do('changes', static fn (array $a): array => [$a['project_id'], $a['cursor'] ?? 0]),
            'createMonitors' => $do('create', static fn (array $a): array => [$a['project_id'], $a['addresses'], $a['every'] ?? null]),
            'updateMonitors' => $do('update', static fn (array $a): array => [$a['monitor_ids'], ['name' => $a['name'] ?? null, 'every' => $a['every'] ?? null]]),
            'checkNow' => $do('checkNow', static fn (array $a): array => [$a['monitor_id']]),
            'setMaintenance' => $do('maintenance', static fn (array $a): array => [$a['monitor_ids'], $a['minutes']]),
            'pauseMonitors' => $do('pause', static fn (array $a): array => [$a['monitor_ids'], true]),
            'resumeMonitors' => $do('pause', static fn (array $a): array => [$a['monitor_ids'], false]),
            'removeMonitor' => $do('remove', static fn (array $a): array => [[$a['monitor_id']]]),
            'acknowledge' => $do('take', static fn (array $a): array => [$a['incident_id']]),
            'addNote' => $do('note', static fn (array $a): array => [$a['incident_id'], $a['text']]),
        ];
    }
}
