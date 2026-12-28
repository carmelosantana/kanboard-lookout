<?php

namespace Kanboard\Plugin\Lookout\Model;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/** Who may do what. Every page, procedure and tool asks here, so there is one table to read and to test. */
final class Access extends Base
{
    public const PAGE = 'page';
    public const API = 'api';
    public const MCP = 'mcp';

    /** An agent's maintenance window ends within the hour. */
    public const AGENT_HOLD = 60;

    /** action => the controller whose access map entry decides it, and what an agent gets: yes, asked, public or never */
    private const RULES = [
        'read' => ['LookoutController', 'yes'],
        'take' => ['LookoutWorkController', 'yes'],
        'note' => ['LookoutWorkController', 'yes'],
        'check' => ['LookoutWorkController', 'yes'],
        'create' => ['LookoutManageController', 'yes'],
        'update' => ['LookoutManageController', 'yes'],
        'maintenance' => ['LookoutManageController', 'yes'],
        'pause' => ['LookoutManageController', 'asked'],
        'remove' => ['LookoutManageController', 'asked'],
        'draft' => ['LookoutIssueController', 'yes'], // nobody outside sees it yet
        'show' => ['LookoutIssueController', 'public'],
        'board' => ['LookoutIssueController', 'yes'],
        'mute' => ['LookoutManageController', 'never'],
        'request' => ['LookoutManageController', 'never'], // headers and how the page is asked for
        'alerts' => ['LookoutManageController', 'never'],
        'token' => ['LookoutManageController', 'never'],
    ];

    private string $via = self::PAGE;

    /** Says where the calls come from, for the rest of this request. */
    public function via(string $via): void
    {
        $this->via = $via;
    }

    public function isPage(): bool
    {
        return $this->via === self::PAGE;
    }

    public function isMcp(): bool
    {
        // Core's own tools for tasks come through McpServer's page and tell nobody.
        return $this->via === self::MCP || strcasecmp((string) $this->router->getPlugin(), 'McpServer') === 0;
    }

    /** The application token has no user, whatever session is around. */
    public function userId(): int
    {
        return isset($this->container['api']) && $this->api->getUsername() === 'jsonrpc' ? 0 : (int) $this->userSession->getId();
    }

    public function isAgent(): bool
    {
        return $this->isMcp() || ($this->lookoutAgents)($this->userId());
    }

    public function may(string $action, mixed $projectId): bool
    {
        [$controller, $agent] = self::RULES[$action];
        $id = $this->positive($projectId);

        // Core lets administrators into projects that do not exist, so that comes first.
        return $id !== 0 && $this->userId() !== 0 && $this->projectModel->exists($id)
            && ($action === 'read' || $this->isPage() || $this->lookoutSettings->stoppedAt('writes') === 0)
            && $this->projectPermissionModel->isUserAllowed($id, $this->userId())
            && $this->helper->user->hasProjectAccess($controller, 'index', $id)
            && ($agent === 'yes' || !$this->isAgent() || ($agent === 'asked' && $this->lookoutSettings->agentsMayPause()) || ($agent === 'public' && $this->agentsMayPublish()));
    }

    /** One switch for all public pages, in Porch's settings. While Porch is away nobody can ask it, and what is shown now is on the page when it comes back. */
    private function agentsMayPublish(): bool
    {
        return isset($this->container['porchSettings']) && $this->container['porchSettings']->agents() === 'all';
    }

    /** @return int the project's id */
    public function need(string $action, mixed $projectId): int
    {
        if (!$this->may($action, $projectId)) {
            throw new AccessDeniedException();
        }

        return $this->positive($projectId);
    }

    public function monitor(string $action, mixed $id): array
    {
        $id = $this->positive($id);
        $monitor = $id === 0 ? null : $this->lookoutMonitors->find($id);
        $this->need($action, $monitor['project_id'] ?? 0);

        return $monitor;
    }

    public function incident(string $action, mixed $id): array
    {
        $id = $this->positive($id);
        $incident = $id === 0 ? null : $this->lookoutIncidents->find($id);
        $this->need($action, $incident['project_id'] ?? 0);

        return $incident;
    }

    /**
     * Changing what visitors already see is showing something: an issue on the page or taken off it, planned work that sets
     * maintenance, and whatever a visitor's report hangs on, because its sender sees how it goes. For a change, call it
     * inside a turn, so that nobody shows the issue between this look and the change.
     */
    public function issue(string $action, mixed $id): array
    {
        $id = $this->positive($id);
        $issue = $id === 0 ? null : $this->lookoutIssues->find($id);
        $public = $action === 'draft' && $issue !== null && ((int) $issue['shown'] !== 0 || (int) $issue['holds'] === 1 || $this->lookoutReports->count($id) > 0);
        $this->need($public ? 'show' : $action, $issue['project_id'] ?? 0);

        return $issue;
    }

    /** A page of ours. Changing one that is published is showing something. */
    public function page(string $action, mixed $id): array
    {
        $id = $this->positive($id);
        $page = $id === 0 ? null : $this->lookoutShown->find($id);
        $this->need($action === 'draft' && ($page['published_at'] ?? null) !== null ? 'show' : $action, $page['project_id'] ?? 0);

        return $page;
    }

    public function report(string $action, mixed $id): array
    {
        $id = $this->positive($id);
        $report = $id === 0 ? null : $this->lookoutReports->find($id);
        $this->need($action, $report['project_id'] ?? 0);

        return $report;
    }

    private function positive(mixed $id): int
    {
        if (is_string($id) && ctype_digit($id)) {
            $id = filter_var(ltrim($id, '0'), FILTER_VALIDATE_INT);
        }

        return is_int($id) && $id > 0 && $id <= 2147483647 ? $id : 0; // Postgres keys are 32-bit
    }
}
