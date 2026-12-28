<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Core\Http\Router;
use Kanboard\Plugin\Lookout\Api\Procedures;
use Kanboard\Plugin\Lookout\Plugin;
use Symfony\Contracts\EventDispatcher\Event;

final class PluginTest extends LookoutTestCase
{
    public function testTheVersionAndNameAreTheSameEverywhere(): void
    {
        $plugin = new Plugin($this->container);
        $file = json_decode((string) file_get_contents(__DIR__ . '/../plugin.json'), true, 8, JSON_THROW_ON_ERROR);

        $this->assertSame([$file['name'], $file['version'], $file['author'], $file['homepage'], $file['kanboard_version'], $file['description']], [
            $plugin->getPluginName(), $plugin->getPluginVersion(), $plugin->getPluginAuthor(), $plugin->getPluginHomepage(), $plugin->getCompatibleVersion(), html_entity_decode($plugin->getPluginDescription(), ENT_QUOTES),
        ]);
        $this->assertStringContainsString('## ' . $file['version'], (string) file_get_contents(__DIR__ . '/../CHANGELOG.md'));
    }

    public function testTheReadmeNamesEveryProcedureAndAction(): void
    {
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        foreach (array_keys((new Procedures($this->container))->all()) as $name) {
            $this->assertStringContainsString("`$name`", $readme);
        }
        foreach (json_decode((string) file_get_contents(__DIR__ . '/../mcp-tools.json'), true)['tools'] as $tool) {
            foreach ([$tool['name'], ...array_column($tool['actions'], 'name')] as $name) {
                $this->assertStringContainsString("`$name`", $readme);
            }
        }
    }

    public function testHarborsKitsAreAskedForOnlyOnThesePages(): void
    {
        $kits = $this->container['hook']->getListeners('kit:modules')[0];

        $this->assertSame(['dash'], $kits('LookoutController', 'Lookout'));
        foreach (['LookoutManageController', 'LookoutPageController', 'LookoutIssueController'] as $controller) {
            $this->assertSame(['dash', 'settings'], $kits($controller, 'Lookout'), $controller);
        }
        $this->assertSame(['settings'], $kits('LookoutAdminController', 'Lookout'));
        $this->assertSame([], $kits('BoardViewController', null));
    }

    /** Plugins load in directory order, so without this the kit's stylesheet could land after ours and undo it. */
    public function testOurStylesheetComesAfterHarborsKit(): void
    {
        $router = $this->createMock(Router::class);
        $router->method('getPlugin')->willReturn('Lookout');
        $this->container['router'] = $router;
        $this->container['dispatcher']->addListener('app.bootstrap', fn () => $this->container['hook']->on('template:layout:css', ['template' => 'kit-dash.css']));
        $this->container['dispatcher']->dispatch(new Event(), 'app.bootstrap');
        $styles = array_column($this->container['hook']->getListeners('template:layout:css'), 'template');
        $this->assertSame('plugins/Lookout/Assets/css/lookout.css', end($styles));
    }
}
