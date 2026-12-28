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
        $by = fn (string $service): Closure => fn (string $action, Closure $args): Closure => function (array $a) use ($service, $action, $args): array {
            $this->lookoutAccess->via(Access::MCP);

            return $this->container[$service]->$action(...$args($a));
        };
        [$do, $issue, $page] = [$by('lookoutActions'), $by('lookoutIssueActions'), $by('lookoutPageActions')];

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

            'listIssues' => $issue('issues', static fn (array $a): array => [$a['project_id'], $a['open'] ?? false, $a['before'] ?? 0]),
            'getIssue' => $issue('issue', static fn (array $a): array => [$a['issue_id']]),
            'getBoard' => $issue('board', static fn (array $a): array => [$a['project_id']]),
            'getPage' => $page('page', static fn (array $a): array => [$a['page_id']]),
            'listReports' => $page('reports', static fn (array $a): array => [$a['project_id'], $a['before'] ?? 0]),

            // A new issue is always a draft here. Showing it is a tool of its own, which asks for the id twice.
            'draftIssue' => $issue('create', static fn (array $a): array => [$a['project_id'], $a['kind'], $a['title'], $a['monitor_ids'] ?? [], $a['stage'] ?? null, $a['text'] ?? '', $a['next_minutes'] ?? null, false, $a['starts_at'] ?? null, $a['ends_at'] ?? null]),
            'editIssue' => $issue('edit', static fn (array $a): array => [$a['issue_id'], array_intersect_key($a, ['title' => 1, 'monitor_ids' => 1, 'starts_at' => 1, 'ends_at' => 1])]),
            'noteIssue' => $issue('note', static fn (array $a): array => [$a['issue_id'], $a['text']]),
            'acknowledgeIssue' => $issue('take', static fn (array $a): array => [$a['issue_id']]),

            'writeUpdate' => $issue('write', static fn (array $a): array => [$a['issue_id'], $a['stage'] ?? null, $a['text'], $a['next_minutes'] ?? null, $a['show'] ?? null, $a['title'] ?? null]),
            'correctUpdate' => $issue('correct', static fn (array $a): array => [$a['issue_id'], $a['update_id'], $a['text']]),
            'showIssue' => $issue('show', static fn (array $a): array => [$a['issue_id'], true, $a['title'] ?? null]),
            'hideIssue' => $issue('show', static fn (array $a): array => [$a['issue_id'], false]),
            'removeIssue' => $issue('remove', static fn (array $a): array => [$a['issue_id']]),

            // McpServer takes no list of objects, and calls sent side by side must not undo each other: one site or column a call.
            'showService' => $page('put', static fn (array $a): array => [$a['page_id'], $a['monitor_id'], array_intersect_key($a, ['name' => 1, 'group' => 1, 'about' => 1, 'speed' => 1, 'place' => 1])]),
            'hideService' => $page('drop', static fn (array $a): array => [$a['page_id'], $a['monitor_id']]),
            'takeReports' => $page('update', static fn (array $a): array => [$a['page_id'], ['reports' => $a['reports']]]),
            'setLane' => $issue('setBoard', static fn (array $a): array => [$a['project_id'], $a['lane']]),
            'setColumn' => $issue('setColumn', static fn (array $a): array => [$a['project_id'], $a['column_id'], $a['card_stage']]),
            'linkReport' => $page('link', static fn (array $a): array => [$a['report_id'], $a['issue_id'] ?? null]),
            'answerReport' => $page('answer', static fn (array $a): array => [$a['report_id'], $a['text'], $a['fixed'] ?? false]),
        ];
    }
}
