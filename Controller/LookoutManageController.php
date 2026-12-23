<?php

namespace Kanboard\Plugin\Lookout\Controller;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Lookout\Model\Monitors;
use Kanboard\Plugin\Lookout\Model\Secrets;
use Kanboard\Plugin\Lookout\Model\Words;

/** Adding, changing and quieting. For the project's managers. */
final class LookoutManageController extends BaseController
{
    use Pages;

    /** Adds every pasted line. The page's script asks for receipts, a plain form gets a message. */
    public function add(): void
    {
        $project = $this->posted();
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $this->text('addresses'))), static fn (string $l): bool => $l !== ''));
        $receipts = [];
        $ok = $this->attempt(function () use ($project, $lines, &$receipts): void {
            foreach ($this->lookoutActions->create($project, $lines)['results'] as $i => $result) {
                $receipts[] = ['line' => $lines[$i], 'refused' => $result['refused'] ?? null, 'm' => isset($result['monitor']) ? $this->lookoutMonitors->find($result['monitor']['id']) : null];
            }
        });
        if ($this->request->isAjax()) {
            $error = $ok ? null : ($lines === [] ? t('Type an address first.') : t('Add up to %d at once.', Monitors::PASTE));
            $this->flash->getMessage('failure'); // said here, not on the next page
            $this->response->json(['error' => $error, 'items' => array_map(fn (array $r): array => ['id' => $r['refused'] === null ? (int) $r['m']['id'] : 0, 'html' => $this->receipt($project, $r)], $receipts)]);

            return;
        }
        if ($ok) {
            $refused = array_filter($receipts, static fn (array $r): bool => $r['refused'] !== null);
            $added = count($receipts) - count($refused);
            if ($added > 0) {
                $this->flash->success($added === 1 ? e('Watching %s. The first check runs within a minute.', array_values(array_filter($receipts, static fn (array $r): bool => $r['refused'] === null))[0]['m']['name']) : e('Watching %d new sites. Their first checks run within a minute.', $added));
            }
            if ($refused !== []) {
                $this->flash->failure(implode(' ', array_map(static fn (array $r): string => $r['line'] . ': ' . Words::refused($r['refused']), $refused)));
            }
        }
        $this->go('LookoutController', 'overview', $project);
    }

    /** The first check of a site that was just added, for its receipt. */
    public function first(): void
    {
        $project = $this->posted();
        $id = (int) $this->theMonitor($project)['id'];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close(); // so several can run side by side
        }
        $this->attempt(fn () => $this->lookoutActions->first([$id]));
        $monitor = $this->lookoutMonitors->find($id);
        $this->response->json(['html' => $this->receipt($project, ['line' => $monitor['url'], 'refused' => null, 'm' => $monitor, 'done' => true])]);
    }

    public function update(): void
    {
        $project = $this->posted();
        $monitor = $this->theMonitor($project);
        $id = (int) $monitor['id'];
        $changes = [];
        foreach ($monitor['kind'] === 'beat' ? ['name', 'every', 'grace'] : ['name', 'every', 'expect', 'text', 'timeout', 'method'] as $field) {
            if (is_string($this->sent($field))) {
                $changes[$field] = $this->text($field);
            }
        }
        if ($monitor['kind'] === 'web' && is_array($this->sent('header_name'))) {
            $changes['headers'] = [];
            $names = $this->sent('header_name');
            $refs = (array) $this->sent('header_ref');
            foreach ($names as $i => $name) {
                if (is_string($name) && trim($name) !== '') {
                    $changes['headers'][trim($name)] = is_string($refs[$i] ?? null) ? trim($refs[$i]) : '';
                }
            }
        }
        $ok = $this->attempt(fn () => $this->lookoutActions->update([$id], $changes), t('Saved. The next check uses it.'));
        $this->go('LookoutController', 'monitor', $project, ['id' => $id] + ($ok ? [] : ['settings' => 1]));
    }

    /** One action on one or many monitors, from the list or from a monitor's page. */
    public function apply(): void
    {
        $project = $this->posted();
        $ids = $this->theIds($project);
        [$do, $value] = explode(':', $this->text('do') . ':', 3);
        $count = count($ids);
        $minutes = ctype_digit($value) ? (int) $value : 0;
        [$act, $done] = match ($do) {
            'pause' => [fn () => $this->lookoutActions->pause($ids, true), e('Paused. Checks and alerts stay off until someone resumes them.')],
            'resume' => [fn () => $this->lookoutActions->pause($ids, false), e('Resumed. The next run checks again.')],
            'mute' => [fn () => $this->lookoutActions->mute($ids, $minutes), $minutes === 0 ? e('Alerts are on again.') : e('Muted for %s. Checks go on.', Words::span(60 * $minutes))],
            'hold' => [fn () => $this->lookoutActions->maintenance($ids, $minutes), $minutes === 0 ? e('Maintenance is over.') : e('In maintenance for %s. A site that is still down after that raises an alert.', Words::span(60 * $minutes))],
            // The value is in seconds, and a job keeps its own rhythm.
            'every' => [fn () => $this->lookoutActions->update(array_values(array_filter($ids, fn (int $id): bool => $this->lookoutMonitors->find($id)['kind'] === 'web')), ['every' => $minutes]), e('Saved.')],
            default => throw new AccessForbiddenException(),
        };
        $this->attempt($act, $done);
        if ($this->sent('from') === 'monitor' && $count === 1) {
            $this->go('LookoutController', 'monitor', $project, ['id' => $ids[0]]);

            return;
        }
        $this->go('LookoutController', 'overview', $project);
    }

    public function confirm(): void
    {
        $project = $this->getProject();
        $this->response->html($this->template->render('Lookout:page/remove', ['pid' => (int) $project['id'], 'm' => $this->theMonitor((int) $project['id'])]));
    }

    public function remove(): void
    {
        $project = $this->posted();
        $monitor = $this->theMonitor($project);
        $undo = $this->sent('undo') === '1'; // from a receipt, whose page stays
        $done = $this->attempt(fn () => $this->lookoutActions->remove([(int) $monitor['id']]), $undo ? '' : e('%s is no longer watched.', $monitor['name']));
        if ($undo && $this->request->isAjax()) {
            $this->response->json(['removed' => $done]);

            return;
        }
        $this->go('LookoutController', 'overview', $project);
    }

    // --- Jobs that call us --------------------------------------------------------------------------------------------

    public function job(array $params = []): void
    {
        $this->show('job', t('Watch a job'), $params + ['values' => ['name' => '', 'every' => 86400, 'grace' => 600], 'error' => null, 'address' => null, 'm' => null]);
    }

    public function saveJob(): void
    {
        $project = $this->posted();
        $this->needs('create', $project);
        $this->needs('token', $project);
        $values = ['name' => $this->text('name'), 'every' => $this->number('every'), 'grace' => $this->number('grace')];
        $made = $this->lookoutMonitors->addBeat($project, $values['name'], $values['every'] ?: 86400, $values['grace'] ?: 600, $this->now(), $this->lookoutAccess->userId());
        if (isset($made['refused'])) {
            $this->job(['values' => $values, 'error' => Words::refused($made['refused'])]);

            return;
        }
        // Shown now and never again, so there is no redirect to carry it through a session or an address bar.
        $this->job(['address' => $this->beatAddress($made['token']), 'm' => $this->lookoutMonitors->find($made['id'])]);
    }

    public function newAddress(): void
    {
        $project = $this->posted();
        $monitor = $this->theMonitor($project);
        $this->needs('token', $project);
        if ($monitor['kind'] !== 'beat') {
            throw new AccessForbiddenException();
        }
        $token = $this->lookoutMonitors->newToken($monitor);
        $this->lookoutEvents->add($monitor, 'address', '', $this->now(), $this->lookoutAccess->userId());
        $this->job(['address' => $this->beatAddress($token), 'm' => $monitor]);
    }

    // --- Footfall ----------------------------------------------------------------------------------------------------

    public function watch(): void
    {
        $project = $this->posted();
        $this->needs('create', $project);
        $this->attempt(function () use ($project): void {
            $this->lookoutActions->countLookup($project);
            $added = $this->lookoutSites->watch($project, $this->number('site'), $this->now(), $this->lookoutAccess->userId());
            if (isset($added['refused'])) {
                throw new InvalidArgumentException(Words::refused($added['refused']));
            }
        }, t('Watching it. The first check runs within a minute.'));
        $this->go('LookoutController', 'found', $project);
    }

    public function automatic(): void
    {
        $project = $this->posted();
        $this->needs('create', $project);
        $this->lookoutSettings->saveProject($project, ['footfall' => $this->sent('on') === '1']);
        $this->flash->success($this->sent('on') === '1' ? t('New Footfall sites are watched automatically.') : t('New Footfall sites are left alone. The ones watched already stay.'));
        $this->go('LookoutController', 'found', $project);
    }

    // --- Alerts ------------------------------------------------------------------------------------------------------

    public function alerts(): void
    {
        $project = (int) $this->getProject()['id'];
        $this->needs('alerts', $project);
        $managers = array_keys($this->projectUserRoleModel->getAllUsersGroupedByRole($project)['project-manager'] ?? []);
        $settings = $this->lookoutSettings->project($project);
        $this->show('alerts', t('Alerts'), [
            's' => $settings, 'stops' => array_filter(array_combine(['task', 'email', 'hook'], array_map($this->lookoutSettings->stoppedAt(...), ['task', 'email', 'hook']))),
            'mail' => $this->lookoutOutside->mailWorks(), 'reach' => $managers === [] ? 0 : $this->db->table('users')->in('id', $managers)->eq('is_active', 1)->neq('email', '')->count(),
            'vault' => isset($this->container['vaultSecrets']), 'hook' => $settings['hook'] === '' ? null : $this->hookState($settings['hook']),
            'sent' => $this->db->table('lookout_outbox')->eq('project_id', $project)->gt('created_at', $this->now() - 7 * 86400)->desc('id')->limit(20)->findAll(),
            'names' => array_column($this->lookoutMonitors->forProject($project), 'name', 'id'),
        ], 'alerts');
    }

    public function saveAlerts(): void
    {
        $project = $this->posted();
        $this->needs('alerts', $project);
        $hook = trim($this->text('hook'));
        $why = $hook !== '' && !Secrets::isRef($hook) ? e('Put the webhook\'s address into Vault and paste its reference here. It looks like vault://12/password.') : $this->lookoutSecrets->lendHook($project, $this->lookoutAccess->userId(), $hook);
        if ($why !== null) {
            $this->flash->failure(in_array($why, Secrets::REFUSALS, true) ? Words::refused($why) : $why);
        } else {
            $this->lookoutSettings->saveProject($project, ['task' => $this->sent('task') === '1', 'email' => $this->sent('email') === '1']);
            $this->flash->success(t('Saved.'));
        }
        $this->go('LookoutManageController', 'alerts', $project);
    }

    /** Sends one message through a saved channel, clearly marked as a test. Harbor's test button reads the answer. */
    public function test(): void
    {
        $project = $this->posted();
        $this->needs('alerts', $project);
        $channel = $this->request->getStringParam('channel');
        $why = $this->lookoutAlerts->test($project, is_string($channel) ? $channel : '', $this->lookoutAccess->userId(), $this->now());
        $this->response->json(['ok' => $why === null, 'message' => $why ?? e('Sent. It should arrive in a moment.')]);
    }

    // --- Export ------------------------------------------------------------------------------------------------------

    public function export(): void
    {
        $project = (int) $this->getProject()['id'];
        $this->needs('create', $project);
        $what = $this->request->getStringParam('what') === 'incidents' ? 'incidents' : 'monitors';
        $rows = [];
        if ($what === 'monitors') {
            $columns = ['id', 'kind', 'name', 'url', 'status', 'reason', 'every', 'source', 'since', 'certificate_ends'];
            for ($after = 0; $after !== null;) {
                $page = $this->lookoutActions->monitors($project, $after);
                $rows = [...$rows, ...$page['monitors']];
                $after = $page['more'] ? end($page['monitors'])['id'] : null;
            }
        } else {
            $columns = ['id', 'monitor_id', 'reason', 'http_status', 'started_at', 'ended_at', 'times_down', 'acknowledged_by', 'task_id'];
            for ($before = 0; $before !== null;) {
                $page = $this->lookoutActions->incidents($project, false, $before);
                $rows = [...$rows, ...$page['incidents']];
                $before = $page['more'] ? end($page['incidents'])['id'] : null;
            }
        }
        // A cell that starts like a formula gets a quote in front, so a spreadsheet shows it instead of running it.
        $cell = static fn (mixed $v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) === 1 ? "'" . $v : (string) $v;
        $lines = [$columns, ...array_map(static fn (array $r): array => array_map(static fn (string $c): string => $cell($r[$c]), $columns), $rows)];
        $this->response->withFileDownload('lookout-' . $what . '.csv');
        $this->response->csv($lines, true);
    }

    private function receipt(int $project, array $receipt): string
    {
        return $this->template->render('Lookout:partial/receipt', $receipt + ['pid' => $project, 'done' => false, 'now' => $this->now()]);
    }

    private function needs(string $action, int $project): void
    {
        try {
            $this->lookoutAccess->need($action, $project);
        } catch (AccessDeniedException) {
            throw new AccessForbiddenException();
        }
    }

    private function beatAddress(string $token): string
    {
        return $this->helper->url->to('LookoutBeatController', 'beat', ['plugin' => 'Lookout', 'token' => $token], '', true);
    }

    /** Whether Vault would hand the webhook out now, without reading it. */
    private function hookState(string $ref): string
    {
        if (!isset($this->container['vaultSecrets'])) {
            return 'server_off';
        }
        $status = $this->container['vaultSecrets']->describe($ref);

        return $status->ok ? 'ok' : (string) $status->reason;
    }
}
