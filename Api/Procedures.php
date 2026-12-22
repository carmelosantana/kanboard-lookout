<?php

namespace Kanboard\Plugin\Lookout\Api;

use JsonRPC\ProcedureHandler;
use Kanboard\Core\Base;
use Kanboard\Plugin\Lookout\Model\Access;

/** The JSON-RPC procedures. Each one only names its arguments; Actions checks who is asking and what for. */
final class Procedures extends Base
{
    public function register(ProcedureHandler $handler): void
    {
        foreach ($this->all() as $name => $procedure) {
            $handler->withCallback($name, $procedure);
        }
    }

    /** @return array<string, \Closure> */
    public function all(): array
    {
        $do = function (string $action, mixed ...$args): array {
            $this->lookoutAccess->via(Access::API);

            return $this->lookoutActions->$action(...$args);
        };

        return [
            'getLookoutMonitors' => static fn ($project_id = null, $after = 0) => $do('monitors', $project_id, $after),
            'getLookoutMonitor' => static fn ($monitor_id = null) => $do('monitor', $monitor_id),
            'getLookoutHistory' => static fn ($monitor_id = null, $range = '24h') => $do('history', $monitor_id, $range),
            'getLookoutIncidents' => static fn ($project_id = null, $open = false, $before = 0) => $do('incidents', $project_id, $open, $before),
            'getLookoutIncident' => static fn ($incident_id = null) => $do('incident', $incident_id),
            'getLookoutChanges' => static fn ($project_id = null, $cursor = 0) => $do('changes', $project_id, $cursor),
            'createLookoutMonitors' => static fn ($project_id = null, $addresses = null, $every = null) => $do('create', $project_id, $addresses, $every),
            'updateLookoutMonitors' => static fn ($monitor_ids = null, $name = null, $every = null) => $do('update', $monitor_ids, ['name' => $name, 'every' => $every]),
            'checkLookoutMonitorNow' => static fn ($monitor_id = null) => $do('checkNow', $monitor_id),
            'pauseLookoutMonitors' => static fn ($monitor_ids = null) => $do('pause', $monitor_ids, true),
            'resumeLookoutMonitors' => static fn ($monitor_ids = null) => $do('pause', $monitor_ids, false),
            'muteLookoutMonitors' => static fn ($monitor_ids = null, $minutes = null) => $do('mute', $monitor_ids, $minutes),
            'setLookoutMaintenance' => static fn ($monitor_ids = null, $minutes = null) => $do('maintenance', $monitor_ids, $minutes),
            'removeLookoutMonitors' => static fn ($monitor_ids = null) => $do('remove', $monitor_ids),
            'acknowledgeLookoutIncident' => static fn ($incident_id = null) => $do('take', $incident_id),
            'addLookoutIncidentNote' => static fn ($incident_id = null, $text = null) => $do('note', $incident_id, $text),
        ];
    }
}
