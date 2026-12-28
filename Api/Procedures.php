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
        $by = fn (string $service): \Closure => function (string $action, mixed ...$args) use ($service): array {
            $this->lookoutAccess->via(Access::API);

            return $this->container[$service]->$action(...$args);
        };
        [$do, $issue, $page] = [$by('lookoutActions'), $by('lookoutIssueActions'), $by('lookoutPageActions')];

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

            'getLookoutIssues' => static fn ($project_id = null, $open = false, $before = 0) => $issue('issues', $project_id, $open, $before),
            'getLookoutIssue' => static fn ($issue_id = null) => $issue('issue', $issue_id),
            'createLookoutIssue' => static fn ($project_id = null, $kind = 'outage', $title = null, $monitor_ids = [], $stage = null, $text = '', $next_minutes = null, $show = false, $starts_at = null, $ends_at = null) => $issue('create', $project_id, $kind, $title, $monitor_ids, $stage, $text, $next_minutes, $show, $starts_at, $ends_at),
            'updateLookoutIssue' => static fn ($issue_id = null, $title = null, $monitor_ids = null, $starts_at = null, $ends_at = null) => $issue('edit', $issue_id, ['title' => $title, 'monitor_ids' => $monitor_ids, 'starts_at' => $starts_at, 'ends_at' => $ends_at]),
            'addLookoutIssueUpdate' => static fn ($issue_id = null, $text = null, $stage = null, $next_minutes = null, $show = null, $title = null) => $issue('write', $issue_id, $stage, $text, $next_minutes, $show, $title),
            'correctLookoutIssueUpdate' => static fn ($issue_id = null, $update_id = null, $text = null) => $issue('correct', $issue_id, $update_id, $text),
            'addLookoutIssueNote' => static fn ($issue_id = null, $text = null) => $issue('note', $issue_id, $text),
            'acknowledgeLookoutIssue' => static fn ($issue_id = null) => $issue('take', $issue_id),
            'showLookoutIssue' => static fn ($issue_id = null, $title = null) => $issue('show', $issue_id, true, $title),
            'hideLookoutIssue' => static fn ($issue_id = null) => $issue('show', $issue_id, false),
            'removeLookoutIssue' => static fn ($issue_id = null) => $issue('remove', $issue_id),
            'getLookoutBoard' => static fn ($project_id = null) => $issue('board', $project_id),
            'updateLookoutBoard' => static fn ($project_id = null, $lane = null, $stages = null) => $issue('setBoard', $project_id, $lane, $stages),

            'getLookoutPage' => static fn ($page_id = null) => $page('page', $page_id),
            'updateLookoutPage' => static fn ($page_id = null, $services = null, $reports = null) => $page('update', $page_id, ['services' => $services, 'reports' => $reports]),
            'getLookoutReports' => static fn ($project_id = null, $before = 0) => $page('reports', $project_id, $before),
            'linkLookoutReport' => static fn ($report_id = null, $issue_id = null) => $page('link', $report_id, $issue_id),
            'answerLookoutReport' => static fn ($report_id = null, $text = null, $fixed = false) => $page('answer', $report_id, $text, $fixed),
        ];
    }
}
