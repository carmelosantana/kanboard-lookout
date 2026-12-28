<?php

namespace Kanboard\Plugin\Lookout;

use Closure;
use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Event\GenericEvent;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\Agents\Model\AgentTable;
use Kanboard\Plugin\Lookout\Api\Procedures;
use Kanboard\Plugin\Lookout\Api\Tools;
use Kanboard\Plugin\Lookout\Engine\Sweep;
use Kanboard\Plugin\Lookout\Helper\LookoutHelper;
use Kanboard\Plugin\Lookout\Model\PublicView;
use Kanboard\Plugin\Lookout\Model\Shown;
use Kanboard\Plugin\Lookout\Net\AddressGuard;
use Kanboard\Plugin\Lookout\Net\Intake;
use Kanboard\Plugin\Lookout\Net\Outside;
use Kanboard\Plugin\Lookout\Net\PublicPage;
use Kanboard\Plugin\Lookout\Net\Resolver;
use Kanboard\Plugin\Vault\Model\SwitchedSessionGuard;
use Pimple\Container;

class Plugin extends Base
{
    public function initialize(): void
    {
        foreach (['Settings', 'Events', 'Monitors', 'Incidents', 'Beats', 'Alerts', 'History', 'Words', 'Access', 'Secrets', 'Turns', 'Actions', 'Sites', 'Overview', 'Issues', 'Lane', 'IssueActions', 'Shown', 'Reports', 'PageActions'] as $name) {
            $class = __NAMESPACE__ . '\\Model\\' . $name;
            $this->container['lookout' . $name] = static fn (Container $c): object => new $class($c);
        }
        $this->container['lookoutSweep'] = static fn (Container $c): Sweep => new Sweep($c);
        $this->container['lookoutGuard'] = static fn (Container $c): AddressGuard => new AddressGuard(
            $c['lookoutSettings']->ranges(), $c['lookoutResolver']->of(...), [...AddressGuard::ownAddresses(), ...$c['lookoutSettings']->ownAddresses()]
        );

        $this->container['lookoutPublic'] = static fn (Container $c): PublicView => new PublicView($c);
        $this->container['lookoutIntake'] = static fn (Container $c): Intake => new Intake($c);

        // Everything that reaches outside this process, so a test can stand in for it.
        $this->container['lookoutOutside'] = static fn (Container $c): Outside => new Outside($c);
        $this->container['lookoutResolver'] = static fn (): Resolver => new Resolver();
        // Whether Vault lets this person open this entry. While an administrator acts as someone else, Vault says no.
        $this->container['lookoutVault'] = static fn (Container $c): Closure => static fn (int $user, int $entry): bool =>
            isset($c['vaultStore']) && !(new SwitchedSessionGuard($c))->isSwitched() && $c['vaultStore']->permission($user, 'entry', $entry) !== null;
        $this->container['lookoutClock'] = static fn (): Closure => time(...);
        $this->container['lookoutAgents'] = static fn (Container $c): Closure => static fn (int $user): bool =>
            isset($c['pluginLoader'], $c['pluginLoader']->getPlugins()['Agents']) && (new AgentTable($c))->isAgent($user);
        $this->container['lookoutSleep'] = static fn (): Closure => sleep(...);
        foreach (['Ask' => 'ask', 'Post' => 'post', 'Mail' => 'mail'] as $name => $method) {
            $this->container['lookout' . $name] = static fn (Container $c): Closure => $c['lookoutOutside']->$method(...);
        }

        if (isset($this->container['api'])) {
            (new Procedures($this->container))->register($this->api->getProcedureHandler());
        }

        $this->projectAccessMap->add('LookoutController', '*', Role::PROJECT_VIEWER);
        $this->projectAccessMap->add('LookoutWorkController', '*', Role::PROJECT_MEMBER);
        $this->projectAccessMap->add('LookoutManageController', '*', Role::PROJECT_MANAGER);
        $this->projectAccessMap->add('LookoutIssueController', '*', Role::PROJECT_MANAGER);
        $this->projectAccessMap->add('LookoutPageController', '*', Role::PROJECT_MANAGER);
        $this->applicationAccessMap->add('LookoutAdminController', '*', Role::APP_ADMIN);
        $this->applicationAccessMap->add('LookoutBeatController', 'beat', Role::APP_PUBLIC);

        $this->helper->register('lookout', LookoutHelper::class);
        $this->template->hook->attach('template:project:dropdown', 'Lookout:partial/dropdown');
        $this->template->hook->attach('template:config:sidebar', 'Lookout:admin/sidebar');
        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array => match (true) {
            $plugin !== 'Lookout' => [],
            $controller === 'LookoutAdminController' => ['settings'],
            in_array($controller, ['LookoutManageController', 'LookoutIssueController', 'LookoutPageController'], true) => ['dash', 'settings'],
            default => ['dash'],
        });

