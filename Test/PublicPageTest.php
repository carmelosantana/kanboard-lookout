<?php

namespace Kanboard\Plugin\Lookout\Test;

use InvalidArgumentException;
use Kanboard\Core\Security\Role;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\Lookout\Model\PublicWords;
use Kanboard\Plugin\Lookout\Model\Take;
use Kanboard\Plugin\Lookout\Net\Intake;

require_once __DIR__ . '/LookoutTestCase.php';
require_once __DIR__ . '/PorchStub.php';

/** What visitors get. Porch is a stand-in that keeps to its README; Packet too, unless the real one is here. */
class PublicPageTest extends LookoutTestCase
{
    private int $project;
    private int $shop;
    private int $pay;
    private PorchStub $porch;
    private IntakeStub $intake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['porchPages'] = $this->porch = new PorchStub();
        $this->container['porchSettings'] = $this->porch;
        $this->container['lookoutIntake'] = $this->intake = new IntakeStub($this->container);
        $this->project = $this->project('CANARY project');
        $this->shop = $this->site($this->project, 'https://CANARY-shop.internal.example/secret?key=CANARY | CANARY shop');
        $this->pay = $this->site($this->project, 'pay.internal.example | CANARY pay');
        $this->member($this->project, $this->login('canary-ana'), Role::PROJECT_MANAGER);
        $this->porch->add($this->project, 1);
        $this->kind()['changed']($this->page(), 'created');
        $this->container['lookoutPageActions']->update(1, ['services' => [
            ['monitor_id' => $this->pay, 'name' => 'Checkout', 'group' => 'Shop', 'about' => 'Paying for an order'], ['monitor_id' => $this->shop, 'name' => 'Shop', 'group' => 'Shop', 'speed' => false],
        ]]);
        $this->container['lookoutSettings']->keep('ran_at', $this->now);
    }

    private function kind(): array
    {
        return array_find($this->container['hook']->getListeners('porch:kinds')[0](), static fn (array $k): bool => $k['kind'] === 'uptime');
    }

    private function page(int $id = 1): array
    {
        return $this->porch->find($id);
    }

    private function asks(string $path, array $body = [], string $method = 'GET', array $query = []): ?array
    {
        return $this->kind()['answer']($this->page(), [
            'method' => $method, 'path' => $path, 'query' => $query, 'base' => '/porch/sunroom', 'address' => 'https://kb.example/porch/sunroom',
            'body' => static fn (): string => http_build_query($body), 'type' => 'application/x-www-form-urlencoded', 'accept' => 'text/html', 'ip' => '203.0.113.9',
        ]);
    }

    private function sees(): array
    {
        return $this->container['lookoutPublic']->view($this->page());
    }

    private function service(string $name): array
    {
        return array_find(array_merge(...array_column($this->sees()['groups'], 'services')), static fn (array $s): bool => $s['name'] === $name);
    }

    private function issues(string $action, mixed ...$args): array
    {
        return $this->container['lookoutIssueActions']->$action(...$args);
    }

    private function down(string ...$hosts): void
    {
        foreach ($hosts as $host) {
            $this->net[$host] = ['error' => 'http', 'status' => 502];
        }
        $this->sweep();
    }

    // --- What is shown ------------------------------------------------------------------------------------------------

    public function testOnlyWhatWasChosenIsShownUnderItsPublicName(): void
    {
        $hidden = $this->site($this->project, 'hidden.example | CANARY hidden');
        $this->assertSame([['Shop', ['Checkout', 'Shop']]], array_map(static fn (array $g): array => [$g['name'], array_column($g['services'], 'name')], $this->sees()['groups']));
        $this->down('hidden.example');
        $this->assertSame([], $this->sees()['open'], 'an outage of something the page does not show');
        $this->assertSame('up', $this->service('Checkout')['state']);
        $this->assertGreaterThan(0, $hidden);
    }

    public function testNothingInternalIsEverOnThePage(): void
    {
        $this->allow();
        $this->down('CANARY-shop.internal.example', 'pay.internal.example');
        $this->issues('note', 1, 'CANARY note');
        $this->issues('take', 1);
        $this->issues('write', 1, 'fixing', 'We are on it.', 30, true, 'Checkout fails');
        $secret = $this->report(['service' => $this->service('Checkout')['key'], 'what' => 'CANARY text', 'email' => 'canary@example.org']);
        $all = $this->container['lookoutPublic']->view($this->page());
        $paths = ['/', '/history', '/report', '/n/' . $all['open'][0]['key'], '/r/' . $secret, '/feed.atom', '/status.json', '/badge', '/copy'];
        foreach ($paths as $path) {
            $answer = json_encode($this->asks($path), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('Sunroom', $answer . 'Sunroom');
            $this->assertStringNotContainsStringIgnoringCase('canary', $answer, $path);
            $this->assertStringNotContainsString('internal.example', $answer, $path);
            $this->assertDoesNotMatchRegularExpression('/\b(502|task|monitor_id|issue_id)\b/', $answer, $path);
        }
        $this->assertStringNotContainsStringIgnoringCase('canary', json_encode($all));
    }

    public function testAnOutageNobodyWroteAboutIsShownAsWhatItIs(): void
    {
        $this->down('pay.internal.example');
        $open = $this->sees()['open'];
        $this->assertCount(1, $open);
        $this->assertSame([null, null, null, 'outage', [$this->service('Checkout')['key']], []], [$open[0]['key'], $open[0]['title'], $open[0]['stage'], $open[0]['kind'], $open[0]['services'], $open[0]['updates']]);
        $this->assertSame('down', $this->service('Checkout')['state']);
        $this->issues('take', 1);
        $this->assertNotNull($this->sees()['open'][0]['someone_since']);

        $this->net = [];
        $this->sweep();
        $this->assertSame([[], 1], [$this->sees()['open'], count($this->sees()['past'])]);
    }

    public function testOutagesFromBeforeThereWereIssuesAreInTheHistoryToo(): void
    {
        $this->down('pay.internal.example');
        $this->net = [];
        $this->sweep();
        $before = $this->sees()['past'];
        $this->container['db']->table('lookout_issue_incidents')->gt('issue_id', 0)->remove();
        $this->container['db']->table('lookout_issue_monitors')->gt('issue_id', 0)->remove();
        $this->container['db']->table('lookout_issues')->gt('id', 0)->remove();
        $this->assertSame($before, $this->sees()['past'], 'an update of the plugin forgets nothing');
        $this->container['db']->table('lookout_incidents')->gt('id', 0)->update(['ended_at' => null]);
        $this->assertSame([1, 0], [count($this->sees()['open']), count($this->sees()['past'])]);
    }

    public function testADraftIsNotShownAndHidingTakesItAway(): void
    {
        $id = $this->issues('create', $this->project, 'outage', 'Emails arrive late', [], 'looking', 'We are looking.')['id'];
        $this->assertSame([], $this->sees()['open']);
        $this->issues('show', $id, true);
        $key = $this->sees()['open'][0]['key'];
        $this->assertNotNull($this->asks('/n/' . $key));
        $this->issues('show', $id, false);
        $this->assertSame([[], null], [$this->sees()['open'], $this->asks('/n/' . $key)]);
        $this->assertNull($this->asks('/n/' . $id), 'numbers are not addresses');
    }

    public function testANoticeAboutSomethingElseIsNotOnThisPage(): void
    {
        $other = $this->site($this->project, 'other.example');
        $id = $this->issues('create', $this->project, 'outage', 'Something else', [$other], 'looking', 'Looking.', null, true)['id'];
        $this->assertSame([], $this->sees()['open']);
        $key = $this->container['lookoutIssues']->find($id)['public_key'];
        $this->assertNull($this->asks('/n/' . $key));
    }

    public function testATimeNobodyCheckedIsNeverUpNorDown(): void
    {
        $this->now += 3600;
        $view = $this->sees();
        $this->assertTrue($view['checks']['stalled']);
        $this->assertSame(['unknown', 'unknown'], array_column($view['groups'][0]['services'], 'state'));
        $this->container['lookoutSettings']->keep('ran_at', $this->now);
        $this->container['lookoutSettings']->stop('checks', true, $this->now);
        $this->assertTrue($this->sees()['checks']['stalled']);
    }

    /** A hole after we began is ours to admit. Only the time before we began is "not watched yet". */
    public function testADayNobodyCheckedIsNotADayBeforeWeWatched(): void
    {
        $today = intdiv($this->now, 86400) * 86400;
        $this->container['db']->table('lookout_monitors')->eq('id', $this->pay)->update(['created_at' => $today - 3 * 86400 + 3600]);
        foreach ([3 => 82800, 1 => 86400] as $ago => $up) {
            $this->container['db']->table('lookout_days')->insert(['monitor_id' => $this->pay, 'day' => $today - $ago * 86400, 'up_s' => $up, 'down_s' => 0, 'held_s' => 0]);
        }
        $service = $this->service('Checkout');
        $this->assertSame(['empty', 'up', 'unknown', 'up'], array_slice(array_map(PublicWords::day(...), $service['days']), -5, 4));
        $this->assertStringEndsWith(': not checked for 1 day', PublicWords::dayText($service['days'][87]));
        $this->assertSame(count(array_filter($service['days'], static fn (array $d): bool => $d['known'] && $d['up_s'] > 0)), $service['watched_days'], 'the percentage covers only the days we looked');
    }

    public function testUptimeIsRoundedDownAndMaintenanceCountsForNeither(): void
    {
        $today = intdiv($this->now, 86400) * 86400;
        for ($i = 1; $i <= 20; ++$i) {
            $this->container['db']->table('lookout_days')->insert(['monitor_id' => $this->pay, 'day' => $today - $i * 86400, 'up_s' => 86399 - ($i === 3 ? 3600 : 0), 'down_s' => $i === 1 ? 1 : 0, 'held_s' => $i === 3 ? 3600 : 0]);
        }
        $this->container['configModel']->save(['lookout_keep_hours' => 14]);
        $s = $this->service('Checkout');
        $this->assertCount(90, $s['days']);
        $this->assertSame('99.99', $s['uptime_90d'], 'one second down is not 100');
        $third = array_find($s['days'], static fn (array $d): bool => $d['day'] === gmdate('Y-m-d', $today - 3 * 86400));
        $this->assertSame([true, 3600, 0], [$third['known'], $third['planned_s'], $third['down_s']]);
        $this->assertNull($this->service('Shop')['speed'], 'the manager keeps response times off');
        $this->assertCount(24, $s['speed']);
    }

    public function testPlannedWorkIsAheadThenUnderWayThenPast(): void
    {
        $from = $this->now + 600;
        $this->issues('create', $this->project, 'planned', 'Moving the shop', [$this->shop], null, 'Off for an hour.', null, true, $from, $from + 3600);
        $this->assertSame(['Moving the shop'], array_column($this->sees()['upcoming'], 'title'));
        $this->now = $from - 60;
        $this->sweep();
        $this->assertSame([[], ['under_way'], 'planned'], [$this->sees()['upcoming'], array_column($this->sees()['open'], 'stage'), $this->service('Shop')['state']]);
        $this->now = $from + 3600;
        $this->sweep();
        $this->assertSame([[], [], ['Moving the shop']], [$this->sees()['upcoming'], $this->sees()['open'], array_column($this->sees()['past'], 'title')]);
    }

    // --- How it reads --------------------------------------------------------------------------------------------------

    /** Parsed the way a browser does it. Nothing in it may need what the policy forbids. */
    private function html(string $path, array $query = [], array $post = []): \Dom\HTMLDocument
    {
        $body = $this->asks($path, $post, $post === [] ? 'GET' : 'POST', $query)['page']['body'];
        libxml_use_internal_errors(true);
        $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><title>x</title>' . $body);
        $this->assertSame([], array_map(static fn (\LibXMLError $e): string => trim($e->message), libxml_get_errors()), $path);
        libxml_clear_errors();
        $this->assertSame([1, 1, 0], [$doc->querySelectorAll('h1')->length, $doc->querySelectorAll('main')->length, $doc->querySelectorAll('[style], [onclick], script, style, noscript')->length], $path);

        return $doc;
    }

    private static function words(\Dom\HTMLDocument $doc, string $at = 'main'): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', implode(' ', array_map(static fn (\Dom\Element $e): string => $e->textContent, iterator_to_array($doc->querySelectorAll($at))))));
    }

    public function testEveryPageIsWholeWithoutAScript(): void
    {
        $this->allow();
        $this->down('pay.internal.example');
        $this->issues('write', 1, 'fixing', "First.\nYou have <b>not</b> been charged.", 30, true, 'Checkout fails for some people');
        $secret = $this->report(['service' => 'other', 'what' => 'x']);
        foreach (['/', '/history', '/follow', '/report', '/n/' . $this->sees()['open'][0]['key'], '/r/' . $secret] as $path) {
            $doc = $this->html($path);
            foreach ($doc->querySelectorAll('time') as $time) {
                $this->assertMatchesRegularExpression('/\d\d:\d\d|\d{4}/', $time->textContent, $path);
            }
        }
        $home = $this->html('/');
        $this->assertSame('Checkout fails for some people', self::words($home, 'h1'));
        $this->assertSame('First. You have <b>not</b> been charged.', self::words($home, '.up-lead p:first-child'));
        $this->assertStringContainsString('Shop still works.', self::words($home, '.up-lead'));
        $this->assertStringContainsString('in 30 minutes', self::words($home, '.up-due'));
        $this->assertStringContainsString($this->sees()['page']['address'] . '/r/' . $secret, self::words($this->html('/r/' . $secret), '.up-address'));
        $this->assertStringContainsString('r/<wbr>' . $secret . '</code>', $this->html('/r/' . $secret)->saveHtml(), 'a long address breaks after a slash, not inside a word');
    }

    public function testTwoProblemsAreBothTold(): void
    {
        $this->down('pay.internal.example');
        $this->issues('write', 1, 'fixing', 'We are on it.', 30, true, 'Checkout fails');
        $this->now += 60;
        $this->issues('create', $this->project, 'outage', 'Emails arrive late', [], 'looking', 'We are looking.', 90, true);
        $home = $this->html('/');
        $this->assertStringEndsWith(', and 1 more problem', self::words($home, 'h1'));
        foreach (['Checkout fails', 'We are on it.', 'Emails arrive late', 'We are looking.', 'in 29 minutes', 'in 1 hour 30 minutes'] as $said) {
            $this->assertStringContainsString($said, self::words($home), $said);
        }
        $this->assertSame(2, $home->querySelectorAll('[data-due]')->length);
        $this->assertStringNotContainsString('still work', self::words($home), 'a notice about nothing we name may touch anything');
    }

    public function testALatePromiseSaysSo(): void
    {
        $this->down('pay.internal.example');
        $this->issues('write', 1, 'fixing', 'We are on it.', 5, true, 'Checkout fails');
        $this->now += 12 * 60;
        $this->container['lookoutSettings']->keep('ran_at', $this->now);
        $due = self::words($this->html('/'), '.up-due.late');
        foreach (['You should have heard from us by', '7 minutes late', 'We are late.'] as $said) {
            $this->assertStringContainsString($said, $due);
        }
    }

    public function testNobodyIsSaidToBeOnItUntilSomebodyIs(): void
    {
        $this->allow();
        $this->down('pay.internal.example');
        $text = self::words($this->html('/'));
        $this->assertStringContainsString('Nobody from our team has taken it on yet', $text);
        $this->assertStringContainsString('We have not said yet when the next update comes.', $text);
        $this->assertStringContainsString('Our checks see this already', self::words($this->html('/report'), '.up-known'));
        $this->issues('take', 1);
        $this->assertStringContainsString('Somebody from our team has been on it since', self::words($this->html('/')));
    }

    public function testAFormThatDidNotGetThroughSaysSoFirst(): void
    {
        $this->allow();
        $typed = ['service' => 'other', 'what' => 'Long words I do not want to lose', 'email' => 'lena@example.org'];
        $wrong = $this->html('/report', [], ['what' => ''] + $typed);
        $this->assertSame(['what', 'what-wrong what-hint'], [$wrong->querySelector('[autofocus]')->id, $wrong->getElementById('what')->getAttribute('aria-describedby')]);
        foreach ([429 => 'Too many reports right now', 503 => 'Your report did not get through'] as $status => $says) {
            $this->intake->status = $status;
            $doc = $this->html('/report', [], $typed);
            $this->assertStringStartsWith($says, self::words($doc, '[role=alert][autofocus]'));
            $this->assertSame([$typed['what'], $typed['email'], 'other'], [trim($doc->getElementById('what')->textContent), $doc->getElementById('email')->getAttribute('value'), $doc->querySelector('option[selected]')->getAttribute('value')]);
        }
    }

    // --- Reports -------------------------------------------------------------------------------------------------------

    /** @return string the private link's secret */
    private function report(array $fields): string
    {
        $answer = $this->asks('/report', $fields, 'POST');
        $this->assertSame(303, $answer['status'], json_encode($answer));
        $this->assertMatchesRegularExpression('~\A/porch/sunroom/r/[A-Za-z0-9_-]{22}\z~', $answer['headers']['Location']);

        return substr($answer['headers']['Location'], strlen('/porch/sunroom/r/'));
    }

    private function allow(bool $on = true): void
    {
        $this->container['lookoutPageActions']->update(1, ['reports' => $on]);
    }

    public function testAReportBecomesACardInTheIssuesLaneAndNothingElse(): void
    {
        $this->assertNull($this->asks('/report'), 'off until a manager turns it on');
        $this->allow();
        $this->assertTrue($this->sees()['page']['takes_reports']);
        $secret = $this->report(['service' => $this->service('Checkout')['key'], 'what' => "It says error 7.\nTwice.", 'email' => 'lena@example.org']);
        $row = $this->rows('reports')[0];
        $this->assertSame([$this->pay, 'received', null, hash('sha256', $secret)], [(int) $row['monitor_id'], $row['state'], $row['issue_id'], $row['secret_hash']]);
        $this->assertStringNotContainsString('error 7', json_encode($row));
        $this->assertStringNotContainsString('lena', json_encode($row));
        $task = $this->container['taskFinderModel']->getById($row['task_id']);
        $this->assertSame('Checkout: It says error 7.', $task['title']);
        $this->assertSame('Issues', $this->container['swimlaneModel']->getNameById($task['swimlane_id']));
        $this->assertSame('up', $this->service('Checkout')['state'], 'people can say what they want, the checks decide');
        $this->assertSame([], $this->sees()['open']);
    }

    public function testWrongFieldsAreAnsweredAndNothingIsMade(): void
    {
        $this->allow();
        $answer = $this->asks('/report', ['service' => 'nope', 'what' => ' ', 'email' => 'not an address'], 'POST');
        $this->assertSame(422, $answer['status']);
        $this->assertStringContainsString('not an address', $answer['page']['body'], 'what was typed is still there');
        $this->assertSame([[], 0], [$this->rows('reports'), $this->intake->handed]);
        $this->intake->status = 429;
        $this->assertSame(429, $this->asks('/report', ['service' => 'other', 'what' => 'x'], 'POST')['status']);
        $this->intake->status = 503;
        $this->assertSame(503, $this->asks('/report', ['service' => 'other', 'what' => 'x'], 'POST')['status']);
        $this->assertSame([], $this->rows('reports'));
    }

    public function testSendingTheSameFormTwiceIsOneReport(): void
    {
        $this->allow();
        preg_match('/name="once" value="([^"]+)"/', $this->asks('/report')['page']['body'], $once);
        $fields = ['service' => 'other', 'what' => 'x', 'once' => $once[1]];
        $this->assertSame([$once[1], $once[1], 1, 1], [$this->report($fields), $this->report($fields), count($this->rows('reports')), $this->intake->handed]);
        $this->intake->status = 503;
        $this->asks('/report', ['once' => str_repeat('b', 22)] + $fields, 'POST');
        $this->assertCount(1, $this->rows('reports'), 'what failed can be sent again');
    }

    public function testAPageTakesOnlySoManyReportsAnHour(): void
    {
        $this->allow();
        $limits = [];
        for ($hour = 0; $hour < 5; ++$hour) {
            for ($taken = 0; $this->asks('/report', ['service' => 'other', 'what' => 'x'], 'POST')['status'] === 303; ++$taken) {
                $this->assertLessThan(40, $taken);
            }
            $this->assertSame(429, $this->asks('/report', ['service' => 'other', 'what' => 'x'], 'POST')['status']);
            $this->assertGreaterThanOrEqual(20, $taken);
            $limits[] = $taken;
            $this->now += 7200;
        }
        $this->assertGreaterThan(1, count(array_unique($limits)), 'who runs into it can\'t tell how many there were');
    }

    public function testWhoToldUsFirstGetsTheCreditAndSeesWhatCameOfIt(): void
    {
        $this->allow();
        $key = $this->service('Checkout')['key'];
        $secret = $this->report(['service' => $key, 'what' => 'Paying fails.']);
        $this->assertSame('received', $this->receipt($secret)['state']);
        $this->now += 120;
        $this->down('pay.internal.example');
        $this->assertSame(['minutes' => 3], $this->sees()['open'][0]['told_first']);
        $this->assertSame(['linked', null], [$this->receipt($secret)['state'], $this->receipt($secret)['notice']]);
        $later = $this->report(['service' => $key, 'what' => 'Me too.']);
        $this->assertSame('linked', $this->receipt($later)['state']);

        $this->issues('write', 1, 'fixing', 'Found it.', null, true, 'Checkout fails');
        $this->assertSame($this->sees()['open'][0]['key'], $this->receipt($secret)['notice']['key']);
        $this->issues('write', 1, 'over', 'Fixed.', null);
        $this->assertSame('fixed', $this->receipt($secret)['state']);
        $this->assertNull($this->asks('/r/' . str_repeat('a', 22)));
    }

    private function receipt(string $secret): array
    {
        return $this->container['lookoutReports']->receipt($this->page(), $secret);
    }

    public function testTheTeamCanAnswerAndLinkAndClosingTheCardClosesIt(): void
    {
        $this->allow();
        $do = $this->container['lookoutPageActions'];
        $first = $this->report(['service' => 'other', 'what' => 'Photos are gone.']);
        $second = $this->report(['service' => 'other', 'what' => 'Mail is late.']);
        $do->answer(1, 'Please send them again.', true);
        $this->assertSame(['fixed', 'Please send them again.'], [$this->receipt($first)['state'], $this->receipt($first)['reply']]);

        $issue = $this->issues('create', $this->project, 'outage', 'Mail is late', [], 'looking', 'Looking.', null, true)['id'];
        $do->link(2, $issue);
        $this->assertSame('linked', $this->receipt($second)['state']);
        $this->assertSame(1, $this->issues('issue', $issue)['reports']);
        $do->link(2, null);
        $this->container['taskStatusModel']->close($this->rows('reports')[1]['task_id']);
        $this->assertSame('closed', $this->receipt($second)['state']);
        $list = $do->reports($this->project);
        $this->assertSame([2, 1], array_column($list['reports'], 'id'));
        $this->assertStringNotContainsString('Photos', json_encode($list), 'the words are in the card');
    }

    public function testReportsNeedPacketAndAnHonestReasonWhenTheyCantWork(): void
    {
        $this->intake->refusal = 'Install Packet to take reports.';
        try {
            $this->allow();
            $this->fail('Turned on without Packet.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Packet', $e->getMessage());
        }
        $this->intake->refusal = null;
        $this->allow();
        $this->allow(false);
        $this->assertSame([null, 'off'], [$this->asks('/report'), $this->intake->state]);
    }

    // --- Following -----------------------------------------------------------------------------------------------------

    public function testTheFeedTheJsonAndTheBadgeSayTheSame(): void
    {
        $this->issues('create', $this->project, 'outage', 'Emails <late> & lost', [], 'looking', 'We are "looking".', null, true);
        $feed = $this->asks('/feed.atom');
        $xml = simplexml_load_string($feed['body']);
        $this->assertSame('application/atom+xml; charset=utf-8', $feed['type']);
        $this->assertSame('Emails <late> & lost', (string) $xml->entry[0]->title);
        $this->assertStringStartsWith('https://kb.example/porch/sunroom/n/', (string) $xml->entry[0]->link['href']);

        $json = json_decode($this->asks('/status.json')['body'], true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame(['Sunroom', 'trouble', 'Emails <late> & lost'], [$json['page']['title'], $json['state'], $json['open'][0]['title']]);
        $this->assertSame('*', $this->asks('/status.json')['headers']['Access-Control-Allow-Origin']);
        $badge = $this->asks('/badge');
        $this->assertSame('image/svg+xml', $badge['type']);
        $this->assertNotFalse(simplexml_load_string($badge['body']));
        $this->assertStringContainsString('Trouble', $badge['body']);
    }

    public function testTheCopyStandsAlone(): void
    {
        $this->allow();
        $copy = $this->asks('/copy');
        $this->assertStringNotContainsString('<link rel="stylesheet"', $copy['body']);
        $this->assertStringNotContainsString('<script', $copy['body']);
        $this->assertDoesNotMatchRegularExpression('~<form|/report"~', $copy['body'], 'nothing that needs our server');
        $this->assertStringContainsString(gmdate('Y-m-d\TH:i:s\Z', $this->now), $copy['body']);
        $this->assertNotSame([], $copy['styles']);
        $doc = \Dom\HTMLDocument::createFromString($copy['body']);
        $this->assertSame(['#main', '#main', 'https://sunroom.example/'], array_map(static fn (\Dom\Element $a): string => $a->getAttribute('href'), iterator_to_array($doc->querySelectorAll('a'))));
    }

    // --- Setting it up -------------------------------------------------------------------------------------------------

    public function testAPageNeedsAServiceBeforeItCanBePublished(): void
    {
        $this->assertNull($this->kind()['ready']($this->page()));
        $do = $this->container['lookoutPageActions'];
        $do->update(1, ['services' => []]);
        $this->assertNotNull($this->kind()['ready']($this->page()));
        $other = $this->site($this->project('Other'), 'foreign.example');
        foreach ([[['monitor_id' => $other, 'name' => 'x']], [['monitor_id' => $this->shop, 'name' => '']], [['monitor_id' => $this->shop, 'name' => 'a'], ['monitor_id' => $this->shop, 'name' => 'b']]] as $wrong) {
            try {
                $do->update(1, ['services' => $wrong]);
                $this->fail(json_encode($wrong));
            } catch (InvalidArgumentException) {
                $this->assertSame([], $do->page(1)['services']);
            }
        }
    }

    /** What an agent sends: one site at a time, and only what changes. */
    public function testOneSiteAtATimeKeepsTheOthersAsTheyAre(): void
    {
        $do = $this->container['lookoutPageActions'];
        $names = static fn (array $page): array => array_column($page['services'], 'name');
        $key = $this->service('Checkout')['key'];
        $blog = $this->site($this->project, 'blog.internal.example');

        $this->assertSame(['Checkout', 'Shop', 'Blog'], $names($do->put(1, $blog, ['name' => 'Blog'])), 'a new one goes last');
        $this->assertSame(['Blog', 'Checkout', 'Shop'], $names($do->put(1, $blog, ['place' => 1])));
        $page = $do->put(1, $this->pay, ['name' => 'Paying', 'about' => '']);
        $this->assertSame(['Blog', 'Paying', 'Shop'], $names($page));
        $this->assertSame(['monitor_id' => $this->pay, 'key' => $key, 'name' => 'Paying', 'group' => 'Shop', 'about' => '', 'speed' => true], $page['services'][1]);
        $this->assertSame(['Blog', 'Shop'], $names($do->drop(1, $this->pay)));
        $this->assertSame(['Shop', 'Blog'], $names($do->put(1, $blog, ['place' => 99])), 'past the end is the end');

        foreach ([fn () => $do->put(1, $this->pay, []), fn () => $do->put(1, $this->site($this->project('Other'), 'foreign.example'), ['name' => 'x']), fn () => $do->put(1, $blog, ['name' => '']), fn () => $do->drop(1, $this->pay)] as $n => $wrong) {
            try {
                $wrong();
                $this->fail("Took wrong one $n.");
            } catch (InvalidArgumentException) {
                $this->assertSame(['Shop', 'Blog'], $names($do->page(1)));
            }
        }
        $this->porch->pages[1]['published_at'] = $this->now;
        $do->drop(1, $blog);
        $this->expectExceptionMessage('Leave at least one');
        $do->drop(1, $this->shop);
    }

    public function testAServiceKeepsItsPublicKeyWhenItIsRenamed(): void
    {
        $before = $this->service('Checkout')['key'];
        $this->container['lookoutPageActions']->update(1, ['services' => [['monitor_id' => $this->pay, 'name' => 'Paying']]]);
        $this->assertSame($before, $this->service('Paying')['key']);
    }

    public function testRemovingThePageTakesItsServicesReportsAndFormAlong(): void
    {
        $this->allow();
        $this->report(['service' => 'other', 'what' => 'x']);
        $this->kind()['changed']($this->page(), 'removed');
        $this->assertSame([[], 0, 0, 'off'], [$this->rows('reports'), $this->container['db']->table('lookout_shown')->count(), $this->container['db']->table('lookout_pages')->count(), $this->intake->state]);
    }

    public function testChangesDropWhatPorchKept(): void
    {
        $does = function (callable $what): array {
            $this->porch->forgotten = [];
            $what();

            return array_unique($this->porch->forgotten);
        };
        $this->assertSame([1], $does(fn () => $this->down('pay.internal.example')));
        $this->assertSame([1], $does(fn () => $this->issues('write', 1, 'fixing', 'We are on it.', 30, true, 'Checkout fails')));
        $this->net = [];
        $this->assertSame([1], $does(fn () => $this->sweep()), 'the checks pass again, and only a person ends what a person wrote');
        $this->assertNotNull($this->sees()['open'][0]['works_since']);
        $this->assertSame([], $does(fn () => $this->sweep()), 'nothing new, nothing dropped');
    }

    public function testFootfallsSitesOfPublicPagesAreNotWatched(): void
    {
        $this->container['footfallSites'] = static fn (): object => new class {
            public function forProject(int $id): array
            {
                return [['id' => 5, 'name' => 'Real', 'domain' => 'real.example', 'project_id' => $id], ['id' => 6, 'name' => 'Status page', 'domain' => 'status.example', 'project_id' => $id]];
            }
        };
        $this->container['porchVisits'] = static fn (): object => new class {
            public function sites(): array
            {
                return [6];
            }
        };
        $this->assertSame(['Real'], array_column($this->container['lookoutSites']->found($this->project), 'name'));
    }

    // --- Drafts and what is hidden change nothing here ----------------------------------------------------------------

    private function denied(callable $try, string $why): void
    {
        try {
            $try();
        } catch (\JsonRPC\Exception\AccessDeniedException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail($why);
    }

    public function testAnAgentLimitedToDraftsChangesNothingAVisitorSees(): void
    {
        $this->allow();
        $secret = $this->report(['service' => $this->service('Checkout')['key'], 'what' => 'Paying fails.']);
        $fixed = $this->issues('create', $this->project, 'outage', 'Something fixed', [], 'looking', 'x', null, true)['id'];
        $this->issues('write', $fixed, 'over', 'Done.');
        $this->porch->agents = 'draft';
        $this->container['lookoutAccess']->via('mcp');
        $this->denied(fn () => $this->container['lookoutPageActions']->link(1, $fixed), 'link');
        $this->denied(fn () => $this->container['lookoutPageActions']->link(1, null), 'unlink');
        $this->issues('create', $this->project, 'outage', 'A draft', [$this->pay], 'looking', 'x');
        $this->assertSame('received', $this->receipt($secret)['state']);

        $this->now += 120;
        $this->down('pay.internal.example');
        $before = $this->sees()['open'];
        $this->assertCount(1, $before);
        $this->denied(fn () => $this->issues('write', 3, 'over', 'It is over.'), 'a report hangs on it');
        $this->down('CANARY-shop.internal.example');
        $this->now += 600;
        $both = $this->sees()['open'];
        foreach ($this->issues('issues', $this->project)['issues'] as $issue) {
            if (!$issue['shown'] && $issue['reports'] === 0) {
                $this->issues('write', $issue['id'], 'over', 'It is over.', null, null, 'A title');
            }
        }
        $this->assertSame($both, $this->sees()['open'], 'the bare fact stays while somebody drafts');
    }

    public function testRemovingAMonitorShowsItsIssueNowhereElse(): void
    {
        $other = $this->site($this->project, 'other.example');
        $id = $this->issues('create', $this->project, 'outage', 'Something else', [$other], 'looking', 'Looking.', null, true)['id'];
        $key = $this->container['lookoutIssues']->find($id)['public_key'];
        $this->container['lookoutActions']->remove([$other]);
        $this->assertSame([[], null], [$this->sees()['open'], $this->asks('/n/' . $key)]);
        $this->issues('edit', $id, ['title' => 'Renamed']);
        $this->assertSame([], $this->sees()['open']);
        $this->issues('edit', $id, ['monitor_ids' => []]);
        $this->assertSame(['Renamed'], array_column($this->sees()['open'], 'title'), 'a person said that it is about everything');
    }

    public function testWhatIsHiddenLendsNoTimesToWhatIsShown(): void
    {
        $this->allow();
        $this->site($this->project, 'hidden.example | CANARY hidden');
        $this->down('hidden.example');
        $this->now += 120;
        $this->down('pay.internal.example');
        $this->assertCount(1, $this->rows('issues'), 'one issue for the team');
        [$hidden, $pay] = $this->rows('incidents');
        $this->container['lookoutActions']->take((int) $hidden['id']);
        $open = $this->sees()['open'][0];
        $this->assertSame([strtotime($open['started_at']), $open['someone_since']], [(int) $pay['started_at'], null]);
        $secret = $this->report(['service' => $this->service('Checkout')['key'], 'what' => 'Paying fails.']);

        unset($this->net['pay.internal.example']);
        $this->sweep();
        $past = $this->sees()['past'];
        $this->assertSame([[], (int) $this->rows('incidents')[1]['ended_at'], 'fixed'], [$this->sees()['open'], strtotime($past[0]['ended_at']), $this->receipt($secret)['state']]);
        $this->issues('show', 1, true, 'Checkout fails');
        $shown = $this->sees()['open'][0];
        $this->assertSame([(int) $pay['started_at'], (int) $this->rows('incidents')[1]['ended_at'], null], [strtotime($shown['started_at']), strtotime($shown['works_since']), $shown['someone_since']]);
        $works = $shown['works_since'];
        $this->now += 600;
        $this->net = [];
        $this->sweep();
        $this->assertSame($works, $this->sees()['open'][0]['works_since']);
    }

    public function testAPagePublishedMeanwhileIsNotChangedByADraft(): void
    {
        $this->porch->agents = 'draft';
        $this->container['lookoutAccess']->via('mcp');
        $do = $this->container['lookoutPageActions'];
        $do->put(1, $this->pay, ['name' => 'Paying']);
        $this->porch->held = fn () => $this->porch->pages[1]['published_at'] = $this->now;
        foreach (['put' => [$this->pay, ['name' => 'Mine now']], 'drop' => [$this->pay], 'update' => [['services' => [['monitor_id' => $this->pay, 'name' => 'Mine now']]]]] as $action => $args) {
            $this->porch->pages[1]['published_at'] = null;
            $this->denied(fn () => $do->$action(1, ...$args), $action);
        }
        $this->porch->pages[1]['published_at'] = null;
        $this->denied(fn () => $do->update(1, ['reports' => true]), 'reports');
        $this->assertSame(['Paying', 'off'], [array_find($do->page(1)['services'], fn (array $s): bool => $s['monitor_id'] === $this->pay)['name'], $this->intake->state ?: 'off']);
    }

    /** @return array<string, list<?string>> titles by where they are */
    private function titles(array $view): array
    {
        return array_map(static fn (array $all): array => array_column($all, 'title'), array_intersect_key($view, ['open' => 1, 'upcoming' => 1, 'past' => 1]));
    }

    public function testNothingThatIsNotOnThePagePushesAnythingOffIt(): void
    {
        $hidden = $this->site($this->project, 'hidden.example | CANARY hidden');
        $done = $this->issues('create', $this->project, 'outage', 'Long over', [$this->pay], 'looking', 'x', null, true)['id'];
        $this->issues('write', $done, 'over', 'Done.');
        $this->issues('create', $this->project, 'outage', 'Payments are slow', [$this->pay], 'looking', 'x', null, true);
        $this->issues('create', $this->project, 'outage', 'About everything', [], 'looking', 'x', null, true);
        $this->issues('create', $this->project, 'planned', 'New cables', [$this->pay], null, 'x', null, true, $this->now + 7200, $this->now + 9000);
        $this->down('pay.internal.example');
        $before = [$this->titles($this->sees()), $this->titles($this->container['lookoutPublic']->small($this->page(), true))];
        $this->assertEqualsCanonicalizing(['Payments are slow', 'About everything', null], $before[0]['open']);
        $this->assertSame([['New cables'], ['Long over']], [$before[0]['upcoming'], $before[0]['past']]);

        $this->now += 60;
        $table = $this->container['db']->table(...);
        for ($i = 0; $i < 110; ++$i) {
            foreach ([['shown' => 0, 'stage' => 'looking'], ['shown' => 0, 'stage' => 'over', 'ended_at' => $this->now], ['shown' => -1, 'stage' => 'looking'], ['shown' => 1, 'stage' => 'looking'], ['shown' => 1, 'stage' => 'over', 'ended_at' => $this->now]] as $n => $values) {
                $id = $table('lookout_issues')->persist($values + ['project_id' => $this->project, 'public_key' => sprintf('%04d%04d', $n, $i), 'kind' => 'outage', 'title' => 'CANARY', 'started_at' => $this->now, 'created_at' => $this->now]);
                $table('lookout_issue_monitors')->insert(['issue_id' => $id, 'monitor_id' => $values['shown'] === 1 ? $hidden : $this->pay]);
            }
            $table('lookout_incidents')->insert(['project_id' => $this->project, 'monitor_id' => $hidden, 'started_at' => $this->now, 'confirmed_at' => $this->now, 'ended_at' => $this->now]);
        }
        $this->assertSame($before, [$this->titles($this->sees()), $this->titles($this->container['lookoutPublic']->small($this->page(), true))]);
    }

    public function testWhatIsNotOverStaysHoweverMuchEndedSince(): void
    {
        $this->issues('create', $this->project, 'outage', 'Still slow', [$this->pay], 'looking', 'x', null, true);
        $this->down('pay.internal.example');
        $this->now += 401 * 86400;
        for ($i = 0; $i < 110; ++$i) {
            $id = $this->container['db']->table('lookout_issues')->persist(['project_id' => $this->project, 'public_key' => sprintf('%08d', $i), 'kind' => 'outage', 'title' => 'Short', 'stage' => 'over', 'shown' => 1, 'started_at' => $this->now, 'ended_at' => $this->now, 'created_at' => $this->now]);
            $this->container['db']->table('lookout_issue_monitors')->insert(['issue_id' => $id, 'monitor_id' => $this->pay]);
        }
        $seen = $this->titles($this->sees());
        $this->assertEqualsCanonicalizing(['Still slow', null], $seen['open']);
        $this->assertCount(100, $seen['past']);
    }

    public function testTheCardOfAReportLeadsToItsIssueWithoutTellingAnythingAboutIt(): void
    {
        $this->allow();
        $words = fn (int $report): string => $this->container['taskFinderModel']->getById($this->rows('reports')[$report - 1]['task_id'])['description'];
        $first = $this->issues('create', $this->project, 'outage', 'Payments are slow', [$this->pay], 'looking', 'x', null, true);
        $second = $this->issues('create', $this->project, 'outage', 'Photos are gone', [], 'looking', 'x', null, true);
        $leads = static fn (array $issue): string => '~\A[^\[]*Paying fails\.[^\[]*\n\n\[Open the issue\]\(http[^)]*id=' . $issue['id'] . '\)\z~';
        $this->report(['service' => $this->service('Checkout')['key'], 'what' => 'Paying fails.', 'email' => 'lena@example.org']);
        $this->assertMatchesRegularExpression($leads($first), str_replace('&amp;', '&', $words(1)));
        $do = $this->container['lookoutPageActions'];
        $do->link(1, $second['id']);
        $this->assertMatchesRegularExpression($leads($second), str_replace('&amp;', '&', $words(1)), 'only the one it is about now');
        $do->link(1, null);
        $this->assertStringNotContainsString('Open the issue', $words(1));
        $this->assertStringContainsString('lena@example.org', $words(1), 'and what the visitor wrote stays');
        $do->link(1, $first['id']);
        $this->assertStringNotContainsString('Payments are slow', $words(1));
        // Kanboard shows the title of a linked card, as it is now, to people who may not open it.
        $this->assertSame([], $this->container['db']->table('task_has_links')->findAll());
    }

    /** An outage with an issue of its own, or in this one, or from before there were any. @return int the issue */
    private function outage(int $started, ?int $ended, int $monitor, ?int $issue = null, bool $alone = false): int
    {
        $table = $this->container['db']->table(...);
        $incident = (int) $table('lookout_incidents')->persist(['project_id' => $this->project, 'monitor_id' => $monitor, 'started_at' => $started, 'confirmed_at' => $started, 'ended_at' => $ended]);
        if ($alone) {
            return 0;
        }
        $issue ??= (int) $table('lookout_issues')->persist(['project_id' => $this->project, 'public_key' => substr(bin2hex(random_bytes(4)), 0, 8), 'kind' => 'outage', 'seen' => 1, 'title' => '', 'stage' => $ended === null ? 'looking' : 'over', 'started_at' => $started, 'ended_at' => $ended, 'created_at' => $started]);
        $table('lookout_issue_incidents')->insert(['incident_id' => $incident, 'issue_id' => $issue]);

        return $issue;
    }

    public function testWhatIsStillGoingOnTakesNoPlaceInThePast(): void
    {
        $hidden = $this->site($this->project, 'hidden.example | CANARY hidden');
        foreach ([true, false] as $alone) {
            foreach (['lookout_issue_incidents' => 'issue_id', 'lookout_issues' => 'id', 'lookout_incidents' => 'id'] as $table => $column) {
                $this->container['db']->table($table)->gt($column, 0)->remove();
            }
            $from = $this->now - 90000;
            for ($i = 0; $i < 101; ++$i) {
                $this->outage($from + 600 * $i, $from + 600 * $i + 60, $this->pay, null, $alone);
            }
            $expected = array_slice(array_reverse(array_map(static fn (int $i): int => $from + 600 * $i, range(0, 100))), 0, 100);
            $began = fn (): array => array_map(static fn (array $n): int => strtotime($n['started_at']), $this->sees()['past']);
            $this->assertSame($expected, $began());
            $issue = $this->outage($this->now - 60, null, $this->pay, null, $alone);
            if (!$alone) {
                $this->outage($this->now - 120, $this->now - 90, $this->shop, $issue); // one of its outages is over, it is not
            }
            $this->assertSame([1, $expected], [count($this->sees()['open']), $began()], $alone ? 'without issues' : 'with issues');
        }
        // A site that is not here made this one begin long ago. Here it is the latest of all.
        $issue = $this->outage($from - 86400, $this->now - 30, $hidden);
        $this->outage($this->now - 50, $this->now - 30, $this->pay, $issue);
        $this->assertSame([$this->now - 50, ...array_slice($expected, 0, 99)], $began());
        $this->container['db']->table('lookout_issues')->eq('id', $issue)->update(['shown' => 1, 'title' => 'Told']);
        $this->container['db']->table('lookout_issue_monitors')->insert(['issue_id' => $issue, 'monitor_id' => $this->pay]);
        $this->assertSame(['Told', $this->now - 50], [$this->sees()['past'][0]['title'], $began()[0]]);
        $this->assertCount(100, $began());
    }

    public function testACardThatMovedToAnotherProjectIsNotTouchedAnyMore(): void
    {
        $this->allow();
        $id = $this->issues('create', $this->project, 'outage', 'Payments are slow', [$this->pay], 'looking', 'x', null, true);
        $card = $id['task_id'];
        $secret = $this->report(['service' => $this->service('Shop')['key'], 'what' => 'Broken.']);
        $told = (int) $this->rows('reports')[0]['task_id'];
        $private = $this->project('Private');
        $move = fn (int $task) => $this->container['taskProjectMoveModel']->moveToProject($task, $private, $this->container['swimlaneModel']->getFirstActiveSwimlaneId($private), $this->container['columnModel']->getFirstColumnId($private));
        // As if the news of the move had not come yet.
        $this->container['db']->table('tasks')->in('id', [$card, $told])->update(['project_id' => $private]);
        $this->container['taskStatusModel']->close($told);
        $this->assertSame('received', $this->receipt($secret)['state'], 'what happens to it there is not told here');
        $this->report(['service' => $this->service('Checkout')['key'], 'what' => 'Paying fails.']);
        $this->container['lookoutPageActions']->link(1, $id['id']);
        $this->container['lookoutPageActions']->link(2, $id['id']);
        $this->assertStringNotContainsString('Open the issue', $this->container['taskFinderModel']->getById($told)['description']);

        $this->container['db']->table('tasks')->in('id', [$card, $told])->update(['project_id' => $this->project]);
        $move($card);
        $move($told);
        $this->assertSame([null, null], [$this->rows('issues')[0]['task_id'], $this->rows('reports')[0]['task_id']]);
        $this->assertNotNull($this->rows('reports')[1]['task_id'], 'the others keep theirs');
    }

    public function testACardThatMovesTheMomentItIsMadeIsNotKept(): void
    {
        $this->allow();
        $private = $this->project('Private');
        // As an automatic action would.
        $this->container['dispatcher']->addListener(TaskModel::EVENT_CREATE, function ($event) use ($private): void {
            $this->container['taskProjectMoveModel']->moveToProject($event['task_id'], $private, $this->container['swimlaneModel']->getFirstActiveSwimlaneId($private), $this->container['columnModel']->getFirstColumnId($private));
        });
        $this->down('pay.internal.example');
        $this->issues('create', $this->project, 'outage', 'Payments are slow', [$this->pay], 'looking', 'x', null, true);
        $this->report(['service' => $this->service('Checkout')['key'], 'what' => 'Paying fails.']);
        $tasks = $this->container['db']->table('tasks')->findAll();
        $this->assertCount(3, $tasks);
        $this->assertSame([$private], array_values(array_unique(array_map(intval(...), array_column($tasks, 'project_id')))));
        foreach (['incidents', 'issues', 'reports'] as $table) {
            $this->assertSame([null], array_values(array_unique(array_column($this->rows($table), 'task_id'))), $table);
        }
        $this->assertStringNotContainsString('Checkout: ', implode(' ', array_column($tasks, 'title')));
    }

    /** A site that is not here fails, and two minutes later one that is. @return array{int, int, int} the hidden site and when each began */
    private function together(): array
    {
        $hidden = $this->site($this->project, 'hidden.example | CANARY hidden');
        $this->down('hidden.example');
        $this->now += 60;
        $this->down('pay.internal.example');
        $this->assertCount(1, $this->rows('issues'));
        $began = array_map(intval(...), array_column($this->rows('incidents'), 'started_at', 'monitor_id'));
        $this->assertGreaterThan($began[$hidden], $began[$this->pay]);

        return [$hidden, $began[$hidden], $began[$this->pay]];
    }

    public function testWhenItBeganStaysTrueAfterOldOutagesAreForgotten(): void
    {
        [, , $began] = $this->together();
        $this->issues('write', 1, 'fixing', 'We are on it.', null, true, 'Checkout fails');
        $this->net = [];
        $this->sweep();
        $old = $this->outage($this->now - 60, $this->now, $this->pay);
        $times = fn (string $part): array => array_column($this->sees()[$part], 'started_at');
        $this->assertSame([Take::iso($began)], $times('open'));
        $this->container['lookoutSettings']->saveLimits(['keep_days' => 90]);
        $this->container['memoryCache']->flush();
        $this->now += 91 * 86400;
        $this->container['lookoutHistory']->roll($this->now, $this->now + 55);
        $this->assertSame([], $this->container['lookoutIssues']->incidents($old), 'an outage nobody wrote about is forgotten');
        $this->assertSame([Take::iso($began)], $times('open'));
        $this->issues('write', 1, 'over', 'It works.');
        $this->assertSame([Take::iso($began)], $times('past'));
    }

    public function testNoTimeOfASiteThatIsNotHereIsEverTold(): void
    {
        [$hidden] = $this->together();
        $this->net = ['hidden.example' => ['error' => 'http', 'status' => 502]];
        $this->sweep();
        $worked = max(array_map(intval(...), array_column($this->rows('incidents'), 'ended_at')));
        $this->now += 600;
        $this->net = [];
        $this->sweep();
        $this->assertSame('over', $this->rows('issues')[0]['stage']);
        $this->now += 3600;
        $told = $this->now;
        $this->issues('show', 1, true, 'Short trouble');
        $past = fn (): array => array_intersect_key($this->sees()['past'][0], ['started_at' => 1, 'ended_at' => 1, 'someone_since' => 1]);
        $this->assertSame(Take::iso($worked), $past()['ended_at'], 'it worked again here before the other one did');

        $this->issues('edit', 1, ['monitor_ids' => [$this->shop]]);
        $this->container['lookoutMonitors']->remove($this->container['lookoutMonitors']->find($this->pay), 1, $this->now);
        $this->assertCount(1, $this->rows('incidents'), 'the other site\'s');
        // Nothing is left that this page may tell but when somebody told it.
        $only = ['started_at' => Take::iso($told), 'ended_at' => Take::iso($told), 'someone_since' => null];
        $this->assertEquals($only, $past());
        $this->container['lookoutMonitors']->remove($this->container['lookoutMonitors']->find($hidden), 1, $this->now);
        $this->assertSame([], $this->rows('incidents'));
        $this->assertEquals($only, $past());
        $this->issues('edit', 1, ['monitor_ids' => []]);
        $this->assertEquals($only, $past());
    }

    public function testADraftIsNeverWhatAReportIsAbout(): void
    {
        $this->allow();
        $this->site($this->project, 'hidden.example | CANARY hidden');
        $this->porch->agents = 'draft';
        $this->container['lookoutAccess']->via('mcp');
        $this->down('hidden.example');
        $this->issues('edit', 1, ['monitor_ids' => [$this->pay]]);
        $secret = $this->report(['service' => $this->service('Checkout')['key'], 'what' => 'Paying fails.']);
        $this->assertSame([null, 'received'], [$this->rows('reports')[0]['issue_id'], $this->receipt($secret)['state']]);

        $this->container['lookoutAccess']->via('page');
        $this->now += 600;
        $this->down('pay.internal.example');
        $mine = (int) $this->container['lookoutIssues']->ofIncident(2)['id'];
        $this->assertSame('linked', $this->receipt($this->report(['service' => $this->service('Checkout')['key'], 'what' => 'Still failing.']))['state'], 'what the page says itself is no secret');
        $this->issues('show', $mine, false);
        $this->assertSame('received', $this->receipt($this->report(['service' => $this->service('Checkout')['key'], 'what' => 'And still.']))['state'], 'taken off the page');
    }

    public function testReportsAreCountedInTheDatabaseAndNotKeptForever(): void
    {
        $this->allow();
        $id = $this->issues('create', $this->project, 'outage', 'Payments are slow', [$this->pay], 'looking', 'x', null, true)['id'];
        $add = fn (int $at, ?int $issue, int $page = 1, ?int $monitor = null): int => (int) $this->container['db']->table('lookout_reports')->persist(['project_id' => $this->project, 'page_id' => $page, 'monitor_id' => $monitor ?? $this->pay, 'secret_hash' => bin2hex(random_bytes(32)), 'at' => $at, 'state' => 'received', 'issue_id' => $issue]);
        $hidden = $this->site($this->project, 'hidden.example');
        $add($this->now - 5000, $id, 2);
        $add($this->now - 5000, $id, 1, $hidden);
        $this->assertNull($this->sees()['open'][0]['told_first'], 'told on another page, or about a site that is not here');
        $add($this->now - 600, $id);
        $this->assertSame(['minutes' => null], $this->sees()['open'][0]['told_first']);
        $memory = function (): int {
            $this->container['db']->getStatementHandler();
            memory_reset_peak_usage();
            $from = memory_get_usage();
            $this->sees();

            return memory_get_peak_usage() - $from;
        };
        $memory();
        $few = $memory();
        $this->container['db']->startTransaction();
        for ($i = 0; $i < 3000; ++$i) {
            $add($this->now, $id);
        }
        $this->container['db']->closeTransaction();
        $this->assertLessThan($few + 200000, $memory());

        $old = $add($this->now - 500 * 86400, null);
        $this->now += 86400;
        $this->sweep();
        $this->assertNull($this->container['lookoutReports']->find($old));
        $this->assertCount(3003, $this->rows('reports'));
    }

    public function testAskingForNothingCostsNothing(): void
    {
        $this->allow();
        for ($i = 0; $i < 30; ++$i) {
            $this->issues('create', $this->project, 'outage', 'Trouble ' . $i, [$this->pay], 'looking', 'x', null, true);
            $this->site($this->project, "s$i.example");
        }
        $this->container['lookoutPageActions']->update(1, ['services' => array_map(static fn (array $m): array => ['monitor_id' => (int) $m['id'], 'name' => 'S' . $m['id']], $this->container['lookoutMonitors']->forProject($this->project))]);
        $cost = function (string $path, array $post = []): int {
            $db = $this->container['db'];
            $before = $db->getStatementHandler()->getNbQueries();
            $this->asks($path, $post, $post === [] ? 'GET' : 'POST');

            return $db->getStatementHandler()->getNbQueries() - $before;
        };
        $this->assertLessThanOrEqual(2, $cost('/n/abcdefgh'));
        $this->assertSame(0, $cost('/n/not-a-key'));
        foreach (['/report' => [], '/n/' . $this->sees()['open'][0]['key'] => [], '/r/' . str_repeat('a', 22) => []] as $path => $post) {
            $this->assertLessThan(20, $cost($path, $post), $path);
        }
        $this->assertLessThan(20, $cost('/report', ['service' => 'nope', 'what' => '']), 'a form that is wrong');
    }
}
