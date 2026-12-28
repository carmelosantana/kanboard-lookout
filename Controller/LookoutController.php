<?php

namespace Kanboard\Plugin\Lookout\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Plugin\Lookout\Model\Actions;

/** The pages any member of the project can read. */
final class LookoutController extends BaseController
{
    use Pages;

    public function overview(): void
    {
        $this->show('overview', t('Lookout'), $this->roster((int) $this->getProject()['id']) + ['selecting' => $this->request->getStringParam('select') === '1']);
    }

    /** The parts of the overview that change by themselves. */
    public function live(): void
    {
        $project = (int) $this->getProject()['id'];
        $params = $this->roster($project) + ['pid' => $project, 'now' => $this->now(), 'work' => $this->lookoutAccess->may('take', $project), 'manage' => $this->lookoutAccess->may('create', $project), 'selecting' => false,
            'engine' => $this->lookoutOverview->engine($this->now()), 'stopped' => $this->lookoutOverview->stopped($project)];
        $this->response->json(['any' => $params['all'] !== [], 'say' => $this->template->render('Lookout:partial/say', $params), 'roster' => $this->template->render('Lookout:partial/roster', $params), 'origin' => $this->template->render('Lookout:partial/origin', $params)]);
    }

    public function monitor(): void
    {
        $project = (int) $this->getProject()['id'];
        $monitor = $this->theMonitor($project);
        $id = (int) $monitor['id'];
        $now = $this->now();
        $range = $this->request->getStringParam('range', '24h');
        $range = is_string($range) && isset(Actions::RANGES[$range]) ? $range : '24h';
        $length = Actions::RANGES[$range];
        $web = $monitor['kind'] === 'web';
        $row = array_find($this->lookoutOverview->rows($project, $now), static fn (array $r): bool => (int) $r['m']['id'] === $id);
        $this->show('monitor', $monitor['name'], [
            'row' => $row, 'm' => $monitor, 'range' => $range, 'length' => $length,
            'sum' => $web ? $this->lookoutHistory->availability([$id], $length, $now)[$id] : null,
            'series' => $web ? $this->lookoutHistory->series($monitor, $length, $now) : [],
            'days' => $web ? $this->lookoutHistory->days($id, 90, $now) : [],
            'incidents' => $this->db->table('lookout_incidents')->eq('monitor_id', $id)->desc('id')->limit(20)->findAll(),
            'options' => $this->lookoutMonitors::options($monitor),
            'settings' => $this->request->getStringParam('settings') === '1' && $this->lookoutAccess->may('request', $project),
            'vault' => isset($this->container['vaultSecrets']),
        ]);
    }

    public function incidents(): void
    {
        $project = (int) $this->getProject()['id'];
        $this->show('incidents', t('Incidents'), [
            'incidents' => $this->db->table('lookout_incidents')->eq('project_id', $project)->desc('id')->limit(100)->findAll(),
            'names' => array_column($this->lookoutMonitors->forProject($project), 'name', 'id'),
        ], 'incidents');
    }

    public function incident(): void
    {
        $incident = $this->theIncident((int) $this->getProject()['id']);
        $id = (int) $incident['id'];
        $this->show('incident', t('Incident #%d', $id), [
            'i' => $incident, 'm' => $this->lookoutMonitors->find((int) $incident['monitor_id']), 'events' => $this->lookoutEvents->ofIncident($id),
            'told' => $this->db->table('lookout_outbox')->eq('incident_id', $id)->in('outcome', ['sent', 'digest'])->asc('id')->findAll(),
        ], 'incidents');
    }

    /** Outages and planned work in people's words, and the pages visitors read them on. */
    public function issues(): void
    {
        $project = (int) $this->getProject()['id'];
        $issues = $this->lookoutIssueActions->issues($project)['issues'];
        $this->show('issues', t('Issues'), [
            'running' => array_filter($issues, static fn (array $i): bool => !in_array($i['stage'], ['over', 'announced'], true)), 'ahead' => array_reverse(array_filter($issues, static fn (array $i): bool => $i['stage'] === 'announced')),
            'past' => array_filter($issues, static fn (array $i): bool => $i['stage'] === 'over'), 'pages' => array_map(fn (array $p): array => $p + ['address' => $this->container['porchPages']->address($p)], $this->lookoutShown->pages($project)), 'porch' => isset($this->container['porchPages']),
            'waiting' => count(array_filter($this->lookoutPageActions->reports($project)['reports'], static fn (array $r): bool => $r['state'] === 'received')), 'reported' => $this->db->table('lookout_reports')->eq('project_id', $project)->exists(),
        ], 'issues');
    }

    public function issue(): void
    {
        $project = (int) $this->getProject()['id'];
        $row = $this->issueOf($project);
        $issue = $this->lookoutIssueActions->issue((int) $row['id']);
        $this->show('issue', $issue['title'], [
            'i' => $issue, 'row' => $row, 'monitors' => $this->lookoutMonitors->forProject($project), 'incidents' => $this->lookoutIssues->incidents((int) $row['id']), 'names' => array_column($this->lookoutMonitors->forProject($project), 'name', 'id'),
            'pages' => $this->lookoutShown->pages($project), 'mayWrite' => $this->lookoutAccess->may($issue['shown'] ? 'show' : 'draft', $project), 'mayShow' => $this->lookoutAccess->may('show', $project),
        ], 'issues');
    }

    /** What visitors reported: which service, when, and what became of it. Their words are on the board. */
    public function reports(): void
    {
        $project = (int) $this->getProject()['id'];
        $this->show('reports', t('Reports from visitors'), ['reports' => $this->lookoutPageActions->reports($project)['reports'], 'openIssues' => array_filter($this->lookoutIssueActions->issues($project, true)['issues'], static fn (array $i): bool => $i['kind'] === 'outage')], 'issues');
    }

    /** The sites Footfall knows and what became of each. */
    public function found(): void
    {
        $project = (int) $this->getProject()['id'];
        $this->show('found', t('Found in Footfall'), ['sites' => $this->lookoutSites->found($project), 'on' => $this->lookoutSettings->project($project)['footfall']], 'found');
    }

    private function roster(int $project): array
    {
        $now = $this->now();
        $rows = $this->lookoutOverview->rows($project, $now);
        $search = $this->request->getStringParam('q', '');
        $search = is_string($search) ? mb_substr(trim($search), 0, 80) : '';
        $only = $this->request->getStringParam('only') === 'trouble';

        return [
            'all' => $rows, 'verdict' => $this->lookoutOverview->verdict($project, $rows, $now), 'search' => $search, 'only' => $only,
            'rows' => array_values(array_filter($rows, static fn (array $r): bool => (!$only || !$r['calm']) && ($search === '' || mb_stripos($r['m']['name'] . ' ' . $r['m']['host'], $search) !== false))),
        ];
    }
}