        $this->hook->on('foreman:jobs', fn (): array => [[
            'id' => 'lookout.check',
            'plugin' => 'Lookout',
            'title' => t('Check sites and jobs, and send alerts'),
            'interval' => 60,
            'budget' => 10,
            'run' => fn (int $deadline, string $trigger): array => $this->container['lookoutSweep']->run($deadline, $trigger),
        ]]);

        // Porch shows it to visitors. Without Porch nobody asks.
        $this->hook->on('porch:kinds', fn (): array => [[
            'kind' => Shown::KIND,
            'plugin' => 'Lookout',
            'title' => t('Uptime page'),
            'about' => t('Shows visitors whether your sites work, what is being done about it and what is planned.'),
            'answer' => fn (array $page, array $request): ?array => (new PublicPage($this->container))->answer($page, $request),
            'query' => ['/report' => ['about']],
            'ready' => fn (array $page): ?string => $this->container['lookoutShown']->refusal($page),
            'setup' => fn (array $page): string => $this->helper->url->to('LookoutPageController', 'page', ['plugin' => 'Lookout', 'project_id' => $page['project_id'], 'id' => $page['id']]),
            'changed' => fn (array $page, string $what) => $this->container['lookoutShown']->changed($page, $what),
        ]]);

        $this->dispatcher->addListener(TaskModel::EVENT_MOVE_COLUMN, function (GenericEvent $event): void {
            $this->container['lookoutIssues']->moved((int) $event['task_id'], (int) ($event['task']['column_id'] ?? 0), ($this->container['lookoutClock'])());
        });

        $this->dispatcher->addListener(TaskModel::EVENT_MOVE_PROJECT, function (GenericEvent $event): void {
            $this->container['lookoutLane']->left((int) $event['task_id']);
        });

        // After Harbor's own listener (0), so its kit's stylesheet comes first whatever order the plugins load in.
        $this->dispatcher->addListener('app.bootstrap', $this->loadAssets(...), -10);
    }

    private function loadAssets(): void
    {
        if (strcasecmp((string) $this->router->getPlugin(), 'Lookout') === 0) {
            $this->hook->on('template:layout:css', ['template' => 'plugins/Lookout/Assets/css/lookout.css']);
            $this->hook->on('template:layout:js', ['template' => 'plugins/Lookout/Assets/js/lookout.js']);
        }
    }

    /** Local handlers named by mcp-tools.json. */
    public function getMcpHandlers(): array
    {
        return (new Tools($this->container))->handlers();
    }

    /** A tool that would only be refused is not offered. */
    public function isMcpToolEnabled(string $tool): bool
    {
        return in_array($tool, ['lookout_read', 'lookout_issue_read'], true) || ($this->lookoutSettings->stoppedAt('writes') === 0
            && (!in_array($tool, ['lookout_pause', 'lookout_removal'], true) || $this->lookoutSettings->agentsMayPause()));
    }

    public function getPluginName(): string
    {
        return 'Lookout';
    }

    public function getPluginDescription(): string
    {
        return t('Watches your sites and jobs from your own Kanboard, and tells the project when one goes down.');
    }

    public function getPluginAuthor(): string
    {
        return 'Carmelo Santana';
    }

    public function getPluginVersion(): string
    {
        return '1.1.0';
    }

    public function getPluginHomepage(): string
    {
        return 'https://github.com/carmelosantana/kanboard-lookout';
    }

    public function getCompatibleVersion(): string
    {
        return '>=1.2.47';
    }
}
