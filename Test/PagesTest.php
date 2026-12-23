<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lookout\Controller\LookoutManageController;
use Kanboard\Plugin\Lookout\Controller\LookoutWorkController;
use ReflectionClass;

final class PagesTest extends PagesTestCase
{
    /** Pages of the two controllers that change things, which only show something. */
    private const SHOWN = ['confirm', 'job', 'alerts', 'export'];

    public function testAnEmptyProjectStartsWithTheAddressField(): void
    {
        $html = $this->get('LookoutController', 'overview');

        $this->assertStringContainsString('Add your first site.', $html);
        $this->assertMatchesRegularExpression('/<textarea name="addresses"[^>]* autofocus>/', $html);
        $this->assertMatchesRegularExpression('/id="lk-card" hidden/', $html);
    }

    public function testTheOverviewPutsWhatIsDownFirst(): void
    {
        $this->site($this->project, 'blog.example');
        $down = $this->site($this->project, 'shop.example');
        $this->net['shop.example'] = ['error' => 'status', 'status' => 502];
        $this->sweep();
        $this->sweep();

        $html = $this->get('LookoutController', 'overview');

        $this->assertLessThan(strpos($html, 'blog.example'), strpos($html, '<b>shop.example</b>'));
        $this->assertStringContainsString('shop.example has been <em class="bad">down for', $html);
        $this->assertStringContainsString('It answered 502.', $html);
        $this->assertStringContainsString('I&#039;m on it', $html);
        $trouble = $this->get('LookoutController', 'overview', ['only' => 'trouble']);
        $this->assertStringContainsString("id=$down", $trouble);
        $this->assertStringNotContainsString('<b>blog.example</b>', $trouble);
        $this->assertStringNotContainsString('<b>shop.example</b>', $this->get('LookoutController', 'overview', ['q' => 'BLOG']));

        $live = json_decode($this->get('LookoutController', 'live', ['q' => 'blog'], true), true);
        $this->assertStringContainsString('down for', $live['say']);
        $this->assertStringNotContainsString('<b>shop.example</b>', $live['roster']);
        $this->assertStringContainsString('Last run', $live['origin']);
    }

    /** A viewer reads. Nothing on the page offers what would be refused. */
    public function testAViewerSeesNoButtonsThatChangeSomething(): void
    {
        $id = $this->site($this->project, 'shop.example');
        $this->net['shop.example'] = ['error' => 'timeout', 'status' => null];
        $this->sweep();
        $this->sweep();
        $incident = $this->rows('incidents')[0]['id'];
        $this->member($this->project, $this->login('vera'), Role::PROJECT_VIEWER);

        foreach ([['overview', []], ['monitor', ['id' => (string) $id]], ['incident', ['id' => $incident]], ['incidents', []]] as [$action, $query]) {
            $html = $this->get('LookoutController', $action, $query);
            $this->assertStringContainsString('shop.example', $html, $action);
            $this->assertStringNotContainsString('method="post"', $html, $action);
            $this->assertStringNotContainsString('LookoutManageController', $html, $action);
        }
    }

    /** Names, addresses and notes come from people, and one of them may mean harm. */
    public function testHostileTextIsShownAndNeverRun(): void
    {
        $bad = '<img src=x onerror=alert(1)>"\'';
        $id = $this->site($this->project, 'shop.example', ['name' => $bad]);
        $beat = $this->container['lookoutMonitors']->addBeat($this->project, $bad, 86400, 600, $this->now)['id'];
        $this->container['lookoutMonitors']->edit($this->monitor($id), ['text' => $bad]);
        $this->net['shop.example'] = ['error' => 'text'];
        $this->sweep();
        $this->sweep();
        $incident = $this->rows('incidents')[0]['id'];
        $this->container['lookoutActions']->note($incident, $bad);
        $this->container['userModel']->update(['id' => $this->container['userSession']->getId(), 'name' => $bad]);
        $this->container['lookoutActions']->take($incident);

        foreach ([
            ['LookoutController', 'overview', []], ['LookoutController', 'overview', ['select' => '1', 'q' => $bad]], ['LookoutController', 'monitor', ['id' => (string) $id]],
            ['LookoutController', 'monitor', ['id' => (string) $id, 'settings' => '1']], ['LookoutController', 'monitor', ['id' => (string) $beat]], ['LookoutController', 'incidents', []],
            ['LookoutController', 'incident', ['id' => $incident]], ['LookoutManageController', 'alerts', []], ['LookoutManageController', 'confirm', ['id' => (string) $id]],
        ] as [$controller, $action, $query]) {
            $html = $this->get($controller, $action, $query);
            $this->assertStringContainsString('&lt;img src=x', $html, $action);
            $this->assertStringNotContainsString('<img src=x', $html, $action);
            $this->assertStringNotContainsString('&amp;lt;', $html, $action);
            $this->assertStringNotContainsString('&amp;#039;', $html, $action);
        }
    }

