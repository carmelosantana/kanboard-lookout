<?php

namespace Kanboard\Plugin\Lookout\Test;

use KanboardTests\units\Base;

use function Kanboard\Plugin\Lookout\Schema\version_1;
use function Kanboard\Plugin\Lookout\Schema\version_2;

require_once 'tests/units/Base.php';

class SchemaTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Schema/' . ucfirst(DB_DRIVER) . '.php';
        version_1($this->container['db']->getConnection());
        version_2($this->container['db']->getConnection());
    }

    public function testRunsTwiceWithoutHarm(): void
    {
        version_1($this->container['db']->getConnection());
        version_2($this->container['db']->getConnection());

        $this->assertSame([0, 0], [$this->container['db']->table('lookout_monitors')->count(), $this->container['db']->table('lookout_issues')->count()]);
    }

    public function testRemovingAProjectOrAMonitorTakesItsRowsAlong(): void
    {
        $db = $this->container['db'];
        $project = $this->container['projectModel']->create(['name' => 'Harvest']);
        $id = $this->monitor($project);
        $db->table('lookout_checks')->insert(['monitor_id' => $id, 'at' => 1, 'ok' => 1]);
        $db->table('lookout_hours')->insert(['monitor_id' => $id, 'hour' => 1]);
        $db->table('lookout_incidents')->insert(['project_id' => $project, 'monitor_id' => $id, 'started_at' => 1, 'confirmed_at' => 2]);
        $db->table('lookout_events')->insert(['project_id' => $project, 'monitor_id' => $id, 'at' => 1, 'kind' => 'added', 'body' => '']);

        $db->table('lookout_monitors')->eq('id', $id)->remove();
        $this->assertSame([0, 0, 0], array_map(fn (string $t): int => $db->table($t)->count(), ['lookout_checks', 'lookout_hours', 'lookout_incidents']));
        $this->assertSame(1, $db->table('lookout_events')->count(), 'the record that it was removed stays');

        $this->monitor($project);
        $this->container['projectModel']->remove($project);
        $this->assertSame([0, 0], array_map(fn (string $t): int => $db->table($t)->count(), ['lookout_monitors', 'lookout_events']));
    }

    public function testAnIssueGoesWithItsProjectAndStaysWithoutItsMonitor(): void
    {
        $db = $this->container['db'];
        $project = $this->container['projectModel']->create(['name' => 'Harvest']);
        $id = $this->monitor($project);
        $db->table('lookout_issues')->insert(['project_id' => $project, 'public_key' => 'abcd2345', 'kind' => 'outage', 'stage' => 'looking', 'started_at' => 1, 'created_at' => 1]);
        $issue = (int) $db->getLastId();
        $db->table('lookout_issue_monitors')->insert(['issue_id' => $issue, 'monitor_id' => $id]);
        $db->table('lookout_updates')->insert(['issue_id' => $issue, 'at' => 1, 'stage' => 'looking', 'body' => 'x']);
        $db->table('lookout_shown')->insert(['page_id' => 5, 'monitor_id' => $id, 'public_key' => 'shop2345', 'name' => 'Shop']);

        $db->table('lookout_monitors')->eq('id', $id)->remove();
        $this->assertSame([0, 0, 1, 1], array_map(fn (string $t): int => $db->table($t)->count(), ['lookout_shown', 'lookout_issue_monitors', 'lookout_issues', 'lookout_updates']));

        $this->container['projectModel']->remove($project);
        $this->assertSame([0, 0], array_map(fn (string $t): int => $db->table($t)->count(), ['lookout_issues', 'lookout_updates']));
    }

    private function monitor(int $project): int
    {
        $db = $this->container['db'];
        $this->assertTrue($db->table('lookout_monitors')->insert([
            'project_id' => $project, 'kind' => 'web', 'name' => 'Shop', 'url' => 'https://shop.example/', 'host' => 'shop.example', 'options' => '{}',
            'every_s' => 60, 'source' => 'hand', 'created_at' => 1, 'state' => 'new', 'state_since' => 1, 'next_at' => 1,
        ]));

        return (int) $db->getLastId();
    }
}
