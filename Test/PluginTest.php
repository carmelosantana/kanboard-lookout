<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Plugin\Lookout\Api\Procedures;
use Kanboard\Plugin\Lookout\Plugin;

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
        $this->assertSame(['dash', 'settings'], $kits('LookoutManageController', 'Lookout'));
        $this->assertSame(['settings'], $kits('LookoutAdminController', 'Lookout'));
        $this->assertSame([], $kits('BoardViewController', null));
    }
}
