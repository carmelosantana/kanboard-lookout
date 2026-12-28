<?php

namespace Kanboard\Plugin\Lookout\Test;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lookout\Api\Procedures;
use Kanboard\Plugin\Lookout\Plugin;

require_once __DIR__ . '/LookoutTestCase.php';
require_once __DIR__ . '/PorchStub.php';

/** The two ways in from outside. What each action allows is in ActionsTest. */
class ApiTest extends LookoutTestCase
{
    private int $project;
    private int $id;

    protected function initializePlugin(): void
    {
        $this->container['api'] = new Server('', []);
        parent::initializePlugin();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = $this->project();
        $this->id = $this->site($this->project, 'shop.example');
        $this->member($this->project, $this->login('mia'), Role::PROJECT_MANAGER);
    }

    private function call(string $procedure, array $params): mixed
    {
        return $this->container['api']->getProcedureHandler()->executeProcedure($procedure, $params);
    }

    public function testAPersonCanManageAndMuteThroughTheApi(): void
    {
        $this->assertSame(['shop.example'], array_column($this->call('getLookoutMonitors', ['project_id' => $this->project])['monitors'], 'name'));
        $this->assertSame('Shop', $this->call('updateLookoutMonitors', ['monitor_ids' => [$this->id], 'name' => 'Shop'])['monitors'][0]['name']);
        $this->assertNotNull($this->call('muteLookoutMonitors', ['monitor_ids' => [$this->id], 'minutes' => 60])['monitors'][0]['muted_until']);
        $new = $this->call('createLookoutMonitors', ['project_id' => $this->project, 'addresses' => ['new.example']])['results'][0]['monitor']['id'];
        $this->assertSame('up', $this->call('getLookoutMonitor', ['monitor_id' => $new])['status'], 'checked before the call after it');
        $this->assertSame([$this->id], $this->call('removeLookoutMonitors', ['monitor_ids' => [$this->id]])['removed']);
    }

    public function testTheApplicationTokenIsRefusedByEveryProcedure(): void
    {
        $this->container['api'] = new Server('', ['PHP_AUTH_USER' => 'jsonrpc']);
        $arguments = ['project_id' => $this->project, 'monitor_id' => $this->id, 'monitor_ids' => [$this->id], 'incident_id' => 1, 'addresses' => ['a.example'], 'name' => 'x', 'minutes' => 5, 'text' => 'x', 'issue_id' => 1, 'title' => 'x', 'update_id' => 1, 'lane' => true, 'page_id' => 1, 'report_id' => 1, 'reports' => true];
        $procedures = (new Procedures($this->container))->all();
        $this->assertCount(34, $procedures);
        foreach ($procedures as $name => $procedure) {
            $wanted = array_map(static fn (\ReflectionParameter $p): mixed => $arguments[$p->getName()] ?? $p->getDefaultValue(), (new \ReflectionFunction($procedure))->getParameters());
            try {
                $procedure(...$wanted);
                $this->fail($name . ' answered the application token.');
            } catch (AccessDeniedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRequestOptionsStayInThePage(): void
    {
        $this->container['lookoutAccess']->via('api');
        $this->expectException(InvalidArgumentException::class);
        $this->container['lookoutActions']->update([$this->id], ['headers' => ['X-Key' => 'vault://7/password']]);
    }

    public function testMcpAddsAndLetsTheReplyGoFirst(): void
    {
        $queue = [];
        $this->container['mcpServerAfterResponse'] = $this->container->protect(static function (\Closure $work) use (&$queue): void {
            $queue[] = $work;
        });
        $tools = (new Plugin($this->container))->getMcpHandlers();
        $reply = $tools['createMonitors'](['project_id' => $this->project, 'addresses' => ['new.example']]);
        $id = $reply['results'][0]['monitor']['id'];
        $this->assertSame(['not_checked', []], [$reply['results'][0]['monitor']['status'], $this->asked]);

        $queue[0]();
        $this->assertSame('up', $tools['getMonitor'](['monitor_id' => $id])['status']);
    }

    public function testToolsAnAgentCantUseAreNotOffered(): void
    {
        $plugin = new Plugin($this->container);
        $offered = fn (): array => array_values(array_filter(['lookout_read', 'lookout_monitors', 'lookout_incidents', 'lookout_pause', 'lookout_removal'], $plugin->isMcpToolEnabled(...)));
        $this->assertSame(['lookout_read', 'lookout_monitors', 'lookout_incidents'], $offered());

        $this->container['configModel']->save(['lookout_agents_pause' => 1]);
        $this->container['memoryCache']->flush();
        $this->assertCount(5, $offered());

        $this->container['lookoutSettings']->stop('writes', true, $this->now);
        $this->assertSame(['lookout_read'], $offered());
        $this->assertTrue($plugin->isMcpToolEnabled('lookout_issue_read'));
        $this->assertFalse($plugin->isMcpToolEnabled('lookout_issues'));
    }

    public function testIssuesWorkTheSameThroughTheApiAndMcp(): void
    {
        $this->container['porchSettings'] = new PorchStub(); // it says whether agents may publish
        $made = $this->call('createLookoutIssue', ['project_id' => $this->project, 'kind' => 'outage', 'title' => 'Emails arrive late', 'text' => 'We are looking.', 'next_minutes' => 30, 'show' => true]);
        $this->assertSame([true, 'We are looking.'], [$made['shown'], $made['updates'][0]['text']]);
        $this->call('addLookoutIssueNote', ['issue_id' => $made['id'], 'text' => 'The queue is full.']);
        $this->call('updateLookoutBoard', ['project_id' => $this->project, 'stages' => [(string) $this->call('getLookoutBoard', ['project_id' => $this->project])['columns'][0]['column_id'] => 'fixing']]);

        $tools = (new Plugin($this->container))->getMcpHandlers();
        $issue = $tools['getIssue'](['issue_id' => $made['id']]);
        $this->assertSame(['The queue is full.', 'fixing'], [$issue['notes'][0]['text'], $tools['getBoard'](['project_id' => $this->project])['columns'][0]['stage']]);
        $second = $tools['getBoard'](['project_id' => $this->project])['columns'][1]['column_id'];
        $this->assertSame(['fixing', 'watching'], array_slice(array_column($tools['setColumn'](['project_id' => $this->project, 'column_id' => $second, 'card_stage' => 'watching'])['columns'], 'stage'), 0, 2));
        $this->assertSame(['fixing', null], array_slice(array_column($tools['setColumn'](['project_id' => $this->project, 'column_id' => $second, 'card_stage' => 'nothing'])['columns'], 'stage'), 0, 2));
        $this->assertFalse($tools['setLane'](['project_id' => $this->project, 'lane' => false])['lane']);
        $draft = $tools['draftIssue'](['project_id' => $this->project, 'kind' => 'planned', 'title' => 'Moving', 'starts_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now + 3600), 'ends_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now + 7200)]);
        $this->assertSame([false, 'announced'], [$draft['shown'], $draft['stage']]);
        $this->assertSame('over', $tools['writeUpdate'](['issue_id' => $made['id'], 'text' => 'Fixed.', 'stage' => 'over'])['stage']);
        $this->assertSame([$draft['id'], $made['id']], array_column($tools['listIssues'](['project_id' => $this->project])['issues'], 'id'));
        $this->assertSame(['removed' => $made['id']], $this->call('removeLookoutIssue', ['issue_id' => $made['id']]));
    }
}