    public function testEveryChangeNeedsAPostWithTheSessionsToken(): void
    {
        $id = (string) $this->site($this->project, 'shop.example');
        $before = $this->monitor((int) $id);
        $tried = 0;
        foreach ([LookoutManageController::class, LookoutWorkController::class] as $class) {
            foreach ((new ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->class !== $class || in_array($method->name, self::SHOWN, true)) {
                    continue;
                }
                $name = substr(strrchr($class, '\\'), 1);
                $fields = ['id' => $id, 'ids' => [$id], 'do' => 'pause', 'addresses' => 'new.example', 'name' => 'x', 'on' => '0', 'task' => '0'];
                foreach (['GET', 'POST'] as $verb) {
                    try {
                        $this->ask($verb, $name, $method->name, ['id' => $id], $fields + ($verb === 'POST' ? ['csrf_token' => 'wrong'] : []), false);
                        $this->fail($method->name . ' went through a ' . $verb);
                    } catch (AccessForbiddenException) {
                        ++$tried;
                    }
                }
            }
        }

        $this->assertGreaterThan(24, $tried);
        $this->assertSame($before, $this->monitor((int) $id));
        $this->assertCount(1, $this->rows('monitors'));
    }

    /** The project in the address decides the right, so an id from another project must not slip in beside it. */
    public function testAnIdFromAnotherProjectIsRefusedEverywhere(): void
    {
        $other = $this->project('Other');
        $id = (string) $this->site($other, 'secret.example');
        $this->net['secret.example'] = ['error' => 'status', 'status' => 500];
        $this->sweep();
        $this->sweep();
        $incident = (string) $this->rows('incidents')[0]['id'];
        $this->container['projectUserRoleModel']->addUser($other, $this->container['userSession']->getId(), Role::PROJECT_MANAGER); // even for someone who manages both

        foreach ([
            fn () => $this->get('LookoutController', 'monitor', ['id' => $id]), fn () => $this->get('LookoutController', 'incident', ['id' => $incident]),
            fn () => $this->get('LookoutManageController', 'confirm', ['id' => $id]),
            fn () => $this->post('LookoutWorkController', 'check', ['id' => $id]), fn () => $this->post('LookoutWorkController', 'take', ['id' => $incident]), fn () => $this->post('LookoutWorkController', 'note', ['id' => $incident, 'text' => 'x']),
            fn () => $this->post('LookoutManageController', 'apply', ['ids' => [$id], 'do' => 'pause']), fn () => $this->post('LookoutManageController', 'update', ['id' => $id, 'name' => 'x']),
            fn () => $this->post('LookoutManageController', 'remove', ['id' => $id]), fn () => $this->post('LookoutManageController', 'newAddress', ['id' => $id]), fn () => $this->post('LookoutManageController', 'first', ['id' => $id]),
        ] as $i => $try) {
            try {
                $try();
                $this->fail("Request $i went through");
            } catch (AccessForbiddenException) {
                $this->assertSame('none', $this->answer[0]);
            }
        }
    }

