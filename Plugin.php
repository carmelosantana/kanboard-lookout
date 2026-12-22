<?php

namespace Kanboard\Plugin\Lookout;

use Closure;
use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Lookout\Engine\Sweep;
use Kanboard\Plugin\Lookout\Net\AddressGuard;
use Kanboard\Plugin\Lookout\Net\Outside;
use Pimple\Container;

class Plugin extends Base
{
    public function initialize(): void
    {
        foreach (['Settings', 'Events', 'Monitors', 'Incidents', 'Beats', 'Alerts', 'History', 'Words'] as $name) {
            $class = __NAMESPACE__ . '\\Model\\' . $name;
            $this->container['lookout' . $name] = static fn (Container $c): object => new $class($c);
        }
        $this->container['lookoutSweep'] = static fn (Container $c): Sweep => new Sweep($c);
        $this->container['lookoutGuard'] = static fn (Container $c): AddressGuard => new AddressGuard($c['lookoutSettings']->ranges());

        // Everything that reaches outside this process, so a test can stand in for it.
        $this->container['lookoutOutside'] = static fn (Container $c): Outside => new Outside($c);
        $this->container['lookoutClock'] = static fn (): Closure => time(...);
        $this->container['lookoutSleep'] = static fn (): Closure => sleep(...);
        foreach (['Ask' => 'ask', 'Post' => 'post', 'Mail' => 'mail'] as $name => $method) {
            $this->container['lookout' . $name] = static fn (Container $c): Closure => $c['lookoutOutside']->$method(...);
        }

        $this->hook->on('foreman:jobs', fn (): array => [[
            'id' => 'lookout.check',
            'plugin' => 'Lookout',
            'title' => t('Check sites and jobs, and send alerts'),
            'interval' => 60,
            'budget' => 10,
            'run' => fn (int $deadline, string $trigger): array => $this->container['lookoutSweep']->run($deadline, $trigger),
        ]]);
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
        return '1.0.0';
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
