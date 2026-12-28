<?php

namespace Kanboard\Plugin\Lookout\Controller;

use Closure;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Controller\AccessForbiddenException;

/** What Lookout's project pages have in common. */
trait Pages
{
    private function show(string $template, string $title, array $params = [], string $tab = 'overview'): void
    {
        $project = $this->getProject();
        $id = (int) $project['id'];
        $now = $this->now();
        $page = $params + [
            'project' => $project, 'title' => $title, 'tab' => $tab, 'now' => $now, 'pid' => $id,
            'engine' => $this->lookoutOverview->engine($now), 'stopped' => $this->lookoutOverview->stopped($id),
            'quiet' => $this->lookoutSettings->stoppedAt('alerts'), 'ours' => $this->lookoutSettings->silentSince($id),
            'open' => $this->db->table('lookout_incidents')->eq('project_id', $id)->isNull('ended_at')->count(),
            'issues' => $this->db->table('lookout_issues')->eq('project_id', $id)->neq('stage', 'over')->neq('stage', 'announced')->count(),
            'hasFootfall' => isset($this->container['footfallSites']),
            'manage' => $this->lookoutAccess->may('create', $id), 'work' => $this->lookoutAccess->may('take', $id),
        ];
        // The template's own parts get the same variables.
        $this->response->html($this->helper->layout->project('Lookout:page/' . $template, $page + ['page' => $page]));
    }

    /** A request that changes something: a POST with the session's own token. @return int the project */
    private function posted(): int
    {
        $project = (int) $this->getProject()['id'];
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkReusableCSRFParam();

        return $project;
    }

    /** Runs an action. Its refusal becomes the message, a missing right the usual error page. */
    private function attempt(Closure $do, string $done = ''): bool
    {
        try {
            $do();
        } catch (InvalidArgumentException $e) {
            $this->flash->failure($e->getMessage());

            return false;
        } catch (AccessDeniedException) {
            throw new AccessForbiddenException();
        }
        if ($done !== '') {
            $this->flash->success($done);
        }

        return true;
    }

    private function needs(string $action, int $project): void
    {
        $this->guard(fn () => $this->lookoutAccess->need($action, $project));
    }

    /** Runs it. A missing right is the usual error page, whatever else is wrong is the caller's to show. */
    private function guard(Closure $do): void
    {
        try {
            $do();
        } catch (AccessDeniedException) {
            throw new AccessForbiddenException();
        }
    }

    private function go(string $controller, string $action, int $project, array $params = []): void
    {
        $this->response->redirect($this->helper->url->to($controller, $action, ['plugin' => 'Lookout', 'project_id' => $project] + $params));
    }

    /** The monitor in the address, if it belongs to the project in the address. */
    private function theMonitor(int $project): array
    {
        $monitor = $this->lookoutMonitors->find($this->number('id'));
        if ($monitor === null || (int) $monitor['project_id'] !== $project) {
            throw new AccessForbiddenException();
        }

        return $monitor;
    }

    private function theIncident(int $project): array
    {
        $incident = $this->lookoutIncidents->find($this->number('id'));
        if ($incident === null || (int) $incident['project_id'] !== $project) {
            throw new AccessForbiddenException();
        }

        return $incident;
    }

    private function issueOf(int $project): array
    {
        $issue = $this->lookoutIssues->find($this->number('id'));
        if ($issue === null || (int) $issue['project_id'] !== $project) {
            throw new AccessForbiddenException();
        }

        return $issue;
    }

    /** The ids of a form, all of this project. @return list<int> */
    private function theIds(int $project): array
    {
        $sent = $this->sent('ids');
        $ids = array_values(array_unique(array_map(intval(...), array_filter(is_array($sent) ? $sent : [$sent], is_numeric(...)))));
        foreach (array_slice($ids, 0, 100) as $id) {
            if ((int) ($this->lookoutMonitors->find($id)['project_id'] ?? 0) !== $project) {
                throw new AccessForbiddenException();
            }
        }

        return $ids;
    }

    private function number(string $name): int
    {
        $value = $this->sent($name) ?? $this->request->getStringParam($name, '0');

        return is_string($value) && ctype_digit($value) && strlen($value) < 10 ? (int) $value : 0;
    }

    private function sent(string $name): mixed
    {
        return $this->request->getRawValue($name);
    }

    private function text(string $name): string
    {
        $value = $this->sent($name);

        return is_string($value) ? $value : '';
    }

    private function now(): int
    {
        return ($this->lookoutClock)();
    }
}