    public function testAMemberCanFollowAnOutageButNotManage(): void
    {
        $id = (string) $this->site($this->project, 'shop.example');
        $this->net['shop.example'] = ['error' => 'status', 'status' => 500];
        $this->sweep();
        $this->sweep();
        $incident = (string) $this->rows('incidents')[0]['id'];
        $this->member($this->project, $this->login('mia'));

        $this->post('LookoutWorkController', 'take', ['id' => $incident]);
        $this->post('LookoutWorkController', 'note', ['id' => $incident, 'text' => 'The disk is full.']);
        $html = $this->get('LookoutController', 'incident', ['id' => $incident]);
        $this->assertStringContainsString('mia is on it', $html);
        $this->assertStringContainsString('mia: The disk is full.', $html);

        foreach (['remove' => ['id' => $id], 'apply' => ['ids' => [$id], 'do' => 'pause'], 'saveJob' => ['name' => 'x'], 'saveAlerts' => ['hook' => ''], 'automatic' => ['on' => '0'], 'watch' => ['site' => '1'], 'test' => []] as $action => $fields) {
            try {
                $this->post('LookoutManageController', $action, $fields);
                $this->fail($action . ' went through');
            } catch (AccessForbiddenException) {
                $this->assertNull($this->monitor((int) $id)['paused_at']);
            }
        }
    }

    public function testPastingSitesAnswersEachLine(): void
    {
        $this->container['projectModel']->update(['id' => $this->project, 'name' => 'Harvest']);
        $answer = json_decode($this->post('LookoutManageController', 'add', ['addresses' => "shop.example\n\nftp://x\nshop.example\nstaging.example | Staging"], true), true);

        $this->assertNull($answer['error']);
        $this->assertSame([true, false, false, true], array_map(static fn (array $i): bool => $i['id'] > 0, $answer['items']));
        $this->assertStringContainsString('Checking https://shop.example', $answer['items'][0]['html']);
        $this->assertStringContainsString('This is not a web address.', $answer['items'][1]['html']);
        $this->assertStringContainsString('This is watched already.', $answer['items'][2]['html']);
        $this->assertSame([], $this->asked, 'the page asks for each first check itself');

        $this->net['staging.example'] = ['error' => 'status', 'status' => 403, 'ok' => false];
        $good = json_decode($this->post('LookoutManageController', 'first', ['id' => (string) $answer['items'][0]['id']], true), true)['html'];
        $this->assertStringContainsString('Watching shop.example', $good);
        $this->assertStringContainsString('Answered 200 · 120 ms', $good);
        $this->assertStringContainsString('Alerts are on', $good);
        $never = json_decode($this->post('LookoutManageController', 'first', ['id' => (string) $answer['items'][3]['id']], true), true)['html'];
        $this->assertStringContainsString('Count 403 as working', $never);
        $this->assertStringContainsString('Alerts start after the first success', $never);

        $this->post('LookoutManageController', 'update', ['id' => (string) $answer['items'][3]['id'], 'expect' => '200-399,403']);
        $options = $this->container['lookoutMonitors']::options($this->monitor($answer['items'][3]['id']));
        $this->assertSame('200-399,403', $options['expect']);
        $this->assertSame('Staging', $this->monitor($answer['items'][3]['id'])['name'], 'a field that was not sent stays');

        $this->assertSame(['removed' => true], json_decode($this->post('LookoutManageController', 'remove', ['id' => (string) $answer['items'][3]['id'], 'undo' => '1'], true), true));
        $this->assertCount(1, $this->rows('monitors'));

        // Kanboard sends a dialog's form by AJAX too, and that one has to end on the overview.
        $this->post('LookoutManageController', 'remove', ['id' => (string) $answer['items'][0]['id']], true);
        $this->assertSame(['redirect', false], [$this->answer[0], (bool) $this->answer[2]]);
        $this->assertStringContainsString('action=overview', $this->answer[1]);
        $this->assertStringContainsString('shop.example is no longer watched.', $this->flash());
    }

    public function testAddingWorksWithoutJavaScript(): void
    {
        $this->post('LookoutManageController', 'add', ['addresses' => "shop.example\nftp://x"]);

        $this->assertSame('redirect', $this->answer[0]);
        $this->assertCount(1, $this->rows('monitors'));
        $said = $this->flash();
        $this->assertStringContainsString('Watching shop.example.', $said);
        $this->assertStringContainsString('ftp://x: This is not a web address.', $said);
    }

    public function testTooManyLinesAreRefusedAsAWhole(): void
    {
        $answer = json_decode($this->post('LookoutManageController', 'add', ['addresses' => implode("\n", array_map(static fn (int $i): string => "s$i.example", range(1, 21)))], true), true);

        $this->assertSame('Add up to 20 at once.', $answer['error']);
        $this->assertSame([], $this->rows('monitors'));
        $this->assertSame('', $this->flash(), 'it was said on the page already');
    }

