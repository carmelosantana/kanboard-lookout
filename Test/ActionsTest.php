<?php

namespace Kanboard\Plugin\Lookout\Test;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lookout\Model\Access;

require_once __DIR__ . '/LookoutTestCase.php';

/** Who may do what, for people, for AI users, and for the application's own token. */
class ActionsTest extends LookoutTestCase
{
    private int $project;
    private int $id;
    private int $incident;
    /** @var array<string, int> */
    private array $users;
    private array $agents = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['lookoutAgents'] = $this->container->protect(fn (int $user): bool => in_array($user, $this->agents, true));
        $this->project = $this->project();
        $this->id = $this->site($this->project, 'https://shop.example/cart?key=SECRET-KEY | Shop');
        $this->net['shop.example'] = ['error' => 'status', 'status' => 502];
        $this->sweep();
        $this->incident = (int) $this->rows('incidents')[0]['id'];
        foreach (['viewer' => Role::PROJECT_VIEWER, 'member' => Role::PROJECT_MEMBER, 'manager' => Role::PROJECT_MANAGER] as $name => $role) {
            $this->users[$name] = $this->member($this->project, $this->login($name), $role);
        }
        $this->users['stranger'] = $this->login('stranger');
        $this->users['admin'] = $this->login('ada', Role::APP_ADMIN);
    }

    /** @return array<string, \Closure> every action, on a call that would work */
    private function calls(): array
    {
        $a = $this->container['lookoutActions'];

        return [
            'list' => fn () => $a->monitors($this->project),
            'get' => fn () => $a->monitor($this->id),
            'history' => fn () => $a->history($this->id, '24h'),
            'incidents' => fn () => $a->incidents($this->project),
            'incident' => fn () => $a->incident($this->incident),
            'changes' => fn () => $a->changes($this->project, 0),
            'note' => fn () => $a->note($this->incident, 'Looking'),
            'take' => fn () => $a->take($this->incident),
            'check' => fn () => $a->checkNow($this->id),
            'create' => fn () => $a->create($this->project, ['new.example']),
            'update' => fn () => $a->update([$this->id], ['name' => 'Store']),
            'maintenance' => fn () => $a->maintenance([$this->id], 30),
            'pause' => fn () => $a->pause([$this->id], true),
            'resume' => fn () => $a->pause([$this->id], false),
            'mute' => fn () => $a->mute([$this->id], 60),
            'remove' => fn () => $a->remove([$this->site($this->project, 's' . bin2hex(random_bytes(4)) . '.example')]),
        ];
    }

    /** @return list<string> the actions that were not denied */
    private function allowed(): array
    {
        $allowed = [];
        foreach ($this->calls() as $name => $call) {
            try {
                $call();
                $allowed[] = $name;
            } catch (InvalidArgumentException) { // allowed, but too soon after the last one
                $allowed[] = $name;
            } catch (AccessDeniedException) {
            }
        }

        return $allowed;
    }

    public function testEachRoleGetsWhatTheTableSays(): void
    {
        $read = ['list', 'get', 'history', 'incidents', 'incident', 'changes'];
        $work = [...$read, 'note', 'take', 'check'];
        $manage = [...$work, 'create', 'update', 'maintenance', 'pause', 'resume', 'mute', 'remove'];
        foreach (['viewer' => $read, 'member' => $work, 'manager' => $manage, 'admin' => $manage, 'stranger' => []] as $role => $expected) {
            $this->actAs($this->users[$role]);
            $this->assertSame($expected, $this->allowed(), $role);
        }
    }

    public function testAnAgentCanNeverQuietAnAlertAndPausesOnlyIfAllowed(): void
    {
        $this->agents = [$this->users['manager'], $this->users['admin']];
        foreach (['manager', 'admin'] as $role) {
            $this->actAs($this->users[$role]);
            $this->assertSame([], array_intersect(['pause', 'resume', 'mute', 'remove'], $this->allowed()), $role);
            $this->assertContains('maintenance', $this->allowed());
        }
        $a = $this->container['lookoutActions'];
        $this->assertDenied(fn () => $a->maintenance([$this->id], 61), 'an agent gets an hour at most');

        $this->container['configModel']->save(['lookout_agents_pause' => 1]);
        $this->container['memoryCache']->flush();
        $this->assertSame(['pause', 'resume', 'remove'], array_values(array_intersect(['pause', 'resume', 'mute', 'remove'], $this->allowed())));
    }

    public function testAnMcpCallIsAnAgentWhoeverSignedIn(): void
    {
        $this->actAs($this->users['manager']);
        $this->container['lookoutAccess']->via(Access::MCP);
        $this->assertNotContains('mute', $this->allowed());
        $this->assertNotContains('remove', $this->allowed());
    }

    public function testTheApplicationTokenGetsNothingEvenWithASession(): void
    {
        $this->actAs($this->users['admin']);
        $this->container['api'] = new Server('', ['PHP_AUTH_USER' => 'jsonrpc']);
        $this->assertSame([], $this->allowed());
    }

    public function testAProjectOrIdThatDoesNotExistIsDeniedEvenForAnAdministrator(): void
    {
        $this->actAs($this->users['admin']);
        $a = $this->container['lookoutActions'];
        foreach ([fn () => $a->monitors(999), fn () => $a->monitors('1 OR 1'), fn () => $a->create(999, ['a.example']), fn () => $a->monitor(999), fn () => $a->incident(-1), fn () => $a->changes(null, 0), fn () => $a->remove([$this->id, 999])] as $call) {
            $this->assertDenied($call);
        }
        $this->assertNotNull($this->container['lookoutMonitors']->find($this->id), 'one bad id in a list changes nothing');
    }

    public function testReadingWritesNothingAndAsksNobody(): void
    {
        $this->actAs($this->users['viewer']);
        $tables = ['monitors', 'checks', 'incidents', 'events', 'outbox'];
        $before = array_map($this->rows(...), $tables);
        $asked = count($this->asked);
        foreach (['list', 'get', 'history', 'incidents', 'incident', 'changes'] as $name) {
            $this->calls()[$name]();
        }
        $this->assertSame($before, array_map($this->rows(...), $tables));
        $this->assertCount($asked, $this->asked);
    }

    public function testNoReplyHoldsASecret(): void
    {
        $this->container['lookoutMonitors']->edit($this->monitor($this->id), ['headers' => ['X-Key' => 'vault://7/password']], 1);
        $this->container['lookoutSettings']->saveProject($this->project, ['hook' => 'vault://9/url']);
        $made = $this->container['lookoutMonitors']->addBeat($this->project, 'Backup', 3600, 600, $this->now);
        $this->actAs($this->users['admin']);
        $replies = '';
        foreach (['list', 'get', 'history', 'incidents', 'incident', 'changes', 'create', 'update'] as $name) {
            $replies .= json_encode($this->calls()[$name]());
        }
        foreach (['SECRET-KEY', 'vault:', 'X-Key', $made['token'], hash('sha256', $made['token'])] as $secret) {
            $this->assertStringNotContainsString($secret, $replies);
        }
        $this->assertStringContainsString('https:\/\/shop.example\/cart', $replies);
    }

    public function testCreateAnswersForEveryAddress(): void
    {
        $this->actAs($this->users['manager']);
        $reply = $this->container['lookoutActions']->create($this->project, ['new.example', 'new.example', 'http://10.0.0.1/', ' '], 300);

        $this->assertSame([null, 'watched', 'private', 'invalid'], array_map(static fn (array $r): ?string => $r['refused'] ?? null, $reply['results']));
        $this->assertSame(['not_checked', 60], [$reply['results'][0]['monitor']['status'], $reply['retry_after']]);
        $this->assertSame(300, $reply['results'][0]['monitor']['every']);
        $this->assertRefused(fn () => $this->container['lookoutActions']->create($this->project, array_fill(0, 21, 'a.example')));
        $this->assertRefused(fn () => $this->container['lookoutActions']->create($this->project, []));
        $this->assertRefused(fn () => $this->container['lookoutActions']->create($this->project, [['x']]));
    }

    public function testCheckNowIsLimitedPerMonitorAndPerPerson(): void
    {
        $this->actAs($this->users['member']);
        $a = $this->container['lookoutActions'];
        $this->now += 60;
        $this->assertSame('down', $a->checkNow($this->id)['status']);
        $this->assertRefused(fn () => $a->checkNow($this->id));

        for ($i = 0; $i < 9; ++$i) {
            $a->checkNow($this->site($this->project, "s$i.example", [], true));
        }
        $this->assertRefused(fn () => $a->checkNow($this->site($this->project, 'one-too-many.example', [], true)));
    }

    public function testFirstChecksAreClaimedOnceAndLimitedPerPerson(): void
    {
        $this->actAs($this->users['manager']);
        $a = $this->container['lookoutActions'];
        $this->container['lookoutSettings']->saveLimits(['per_project' => 100]);
        $this->container['memoryCache']->flush();
        $id = $this->site($this->project, 'slow.example', [], true);
        $this->net['slow.example'] = null; // still on its way
        $this->asked = [];
        $a->first([$id]);
        $a->first([$id]);
        $this->assertSame(['slow.example'], $this->asked);

        foreach (range(1, 45) as $i) {
            $ids[] = $this->site($this->project, "s$i.example", [], true);
        }
        foreach ($ids as $id) {
            $a->first([$id]);
        }
        $this->assertCount(40, $this->asked, 'the next run checks the rest');
        $a->remove(array_slice($ids, 0, 20));
        $a->first([$ids[44]]);
        $this->assertCount(40, $this->asked, 'removing them gives nothing back');
        $this->now += 61;
        $a->first([$ids[44]]);
        $this->assertCount(41, $this->asked);
    }

    public function testLookingUpNamesIsLimitedPerPerson(): void
    {
        $this->actAs($this->users['manager']);
        $a = $this->container['lookoutActions'];
        foreach (range(1, 30) as $i) {
            $a->create($this->project, ['http://10.0.0.1/']);
        }
        $this->assertRefused(fn () => $a->create($this->project, ['http://10.0.0.1/']));
        $this->now += 61;
        $a->create($this->project, ['http://10.0.0.1/']);
    }

    public function testANewProjectBringsNoNewLimits(): void
    {
        $person = $this->login('pat');
        $this->actAs($person);
        $a = $this->container['lookoutActions'];
        $this->container['lookoutPost'] = $this->container->protect(static fn (): bool => true);
        $done = ['asked' => 0, 'first' => 0, 'lookup' => 0, 'test' => 0];
        for ($round = 0; $round < 5; ++$round) {
            $project = $this->project("Own $round");
            $this->member($project, $person, Role::PROJECT_MANAGER);
            $this->container['lookoutSettings']->saveProject($project, ['hook' => 'vault://1/url', 'hook_by' => $person]);
            for ($i = 0; $i < 12; ++$i) {
                $id = $this->site($project, "s$i.example", [], true);
                $this->net["s$i.example"] = null;
                $before = count($this->asked);
                $a->first([$id]);
                $done['first'] += count($this->asked) - $before;
                foreach (['asked' => fn () => $a->checkNow($id), 'lookup' => fn () => $a->create($project, ['http://10.0.0.1/'])] as $kind => $try) {
                    try {
                        $try();
                        ++$done[$kind];
                    } catch (InvalidArgumentException) {
                    }
                }
            }
            for ($i = 0; $i < 4; ++$i) {
                $done['test'] += (int) ($this->container['lookoutAlerts']->test($project, 'hook', $person, $this->now) === null);
            }
            $this->container['projectModel']->remove($project);
        }
        $this->assertSame(['asked' => 10, 'first' => 40, 'lookup' => 30, 'test' => 10], $done);
    }

    public function testChangesAreReadWithACursor(): void
    {
        $this->actAs($this->users['member']);
        $a = $this->container['lookoutActions'];
        $first = $a->changes($this->project, 0);
        $this->assertSame(['added', 'failed', 'opened'], array_column($first['changes'], 'kind'));
        $this->assertSame(30, $first['retry_after'], 'an incident is open');
        $this->assertSame([], $a->changes($this->project, $first['cursor'])['changes']);

        $a->take($this->incident);
        $a->note($this->incident, "On it.\nBack soon.");
        $next = $a->changes($this->project, $first['cursor']);
        $this->assertSame(['taken', 'note'], array_column($next['changes'], 'kind'));
        $this->assertSame(['member', "On it.\nBack soon."], [$next['changes'][1]['by'], $next['changes'][1]['text']]);
    }

    public function testNotesAndMaintenanceHaveLimits(): void
    {
        $this->actAs($this->users['manager']);
        $a = $this->container['lookoutActions'];
        $this->assertRefused(fn () => $a->note($this->incident, " \n"));
        $this->assertRefused(fn () => $a->note($this->incident, str_repeat('é', 1001)));
        $a->note($this->incident, str_repeat('é', 1000));
        $this->assertRefused(fn () => $a->maintenance([$this->id], 1441));
        $this->assertRefused(fn () => $a->mute([$this->id], 1441));
        $this->assertRefused(fn () => $a->mute([$this->id], -5));

        $a->mute([$this->id], 240);
        $this->assertSame([$this->now + 14_400, $this->users['manager']], [(int) $this->monitor($this->id)['muted_until'], (int) $this->monitor($this->id)['muted_by']]);
        $a->mute([$this->id], 0);
        $this->assertNull($this->monitor($this->id)['muted_until']);
    }

    public function testPauseAndResumeStartAfresh(): void
    {
        $this->actAs($this->users['manager']);
        $a = $this->container['lookoutActions'];
        $id = $this->site($this->project, 'other.example');
        $this->container['lookoutMonitors']->update($this->monitor($id), ['state' => 'again']);
        $a->pause([$id], true);
        $this->assertSame('paused', $a->monitor($id)['status']);
        $this->now += 90_000;
        $a->pause([$id], false);
        $this->assertSame(['up', $this->now], [$this->monitor($id)['state'], (int) $this->monitor($id)['next_at']]);
        $this->assertSame('unchecked', \Kanboard\Plugin\Lookout\Model\Monitors::status($this->monitor($id), $this->now), 'yesterday\'s answer is not today\'s');
    }

    public function testStoppedWritesLeaveReadingAlone(): void
    {
        $this->container['lookoutSettings']->stop('writes', true, $this->now);
        $this->actAs($this->users['admin']);
        $this->assertContains('mute', $this->allowed(), 'the page still works');

        $this->container['lookoutAccess']->via(Access::API);
        $this->assertSame(['list', 'get', 'history', 'incidents', 'incident', 'changes'], $this->allowed());
    }

    private function assertDenied(\Closure $call, string $why = ''): void
    {
        try {
            $call();
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Not denied. ' . $why);
    }

    private function assertRefused(\Closure $call): void
    {
        try {
            $call();
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());

            return;
        }
        $this->fail('Not refused.');
    }
}
