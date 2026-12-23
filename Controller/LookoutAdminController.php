<?php

namespace Kanboard\Plugin\Lookout\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Lookout\Model\Settings;

/** The whole server's switches and limits. Administrators only, and only in the page. */
final class LookoutAdminController extends BaseController
{
    /** @param array<string, string> $errors by field */
    public function index(array $errors = [], ?array $values = null): void
    {
        $settings = $this->lookoutSettings;
        $limits = [];
        foreach (array_keys(Settings::LIMITS) as $name) {
            $limits[$name] = $values[$name] ?? $settings->limit($name);
        }
        $this->response->html($this->helper->layout->config('Lookout:admin/index', [
            'title' => t('Settings') . ' &gt; Lookout', 'errors' => $errors, 'limits' => $limits,
            'stops' => array_combine(Settings::SWITCHES, array_map($settings->stoppedAt(...), Settings::SWITCHES)),
            'ranges' => $values['ranges'] ?? implode("\n", $settings->savedRanges()), 'own' => $values['own'] ?? implode("\n", $settings->ownAddresses()),
            'witnesses' => $values['witnesses'] ?? implode("\n", $settings->witnesses()), 'agents' => $settings->agentsMayPause(),
            'engine' => $this->lookoutOverview->engine($this->now()), 'now' => $this->now(), 'mail' => $this->lookoutOutside->mailWorks(),
            'counts' => ['monitors' => $this->db->table('lookout_monitors')->count(), 'open' => $this->db->table('lookout_incidents')->isNull('ended_at')->count(), 'waiting' => $this->db->table('lookout_outbox')->isNull('sent_at')->count()],
            'projects' => $this->projects(),
        ]));
    }

    public function save(): void
    {
        $this->posted();
        $values = $this->request->getRawFormValues();
        $lists = [];
        foreach (['ranges', 'own', 'witnesses'] as $name) {
            $lists[$name] = is_string($values[$name] ?? null) ? $values[$name] : '';
        }
        $wrong = $this->lookoutSettings->saveLists($lists);
        if ($wrong !== null) {
            $this->index($wrong, $lists + $values);

            return;
        }
        foreach (Settings::SWITCHES as $switch) {
            $this->lookoutSettings->stop($switch, ($values[$switch] ?? '') !== '1', $this->now());
        }
        $this->lookoutSettings->saveLimits($values);
        $this->configModel->save(['lookout_agents_pause' => ($values['agents'] ?? '') === '1' ? 1 : 0]);
        $this->flash->success(t('Settings saved successfully.'));
        $this->response->redirect($this->helper->url->to('LookoutAdminController', 'index', ['plugin' => 'Lookout']));
    }

    /** Stops or resumes one project's checks. */
    public function project(): void
    {
        $this->posted();
        $id = (int) $this->request->getRawValue('project');
        if (!$this->projectModel->exists($id)) {
            throw new AccessForbiddenException();
        }
        $this->lookoutSettings->saveProject($id, ['stopped' => $this->request->getRawValue('stop') === '1' ? $this->now() : 0]);
        if ($this->request->getRawValue('stop') !== '1') {
            $this->lookoutSettings->forgiveBeats($this->now(), $id);
        }
        $this->flash->success(t('Saved.'));
        $this->response->redirect($this->helper->url->to('LookoutAdminController', 'index', ['plugin' => 'Lookout']));
    }

    /** @return list<array{id: int, name: string, monitors: int, stopped: int}> */
    private function projects(): array
    {
        $names = $this->projectModel->getList(false);
        $projects = [];
        foreach ($this->db->table('lookout_monitors')->columns('project_id', 'COUNT(*) AS n')->groupBy('project_id')->findAll() as $row) {
            $projects[] = ['id' => (int) $row['project_id'], 'name' => $names[$row['project_id']] ?? '#' . $row['project_id'], 'monitors' => (int) $row['n'], 'stopped' => $this->lookoutSettings->project((int) $row['project_id'])['stopped']];
        }
        usort($projects, static fn (array $a, array $b): int => $b['monitors'] <=> $a['monitors']);

        return $projects;
    }

    private function posted(): void
    {
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkReusableCSRFParam();
    }

    private function now(): int
    {
        return ($this->lookoutClock)();
    }
}