    public function testSelectedMonitorsAreChangedTogether(): void
    {
        $a = $this->site($this->project, 'a.example');
        $b = $this->site($this->project, 'b.example');
        $beat = $this->container['lookoutMonitors']->addBeat($this->project, 'Backup', 86400, 600, $this->now)['id'];
        $ids = [(string) $a, (string) $b, (string) $beat];

        $this->assertSame(3, substr_count($this->get('LookoutController', 'overview', ['select' => '1']), 'name="ids[]"'));
        $this->post('LookoutManageController', 'apply', ['ids' => $ids, 'do' => 'every:900']);
        $this->assertSame([900, 900, 86400], array_map(fn (int $id): int => (int) $this->monitor($id)['every_s'], [$a, $b, $beat]));
        $this->post('LookoutManageController', 'apply', ['ids' => $ids, 'do' => 'hold:60']);
        $this->assertSame($this->now + 3600, (int) $this->monitor($b)['held_until']);
        $this->post('LookoutManageController', 'apply', ['ids' => $ids, 'do' => 'mute:60']);
        $this->assertStringContainsString('Muted for 1 h', $this->flash());
        $this->post('LookoutManageController', 'apply', ['ids' => [], 'do' => 'pause']);
        $this->assertNull($this->monitor($a)['paused_at']);
        $this->assertNotSame('', $this->flash());
    }

    public function testTheMonitorPageShowsItsFiguresAndSettings(): void
    {
        $id = (string) $this->site($this->project, 'shop.example');
        for ($i = 0; $i < 5; ++$i) {
            $this->sweep();
        }
        DashStub::$charts = [];
        foreach (['24h', '7d', '30d', '90d', 'nonsense'] as $range) {
            $html = $this->get('LookoutController', 'monitor', ['id' => $id, 'range' => $range]);
            $this->assertStringContainsString('Uptime=100%', $html);
        }
        $chart = DashStub::$charts[0];
        $this->assertCount(count($chart['labels']), $chart['values']);
        $this->assertContains(120, $chart['values']);
        $this->assertContains(null, $chart['values'], 'time nobody checked is a gap');
        $this->assertSame(90, preg_match_all('/<i class="(up|down|held|none)" title="\d{4}-/', $html));

        $this->post('LookoutManageController', 'update', ['id' => $id, 'name' => 'Shop', 'every' => '300', 'expect' => 'abc', 'text' => '', 'timeout' => '5', 'method' => 'HEAD']);
        $this->assertStringContainsString('Write statuses like', $this->flash());
        $this->assertStringContainsString('settings=1', $this->answer[1]);
        $this->post('LookoutManageController', 'update', ['id' => $id, 'name' => 'Shop', 'every' => '300', 'expect' => '200', 'text' => 'Welcome', 'timeout' => '5', 'method' => 'HEAD', 'header_name' => ['X-Key', ''], 'header_ref' => ['vault://3/password', '']]);
        $html = $this->get('LookoutController', 'monitor', ['id' => $id, 'settings' => '1']);
        $this->assertStringContainsString('value="Welcome"', $html);
        $this->assertStringContainsString('value="vault://3/password"', $html);
        $this->assertStringContainsString('Every 5 min', $this->get('LookoutController', 'monitor', ['id' => $id]));
    }

    public function testAJobsAddressIsShownOnceAndOnlyToWhoMadeIt(): void
    {
        $html = $this->post('LookoutManageController', 'saveJob', ['name' => 'Nightly backup', 'every' => '86400', 'grace' => '600']);
        $this->assertSame(1, preg_match('/;token=([a-f0-9]{64})/', $html, $found));
        $id = $this->rows('monitors')[0]['id'];

        $this->assertStringNotContainsString($found[1], $this->get('LookoutController', 'monitor', ['id' => $id, 'settings' => '1']));
        $this->assertStringNotContainsString($found[1], json_encode($this->rows('monitors')) . json_encode($this->rows('events')));

        $this->beat($found[1]);
        $this->assertSame(['text', 'ok', 200], $this->answer);
        $this->assertSame('up', $this->monitor((int) $id)['state']);

        $new = $this->post('LookoutManageController', 'newAddress', ['id' => $id]);
        $this->assertSame(1, preg_match('/;token=([a-f0-9]{64})/', $new, $next));
        $this->beat($found[1]);
        $this->assertSame(['text', 'unknown', 404], $this->answer);
        $this->now += 60;
        $this->beat($next[1]);
        $this->assertSame(['text', 'ok', 200], $this->answer);

        $this->assertStringContainsString('Give it a name.', $this->post('LookoutManageController', 'saveJob', ['name' => ' ', 'every' => '3600', 'grace' => '60']));
    }

    public function testTheWebhookMustBeAVaultReference(): void
    {
        $this->post('LookoutManageController', 'saveAlerts', ['task' => '1', 'hook' => 'https://hooks.slack.com/services/secret']);
        $this->assertStringContainsString('Put the webhook', $this->flash());
        $this->assertSame('', $this->container['lookoutSettings']->project($this->project)['hook']);

        $this->post('LookoutManageController', 'saveAlerts', ['email' => '1', 'hook' => 'vault://7/password']);
        $saved = $this->container['lookoutSettings']->project($this->project);
        $this->assertSame([false, true, 'vault://7/password'], [$saved['task'], $saved['email'], $saved['hook']]);

        $this->closed = [8];
        $this->post('LookoutManageController', 'saveAlerts', ['email' => '1', 'hook' => 'vault://8/password']);
        $this->assertStringContainsString('open it in Vault yourself', $this->flash());
        $this->assertSame('vault://7/password', $this->container['lookoutSettings']->project($this->project)['hook']);

        $this->assertTrue(json_decode($this->post('LookoutManageController', 'test', [], true, null, ['channel' => 'hook']), true)['ok']);
        $this->assertSame('https://hooks.example/7/password', $this->posts[0][0]);
        $this->assertSame('test', $this->posts[0][1]['event']);
        $this->assertTrue(json_decode($this->post('LookoutManageController', 'test', [], true, null, ['channel' => 'email']), true)['ok']);
        $this->assertSame('ana', $this->mails[0][0], 'a test goes to who asked for it');
        $this->assertFalse(json_decode($this->post('LookoutManageController', 'test', [], true, null, ['channel' => 'task']), true)['ok']);
        $this->hookWorks = false;
        $failed = json_decode($this->post('LookoutManageController', 'test', [], true, null, ['channel' => 'hook']), true);
        $this->assertSame([false, 'The webhook did not accept it.'], [$failed['ok'], $failed['message']]);
        $again = json_decode($this->post('LookoutManageController', 'test', [], true, null, ['channel' => 'hook']), true);
        $this->assertStringContainsString('a lot of tests in a minute', $again['message']);
        $this->assertCount(2, $this->posts);
        $this->assertStringNotContainsString('hooks.example', $this->get('LookoutManageController', 'alerts'));
    }

    public function testAnExportCanNotRunInASpreadsheet(): void
    {
        $this->site($this->project, 'shop.example', ['name' => '=HYPERLINK("http://evil")']);
        $this->site($this->project, 'blog.example');
        $this->get('LookoutManageController', 'export', ['what' => 'monitors']);

        $this->assertSame('csv', $this->answer[0]);
        $names = array_column($this->answer[1], 2);
        $this->assertContains('\'=HYPERLINK("http://evil")', $names);
        $this->assertCount(3, $names);
        $this->get('LookoutManageController', 'export', ['what' => 'incidents']);
        $this->assertCount(1, $this->answer[1]);
    }

    public function testTheOverviewNeverClaimsSitesAreUpWhenNobodyLooked(): void
    {
        $this->site($this->project, 'shop.example');
        $this->sweep();
        $this->assertStringContainsString('shop.example is up.', $this->get('LookoutController', 'overview'));

        $this->now += 600;
        $late = $this->get('LookoutController', 'overview');
        $this->assertStringContainsString('Checks stopped 10 min ago.', $late);
        $this->assertStringNotContainsString('class="lk-state up"', $late);

        $this->container['lookoutSettings']->stop('checks', true, $this->now);
        $off = $this->get('LookoutController', 'overview');
        $this->assertStringContainsString('Nothing is being checked.', $off);
        $this->assertStringNotContainsString('class="lk-state up"', $off);
    }

    private function beat(string $token): void
    {
        $this->get('LookoutBeatController', 'beat', ['token' => $token]);
    }
}
