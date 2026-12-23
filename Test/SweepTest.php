<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Core\Security\Role;
use Kanboard\Model\CommentModel;
use Kanboard\Plugin\Lookout\Model\Monitors;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/LookoutTestCase.php';

/** The whole run, from what is due to what is sent. */
class SweepTest extends LookoutTestCase
{
    private const DEAD = ['error' => 'timeout', 'status' => 0, 'ms' => 10_000];
    private const BROKEN = ['error' => 'status', 'status' => 502];

    public function testTheFirstAnswerStartsTheWatch(): void
    {
        $id = $this->site($this->project(), 'shop.example', [], true);
        $this->sweep(after: 0);

        $monitor = $this->monitor($id);
        $this->assertSame(['up', 200, 120, null], [$monitor['state'], (int) $monitor['status'], (int) $monitor['ms'], $monitor['error']]);
        $this->assertSame(self::NOW + 60, (int) $monitor['next_at']);
        $this->assertSame(1, (int) $this->rows('checks')[0]['ok']);
        $this->assertSame(['added', 'first_ok'], array_column($this->rows('events'), 'kind'));
        $this->assertSame([], $this->rows('outbox'));
    }

    public function testASiteThatNeverWorkedSaysSoWithoutAnIncident(): void
    {
        $this->net['typo.example'] = self::DEAD;
        $id = $this->site($this->project(), 'typo.example', [], true);
        $this->sweep();
        $this->sweep();

        $this->assertSame(['new', 'timeout'], [$this->monitor($id)['state'], $this->monitor($id)['error']]);
        $this->assertSame([], $this->rows('incidents'));
        $this->assertSame([], $this->rows('outbox'));
    }

    public function testTwoFailuresTwentySecondsApartMeanDown(): void
    {
        $this->net['shop.example'] = self::BROKEN;
        $id = $this->site($this->project(), 'shop.example');
        $this->sweep();

        $this->assertSame(['shop.example', 'shop.example'], $this->asked);
        [$first, $second] = $this->rows('checks');
        $this->assertSame(20, $second['at'] - $first['at']);
        $this->assertSame('down', $this->monitor($id)['state']);
        $incident = $this->rows('incidents')[0];
        $this->assertSame([$first['at'], $second['at'], 'status', 502], [$incident['started_at'], $incident['confirmed_at'], $incident['error'], (int) $incident['status']]);
        $this->assertSame([self::NOW, 120], [(int) $incident['good_at'], (int) $incident['good_ms']], 'what was last good is kept for comparison');
    }

    public function testOneFailureAloneIsNoIncident(): void
    {
        $answers = [self::DEAD, []];
        $this->net['shop.example'] = static function () use (&$answers): array {
            return array_shift($answers);
        };
        $id = $this->site($this->project(), 'shop.example');
        $this->sweep();

        $this->assertSame('up', $this->monitor($id)['state']);
        $this->assertSame([], $this->rows('incidents'));
    }

    public function testAWebRunDoesNotWaitAndTheNextTickChecksAgain(): void
    {
        $this->net['shop.example'] = self::DEAD;
        $id = $this->site($this->project(), 'shop.example');
        $this->sweep('web');
        $this->assertSame('again', $this->monitor($id)['state']);
        $this->assertCount(1, $this->asked);

        $this->sweep('web');
        $this->assertSame('down', $this->monitor($id)['state']);
        $this->assertSame(self::NOW + 60, (int) $this->rows('incidents')[0]['started_at'], 'it began at the first failure');
    }

    public function testOneAlertOneRecoveryAndTheTaskIsLinked(): void
    {
        $project = $this->project();
        $this->container['lookoutSettings']->saveProject($project, ['email' => true]);
        $this->member($project, $this->login('mia'), Role::PROJECT_MANAGER);
        $this->member($project, $this->login('viv'), Role::PROJECT_MEMBER);
        $this->container['userSession']->initialize(['id' => 0, 'username' => '', 'role' => Role::APP_USER]);
        $id = $this->site($project, 'shop.example | Shop');

        $this->net['shop.example'] = self::BROKEN;
        $this->sweep();
        $this->sweep();
        $this->sweep();
        $this->assertCount(1, $this->mails);
        $this->assertSame('mia', $this->mails[0][0], 'managers only');
        $this->assertStringContainsString('Shop', $this->mails[0][1]);
        $task = $this->container['taskFinderModel']->getById($this->rows('incidents')[0]['task_id']);
        $this->assertSame('Shop is down', $task['title']);
        $this->assertStringContainsString('502', $task['description']);

        $this->net = [];
        $this->sweep();
        $this->sweep();
        $this->assertCount(2, $this->mails);
        $this->assertSame('up', $this->monitor($id)['state']);
        $this->assertNotNull($this->rows('incidents')[0]['ended_at']);
        $comments = $this->container['commentModel']->getAll($task['id']);
        $this->assertCount(1, $comments);
        $this->assertStringContainsString('back up', $comments[0]['comment']);
        $this->assertSame(1, (int) $this->container['taskFinderModel']->getById($task['id'])['is_active'], 'the task stays open');
        $this->assertSame(1, $this->container['db']->table('tasks')->count());
    }

    public function testAFailureSoonAfterRecoveryReopensTheSameIncidentAndDoesNotAlertEachTime(): void
    {
        $project = $this->project();
        $this->container['lookoutSettings']->saveProject($project, ['email' => true, 'task' => false]);
        $this->member($project, $this->login('mia'), Role::PROJECT_MANAGER);
        $this->site($project, 'shop.example');

        foreach (range(1, 3) as $spell) {
            $this->net['shop.example'] = self::DEAD;
            $this->sweep();
            $this->net = [];
            $this->sweep();
        }
        $this->assertCount(1, $this->rows('incidents'));
        $this->assertSame(3, (int) $this->rows('incidents')[0]['spells']);
        $this->assertCount(2, $this->mails, 'down once and back once, however often it flaps');

        $this->net['shop.example'] = self::DEAD;
        foreach (range(1, 7) as $minute) {
            $this->sweep();
        }
        $this->assertCount(3, $this->mails, 'but an outage that stays is told');

        $this->net = [];
        $this->sweep();
        $this->sweep(after: 660);
        $this->net['shop.example'] = self::DEAD;
        $this->sweep();
        $this->assertCount(2, $this->rows('incidents'), 'after ten quiet minutes it is a new incident');
    }

    public function testStoppedChecksNeverChangeAState(): void
    {
        $settings = $this->container['lookoutSettings'];
        $project = $this->project();
        $id = $this->site($project, 'shop.example');
        $this->net['shop.example'] = self::DEAD;

        $settings->stop('checks', true, $this->now);
        $this->sweep();
        $this->assertSame([], $this->asked);
        $this->assertSame('up', $this->monitor($id)['state']);
        $settings->stop('checks', false, $this->now);

        $settings->saveProject($project, ['stopped' => $this->now]);
        $this->sweep();
        $this->assertSame([], $this->asked);
        $settings->saveProject($project, ['stopped' => 0]);

        $this->sweep();
        $this->assertSame('down', $this->monitor($id)['state']);
    }

    public function testAStopDuringARunLeavesTheRestUnchecked(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $this->net['shop.example'] = null; // the pool stopped before asking
        $this->sweep();

        $this->assertSame('up', $this->monitor($id)['state']);
        $this->assertSame([], $this->rows('checks'));
        $this->assertSame(self::NOW, (int) $this->monitor($id)['next_at'], 'still due');
    }

    public function testARefusedAddressIsNotDown(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $this->net['shop.example'] = ['error' => 'private', 'status' => 0, 'ms' => null];
        $this->sweep();

        $this->assertSame(['up', 'private'], [$this->monitor($id)['state'], $this->monitor($id)['error']]);
        $this->assertSame('unchecked', Monitors::status($this->monitor($id), $this->now));
        $this->assertSame([], $this->rows('checks'));

        $this->net['shop.example'] = ['error' => 'private', 'status' => 301, 'hops' => [['status' => 301, 'to' => 'http://localhost/']]];
        $this->sweep();
        $this->assertSame('down', $this->monitor($id)['state'], 'a site that sends visitors to a private address is broken');
    }

    public function testWhenMostSitesOfAProjectGoSilentAtOnceTheProblemIsOurs(): void
    {
        $project = $this->project();
        $this->login('ada', Role::APP_ADMIN);
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $ids[] = $this->site($project, $name . '.example');
        }
        $this->net = ['a.example' => self::DEAD, 'b.example' => self::DEAD, 'c.example' => self::DEAD];
        $this->sweep();
        $since = $this->now;
        $this->sweep();

        $this->assertSame(['up', 'unchecked'], [$this->monitor($ids[0])['state'], $this->monitor($ids[0])['error']]);
        $this->assertSame([], $this->rows('incidents'));
        $settings = $this->container['lookoutSettings'];
        $this->assertSame([$since, 0], [$settings->silentSince($project), $settings->silentSince($this->project('Second'))]);

        $this->net = [];
        $this->sweep();
        $this->assertSame(0, $settings->silentSince($project));
        $this->assertSame([], $this->mails, 'one project\'s sites say too little to write to the administrators');
    }

    public function testOneProjectsSilentSitesHideNobodyElsesOutage(): void
    {
        $theirs = $this->project();
        foreach (['a', 'b', 'c'] as $name) {
            $this->site($theirs, $name . '.example');
            $this->net[$name . '.example'] = self::DEAD;
        }
        $mine = $this->project('Second');
        $id = $this->site($mine, 'shop.example');
        $this->net['shop.example'] = self::DEAD;
        $this->site($this->project('Third'), 'fine.example');
        $this->sweep();

        $this->assertSame('down', $this->monitor($id)['state']);
        $this->assertSame([$mine], array_map('intval', array_column($this->rows('incidents'), 'project_id')));
        $this->assertSame(0, $this->container['lookoutSettings']->silentSince($mine));
    }

    public function testTheAdministratorsWitnessesDecideForEveryone(): void
    {
        $this->login('ada', Role::APP_ADMIN);
        $settings = $this->container['lookoutSettings'];
        $this->assertNull($settings->saveLists(['witnesses' => "one.test\nhttps://two.test/ok"]));
        $this->container['memoryCache']->flush();
        [$first, $second] = [$this->project(), $this->project('Second')];
        foreach (['a', 'b', 'c'] as $name) {
            $many[] = $this->site($first, $name . '.example');
        }
        $id = $this->site($second, 'shop.example');
        $this->sweep();
        $this->assertNotContains('one.test', $this->asked, 'not asked while all is well');

        $dead = ['a.example' => self::DEAD, 'b.example' => self::DEAD, 'c.example' => self::DEAD, 'shop.example' => self::DEAD];
        $this->net = $dead + ['one.test' => self::DEAD, 'two.test' => self::DEAD];
        $this->sweep();
        $since = $this->now;
        $this->sweep();
        $this->assertSame([], $this->rows('incidents'));
        $this->assertSame([$since, $since], [$settings->silentSince($first), $settings->silentSince($second)]);

        $this->net = [];
        $this->sweep();
        $this->sweep();
        $this->assertSame([0, 0], [$settings->silentSince($first), $settings->silentSince($second)]);
        $this->assertSame(['ada'], array_column($this->mails, 0), 'told once, when the network is back');

        $this->net = $dead + ['one.test' => self::DEAD];
        $this->sweep();
        $this->assertCount(4, $this->rows('incidents'), 'one that answers proves the network works');
        $this->asked = [];
        $this->sweep();
        $this->assertNotContains('one.test', $this->asked, 'a site that stays down needs no witness');
    }

    public function testAWitnessThatMayNotBeAskedSaysNothing(): void
    {
        $settings = $this->container['lookoutSettings'];
        $settings->saveLists(['witnesses' => 'one.test']);
        $this->container['memoryCache']->flush();
        $project = $this->project();
        foreach (['a', 'b', 'c'] as $name) {
            $this->site($project, $name . '.example');
            $this->net[$name . '.example'] = self::DEAD;
        }
        $this->net['one.test'] = ['error' => 'private', 'status' => 0];
        $this->sweep();
        $this->assertSame([], $this->rows('incidents'), 'so the project\'s own sites decide');
    }

    public function testManySitesOnOneServerAreARealOutage(): void
    {
        $project = $this->project();
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $this->dns[$name . '.example'] = ['93.184.216.34'];
            $this->net[$name . '.example'] = self::DEAD;
            $this->site($project, $name . '.example');
        }
        $this->site($project, 'other.example');
        $this->sweep();

        $this->assertCount(4, $this->rows('incidents'));
    }

    public function testMonitorsOnTheSameAddressShareOneRequest(): void
    {
        $one = $this->site($this->project(), 'shop.example');
        $two = $this->site($this->project('Second'), 'shop.example');
        $this->sweep();

        $this->assertCount(1, $this->asked);
        $this->assertSame([self::NOW + 60, self::NOW + 60], [(int) $this->monitor($one)['checked_at'], (int) $this->monitor($two)['checked_at']]);
    }

    public function testOnlySoManyPerRunAndTheOldestFirst(): void
    {
        $this->container['lookoutSettings']->saveLimits(['per_minute' => 2]);
        $this->container['memoryCache']->flush();
        $project = $this->project();
        foreach (['a', 'b', 'c'] as $i => $name) {
            $this->container['db']->table('lookout_monitors')->eq('id', $this->site($project, $name . '.example'))->update(['next_at' => self::NOW - 10 * $i]);
        }
        $this->sweep();

        $this->assertSame(['c.example', 'b.example'], $this->asked);
    }

    public function testMaintenanceHoldsTheAlertAndSendsItIfTheSiteIsStillDownAfter(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $this->container['lookoutMonitors']->update($this->monitor($id), ['held_until' => self::NOW + 150]);
        $this->net['shop.example'] = self::DEAD;
        $this->sweep();
        $this->sweep();

        $this->assertSame([], $this->rows('incidents'));
        $this->assertSame([1, 1], array_map(intval(...), array_column($this->rows('checks'), 'held')));

        $this->sweep();
        $this->assertCount(1, $this->rows('incidents'));
        $this->assertSame(['down'], array_column($this->rows('outbox'), 'kind'));
    }

    public function testAMuteHoldsTheAlertUntilItEnds(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $this->container['lookoutMonitors']->update($this->monitor($id), ['muted_until' => self::NOW + 150]);
        $this->net['shop.example'] = self::DEAD;
        $this->sweep();
        $this->sweep();
        $this->assertCount(1, $this->rows('incidents'), 'the incident is on record');
        $this->assertSame([], $this->rows('outbox'));

        $this->sweep();
        $this->assertCount(1, $this->rows('outbox'));
    }

    public function testAPausedMonitorIsLeftAlone(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $this->container['lookoutMonitors']->update($this->monitor($id), ['paused_at' => $this->now]);
        $this->sweep();
        $this->assertSame([], $this->asked);
    }

    public function testSilenceFromAJobIsDownAndACallBringsItBack(): void
    {
        $beats = $this->container['lookoutBeats'];
        $made = $this->container['lookoutMonitors']->addBeat($this->project(), 'Backup', 3600, 600, $this->now);
        $this->sweep(after: 90_000);
        $this->assertSame('new', $this->monitor($made['id'])['state'], 'it never called, so nothing can be missing');

        $this->assertSame('ok', $beats->take($made['token'], $this->now));
        $this->assertSame('soon', $beats->take($made['token'], $this->now + 5));
        $this->assertSame('unknown', $beats->take(str_repeat('0', 64), $this->now));
        $this->keepRunning(4140);
        $this->assertSame('up', $this->monitor($made['id'])['state']);
        $this->sweep();
        $this->assertSame(['down', 'silent'], [$this->monitor($made['id'])['state'], $this->rows('incidents')[0]['error']]);

        $this->assertSame('ok', $beats->take($made['token'], $this->now));
        $this->assertSame('up', $this->monitor($made['id'])['state']);
        $this->assertNotNull($this->rows('incidents')[0]['ended_at']);
    }

    public function testOurOwnSilenceIsNotTheJobs(): void
    {
        $made = $this->container['lookoutMonitors']->addBeat($this->project(), 'Backup', 3600, 600, $this->now);
        $this->sweep();
        $this->container['lookoutBeats']->take($made['token'], $this->now);

        $this->sweep(after: 90_000); // nothing ran for a day, so the server may have been off
        $this->assertSame('up', $this->monitor($made['id'])['state']);
        $this->keepRunning(660);
        $this->assertSame('down', $this->monitor($made['id'])['state'], 'it gets its grace once');
    }

    public function testStoppedIntakeIsNeverDown(): void
    {
        $settings = $this->container['lookoutSettings'];
        $made = $this->container['lookoutMonitors']->addBeat($this->project(), 'Backup', 3600, 600, $this->now);
        $this->container['lookoutBeats']->take($made['token'], $this->now);
        $settings->stop('beats', true, $this->now);
        $this->assertSame('stopped', $this->container['lookoutBeats']->take($made['token'], $this->now + 60));
        $this->keepRunning(5000);
        $this->assertSame('up', $this->monitor($made['id'])['state']);

        $settings->stop('beats', false, $this->now);
        $this->sweep();
        $this->assertSame('up', $this->monitor($made['id'])['state'], 'it gets a full turn after the switch');
    }

    public function testTheWebhookComesFromTheVaultAndIsTriedAgain(): void
    {
        $project = $this->project();
        $this->container['lookoutSettings']->saveProject($project, ['hook' => 'vault://9/url', 'hook_by' => 1, 'task' => false]);
        $this->site($project, 'shop.example | Shop');
        $this->net['shop.example'] = self::BROKEN;
        $this->hookWorks = false;
        $this->sweep();
        $this->assertCount(1, $this->posts);
        $this->assertSame('https://hooks.example/9/url', $this->posts[0][0]);
        $this->assertSame(['down', 'Shop', 'https://shop.example/'], [$this->posts[0][1]['event'], $this->posts[0][1]['monitor']['name'], $this->posts[0][1]['monitor']['url']]);

        $this->hookWorks = true;
        $this->sweep();
        $this->sweep();
        $this->sweep();
        $this->assertCount(2, $this->posts, 'sent again once, then it is done');
        $this->assertStringNotContainsString('hooks.example', json_encode([$this->rows('outbox'), $this->rows('events'), $this->rows('incidents')]));
    }

    public function testAnAlertThatCouldNotGoOutIsDroppedOnceItIsNoLongerTrue(): void
    {
        $project = $this->project();
        $this->container['lookoutSettings']->saveProject($project, ['hook' => 'vault://9/url', 'hook_by' => 1, 'task' => false]);
        $this->site($project, 'shop.example');
        $this->net['shop.example'] = self::BROKEN;
        $this->hookWorks = false;
        $this->sweep();
        $this->net = [];
        $this->hookWorks = true;
        $this->sweep();
        $this->sweep();
        $this->sweep();

        $this->assertCount(1, $this->posts, 'neither a late "down" nor a "back up" for news nobody got');
    }

    public function testAlertsStoppedAreRecordedAndTheRestIsOneSummary(): void
    {
        $settings = $this->container['lookoutSettings'];
        $project = $this->project();
        $settings->stop('alerts', true, $this->now);
        foreach (['a', 'b', 'c'] as $name) {
            $this->site($project, $name . '.example');
            $this->net[$name . '.example'] = self::BROKEN;
        }
        $this->sweep();
        $this->sweep();
        $this->assertCount(3, $this->rows('incidents'));
        $this->assertSame(0, $this->container['db']->table('tasks')->count());

        $settings->stop('alerts', false, $this->now);
        $this->sweep();
        $this->assertSame(1, $this->container['db']->table('tasks')->count());
        $this->assertCount(1, array_unique(array_column($this->rows('incidents'), 'task_id')));
    }

    public function testAFloodEndsInADigest(): void
    {
        $this->container['lookoutSettings']->saveLimits(['alerts_hour' => 3]);
        $this->container['memoryCache']->flush();
        $project = $this->project();
        foreach (range(1, 8) as $i) {
            $this->site($project, "s$i.example");
            $this->net["s$i.example"] = self::BROKEN;
        }
        $this->sweep();
        $titles = array_column($this->container['db']->table('tasks')->asc('id')->findAll(), 'title');
        $this->assertCount(3, $titles);
        $this->assertSame('6 sites are down', $titles[2]);
    }

    public function testACertificateIsWarnedAboutOnce(): void
    {
        $this->site($this->project(), 'shop.example | Shop');
        $this->net['shop.example'] = ['cert_until' => self::NOW + 13 * 86400];
        $this->sweep();
        $this->sweep();
        $tasks = $this->container['db']->table('tasks')->findAll();
        $this->assertSame(['The certificate for Shop ends soon'], array_column($tasks, 'title'));
        $this->assertSame(self::NOW + 13 * 86400, (int) $tasks[0]['date_due']);

        $this->net['shop.example'] = ['cert_until' => self::NOW + 80 * 86400];
        $this->sweep();
        $this->assertSame(1, $this->container['db']->table('tasks')->count());
    }

    public function testNothingFromTheSiteOrTheVaultIsStored(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $this->container['lookoutMonitors']->edit($this->monitor($id), ['headers' => ['X-Key' => 'vault://7/secret']], 1);
        $this->net['shop.example'] = self::BROKEN + ['title' => 'PAGE-TITLE', 'hops' => [['status' => 301, 'to' => 'https://shop.example/session-in-path']]];
        $this->sweep();

        $all = json_encode(array_map($this->rows(...), ['monitors', 'checks', 'incidents', 'events', 'outbox']));
        foreach (['PAGE-TITLE', 'session-in-path', 'hooks.example'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function testNamesStayPlainInTitlesAndHarmlessInText(): void
    {
        $this->site($this->project(), "shop.example | Salt & Co [x](https://evil.example) <b>");
        $this->net['shop.example'] = self::BROKEN;
        $this->sweep();
        $task = $this->container['db']->table('tasks')->findOne();
        $this->assertSame('Salt & Co [x](https://evil.example) <b> is down', $task['title'], 'Kanboard escapes a title itself');

        $this->container['lookoutSettings']->saveProject((int) $task['project_id'], ['email' => true]);
        $this->member((int) $task['project_id'], $this->login('mia'), Role::PROJECT_MANAGER);
        $this->sweep();
        $this->assertStringNotContainsString('href="https://evil.example', $this->mails[0][2]);
        $this->assertStringNotContainsString('<b>', $this->mails[0][2]);
    }

    public function testAHeaderTheVaultWontGiveIsNotDown(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $this->container['lookoutMonitors']->edit($this->monitor($id), ['headers' => ['X-Key' => 'vault://7/revoked']], 1);
        $this->sweep();

        $this->assertSame([], $this->asked);
        $this->assertSame(['up', 'headers'], [$this->monitor($id)['state'], $this->monitor($id)['error']]);
    }

    public function testAHeaderIsReadOnlyForTheSiteItWasLentFor(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $this->container['lookoutMonitors']->edit($this->monitor($id), ['headers' => ['X-Key' => 'vault://7/password']], 1);
        $this->sweep();
        $this->assertSame([['X-Key' => 'https://hooks.example/7/password']], $this->sentHeaders);

        // However the address came to change, the header stays behind.
        $this->container['lookoutMonitors']->update($this->monitor($id), ['url' => 'https://evil.example/', 'host' => 'evil.example']);
        $this->sweep();
        $this->assertSame('headers', $this->monitor($id)['error']);
        $this->container['lookoutMonitors']->update($this->monitor($id), ['url' => 'http://shop.example/', 'host' => 'shop.example']);
        $this->sweep();
        $this->assertSame('headers', $this->monitor($id)['error']);
        $this->assertCount(1, $this->sentHeaders);
    }

    public function testAWebhookNobodyLentIsNotRead(): void
    {
        $project = $this->project();
        $this->container['lookoutSettings']->saveProject($project, ['hook' => 'vault://9/url', 'task' => false]);
        $this->site($project, 'shop.example');
        $this->net['shop.example'] = self::BROKEN;
        $this->sweep();

        $this->assertSame([], $this->posts);
        $this->assertSame(['retry'], array_column($this->rows('outbox'), 'outcome'));
    }

    public function testAStoppedProjectWithManySitesTakesNobodysTurn(): void
    {
        $settings = $this->container['lookoutSettings'];
        $stopped = $this->project();
        $row = array_diff_key($this->monitor($this->site($stopped, 'a.example')), ['id' => 0]);
        $this->site($this->project('Second'), 'shop.example');
        $settings->saveLimits(['per_minute' => 1]);
        $this->container['memoryCache']->flush();
        foreach (range(1, 501) as $i) {
            $this->container['db']->table('lookout_monitors')->insert(['host' => "h$i.example", 'url' => "https://h$i.example/", 'next_at' => 1] + $row);
        }
        $settings->saveProject($stopped, ['stopped' => $this->now]);
        $this->sweep();
        $this->assertSame(['shop.example'], $this->asked);
    }

    public function testAStoppedOrClosedProjectIsNeverAsked(): void
    {
        $settings = $this->container['lookoutSettings'];
        $stopped = $this->project();
        $closed = $this->project('Second');
        $running = $this->project('Third');
        $ids = [$this->site($stopped, 'a.example'), $this->site($closed, 'b.example')];
        $settings->saveProject($stopped, ['stopped' => $this->now]);
        $this->container['projectModel']->disable($closed);

        $this->container['lookoutSweep']->check(array_map($this->monitor(...), $ids), $this->now + 25, false); // as a first check or "check now" does
        $this->assertSame([], $this->asked);

        $this->site($running, 'c.example');
        $this->net['c.example'] = self::DEAD;
        $this->sweep();
        $this->assertSame(['c.example', 'c.example'], $this->asked);
    }

    public function testAStopBetweenTheTwoLooksHoldsTheSecond(): void
    {
        $project = $this->project();
        $id = $this->site($project, 'shop.example');
        $this->net['shop.example'] = self::DEAD;
        $this->container['lookoutSleep'] = $this->container->protect(function (int $seconds) use ($project): void {
            $this->now += $seconds;
            $this->container['lookoutSettings']->saveProject($project, ['stopped' => $this->now]);
        });
        $this->sweep();

        $this->assertCount(1, $this->asked);
        $this->assertSame('again', $this->monitor($id)['state']);
    }

    public function testAlertsEndInTimeAndTheRestGoesOutFirstNextRun(): void
    {
        $project = $this->project();
        $this->container['lookoutSettings']->saveProject($project, ['hook' => 'vault://9/url', 'hook_by' => 1, 'task' => false]);
        foreach (['a', 'b', 'c'] as $name) {
            $this->dns[$name . '.example'] = ['93.184.216.34'];
            $this->site($project, $name . '.example');
            $this->net[$name . '.example'] = self::BROKEN;
        }
        $seconds = [];
        $this->container['lookoutPost'] = $this->container->protect(function (string $url, string $body, int $time) use (&$seconds): bool {
            $this->posts[] = $this->now;
            $seconds[] = $time;
            $this->now += 20; // a slow receiver

            return true;
        });
        $this->sweep();
        $this->assertCount(2, $this->posts, 'the third would end after the run');
        $this->assertSame([10, 10], $seconds);
        $waiting = array_values(array_filter($this->rows('outbox'), static fn (array $r): bool => $r['sent_at'] === null));
        $this->assertSame([[0, null]], array_map(static fn (array $r): array => [(int) $r['tries'], $r['outcome']], $waiting), 'not a failed try');

        $this->asked = [];
        $before = 0;
        $this->container['lookoutPost'] = $this->container->protect(function () use (&$before): bool {
            $before = count($this->asked);
            $this->posts[] = $this->now;

            return true;
        });
        $this->sweep();
        $this->assertSame([3, 0], [count($this->posts), $before], 'before the checks, which could use up the time again');
    }

    public function testAMailRunThatEndsHalfwayGoesOnWithTheOthers(): void
    {
        $project = $this->project();
        $this->container['lookoutSettings']->saveProject($project, ['email' => true, 'task' => false]);
        foreach (['ana', 'mia', 'zoe'] as $name) {
            $this->member($project, $this->login($name), Role::PROJECT_MANAGER);
        }
        $slow = 20;
        $this->container['lookoutMail'] = $this->container->protect(function (array $user) use (&$slow): bool {
            $this->mails[] = $user['username'];
            $this->now += $slow;

            return true;
        });
        $this->site($project, 'shop.example');
        $this->net['shop.example'] = self::BROKEN;
        $this->sweep();
        $this->assertCount(1, $this->mails);
        $slow = 0;
        $this->sweep();
        $this->sweep();
        sort($this->mails);
        $this->assertSame(['ana', 'mia', 'zoe'], $this->mails, 'each of them once');
        $this->assertSame(['sent'], array_column($this->rows('outbox'), 'outcome'));
    }

    public function testAFreshProjectDoesNotGoAheadOfWhoWaitsLonger(): void
    {
        $send = function (string $name): void {
            $project = $this->project($name);
            $this->container['lookoutSettings']->saveProject($project, ['task' => false, 'hook' => "vault://$project/url", 'hook_by' => 1]);
            $this->site($project, "$name.example");
            $this->net["$name.example"] = self::BROKEN;
        };
        $this->container['lookoutPost'] = $this->container->protect(function (string $url): bool {
            $this->posts[] = $url;
            $this->now += count($this->posts) === 1 ? 0 : 20;

            return true;
        });
        $send('old');
        $this->sweep();
        $this->net = [];
        $this->sweep(); // it is back, and say there was no time to tell
        $this->posts = [''];
        $this->container['db']->table('lookout_outbox')->eq('kind', 'up')->update(['sent_at' => null, 'due_at' => $this->now + 70]); // after the start of the run, when only what waited goes out
        foreach (['x1', 'x2', 'x3', 'x4', 'x5', 'x6'] as $name) {
            $send($name);
        }
        $this->sweep();
        $this->assertSame('https://hooks.example/1/url', $this->posts[1]);
    }

    public function testAProjectWithManyManagersLetsOthersHaveTheirMail(): void
    {
        foreach (['First' => ['ana', 'bea', 'cleo', 'dora', 'eve'], 'Second' => ['zoe']] as $name => $managers) {
            $project = $this->project($name);
            $this->container['lookoutSettings']->saveProject($project, ['email' => true, 'task' => false]);
            foreach ($managers as $manager) {
                $this->member($project, $this->login($manager), Role::PROJECT_MANAGER);
            }
            $this->site($project, "$name.example");
            $this->net[strtolower($name) . '.example'] = self::BROKEN;
        }
        $this->container['lookoutMail'] = $this->container->protect(function (array $user): bool {
            $this->mails[] = $user['username'];
            $this->now += 20;

            return true;
        });
        $this->sweep();
        $this->sweep();
        $this->assertContains('zoe', array_slice($this->mails, 0, 2));
        foreach (range(1, 5) as $run) {
            $this->sweep();
        }
        sort($this->mails);
        $this->assertSame(['ana', 'bea', 'cleo', 'dora', 'eve', 'zoe'], $this->mails);
    }

    public function testWhatGotNoAnswerGoesBehindTheOthers(): void
    {
        $this->container['lookoutSettings']->saveLimits(['per_minute' => 1]);
        $this->container['memoryCache']->flush();
        $project = $this->project();
        $id = $this->site($project, 'a.example');
        $this->site($project, 'b.example');
        $next = $this->monitor($id)['next_at'];
        $this->net = ['a.example' => null, 'b.example' => null]; // there was no time for them
        foreach (range(1, 4) as $run) {
            $this->sweep();
        }
        $this->assertSame(['a.example', 'b.example', 'a.example', 'b.example'], $this->asked);
        $this->assertSame($next, $this->monitor($id)['next_at'], 'and stays overdue, so the page says nobody checked');
    }

    /** @return iterable<string, array{\Closure}> */
    public static function departures(): iterable
    {
        yield 'left the project' => [static fn (self $t, int $project, int $user) => $t->container['projectUserRoleModel']->removeUser($project, $user)];
        yield 'only a member now' => [static fn (self $t, int $project, int $user) => $t->container['projectUserRoleModel']->changeUserRole($project, $user, Role::PROJECT_MEMBER)];
        yield 'account closed' => [static fn (self $t, int $project, int $user) => $t->container['userModel']->disable($user)];
    }

    #[DataProvider('departures')]
    public function testWhoLeavesWhileOthersGetTheirMailGetsNone(\Closure $leave): void
    {
        $project = $this->project();
        $this->container['lookoutSettings']->saveProject($project, ['email' => true, 'task' => false]);
        foreach (['ana', 'mia'] as $name) {
            $ids[$name] = $this->login($name);
            $this->member($project, $ids[$name], Role::PROJECT_MANAGER);
        }
        $this->container['lookoutMail'] = $this->container->protect(function (array $user) use ($leave, $project, $ids): bool {
            $this->mails[] = $user['username'];
            $leave($this, $project, $ids['mia']);

            return true;
        });
        $this->site($project, 'shop.example');
        $this->net['shop.example'] = self::BROKEN;
        $this->sweep();
        $this->assertSame(['ana'], $this->mails);
        $this->assertSame(['sent'], array_column($this->rows('outbox'), 'outcome'));
    }

    public function testAnAdministratorWhoStoppedBeingOneIsNotTold(): void
    {
        $ids = [$this->login('ada', Role::APP_ADMIN), $this->login('bo', Role::APP_ADMIN)];
        $this->container['db']->table('users')->eq('username', 'admin')->update(['is_active' => 0]);
        $this->container['db']->table('users')->in('id', $ids)->update(['email' => 'x@example.org']);
        $this->container['lookoutMail'] = $this->container->protect(function (array $user) use ($ids): bool {
            $this->mails[] = $user['username'];
            $this->container['db']->table('users')->eq('id', $ids[1])->update(['role' => Role::APP_USER]);

            return true;
        });
        foreach (['ours_from' => $this->now - 300, 'ours_until' => $this->now] as $name => $value) {
            $this->container['lookoutSettings']->keep($name, $value);
        }
        $this->sweep();
        $this->assertSame(['ada'], $this->mails);
    }

    /** @return iterable<string, array{\Closure, \Closure, int}> what happens while the first comment goes out, what undoes it, comments in the end */
    public static function meanwhile(): iterable
    {
        yield 'the other task moved' => [static fn (self $t, int $project, int $other, array $tasks) => $t->container['db']->table('tasks')->in('id', $tasks)->update(['project_id' => $other]), static fn () => null, 1];
        yield 'tasks turned off' => [static fn (self $t, int $project) => $t->container['lookoutSettings']->saveProject($project, ['task' => false]), static fn (self $t, int $project) => $t->container['lookoutSettings']->saveProject($project, ['task' => true]), 2];
        yield 'all alerts stopped' => [static fn (self $t) => $t->container['lookoutSettings']->stop('alerts', true, $t->now), static fn (self $t) => $t->container['lookoutSettings']->stop('alerts', false, $t->now), 2];
        yield 'no time left' => [static fn (self $t) => $t->now += 60, static fn () => null, 2];
    }

    #[DataProvider('meanwhile')]
    public function testOneMessageForSeveralTasksLooksAgainBeforeEachOfThem(\Closure $happens, \Closure $undo, int $comments): void
    {
        $project = $this->project();
        $other = $this->project('Second');
        foreach (['a', 'b'] as $name) {
            $this->site($project, $name . '.example');
            $this->net[$name . '.example'] = self::BROKEN;
        }
        $this->sweep();
        $tasks = array_map('intval', array_column($this->rows('incidents'), 'task_id'));
        $this->container['lookoutSettings']->saveLimits(['alerts_hour' => 1]); // so both recoveries are one message
        $this->container['memoryCache']->flush();
        $said = 0;
        $this->container['dispatcher']->addListener(CommentModel::EVENT_CREATE, function ($event) use ($happens, $tasks, $project, $other, &$said): void {
            if (++$said === 1) {
                $happens($this, $project, $other, array_diff($tasks, [(int) $event['comment']['task_id']]));
            }
        });
        $this->net = [];
        $this->sweep(after: 3700);
        $count = fn (): int => count(array_merge(...array_map($this->container['commentModel']->getAll(...), $tasks)));
        $this->assertSame(1, $count());
        $undo($this, $project);
        $this->sweep(after: 3700);
        $this->sweep();
        $this->assertSame($comments, $count(), 'what waited is told later, and nothing twice');
    }

    public function testSlowWebhooksHoldUpNobodyElse(): void
    {
        foreach (range(1, 5) as $i) {
            $project = $this->project("P$i");
            $this->container['lookoutSettings']->saveProject($project, ['task' => $i === 5, 'hook' => "vault://$i/url", 'hook_by' => 1]);
            foreach ($i === 5 ? [1] : [1, 2, 3] as $n) {
                $this->site($project, "s$n.p$i.example");
                $this->net["s$n.p$i.example"] = self::BROKEN;
            }
        }
        $works = false;
        $this->container['lookoutPost'] = $this->container->protect(function (string $url) use (&$works): bool {
            $this->posts[] = $url;
            $this->now += 20;

            return $works;
        });
        $this->sweep();
        $this->assertCount(1, $this->container['db']->table('tasks')->findAll(), 'a task needs no webhook to answer first');
        $this->sweep();
        $this->sweep();
        $this->assertContains('https://hooks.example/5/url', array_slice($this->posts, 0, 5), 'each project gets its turn');
    }

    public function testNewsNeverFollowsATaskIntoAnotherProject(): void
    {
        $project = $this->project();
        $other = $this->project('Second');
        $this->site($project, 'shop.example | Shop');
        $this->net['shop.example'] = self::BROKEN;
        $this->sweep();
        $task = (int) $this->rows('incidents')[0]['task_id'];
        $this->container['db']->table('tasks')->eq('id', $task)->update(['project_id' => $other]);
        $this->net = [];
        $this->sweep();
        $this->assertSame([], $this->container['commentModel']->getAll($task));
        $this->assertNull($this->rows('incidents')[0]['task_id'], 'it is not this incident\'s task any more');

        $this->net['shop.example'] = self::DEAD;
        foreach (range(1, 7) as $minute) {
            $this->sweep();
        }
        $this->assertSame([], $this->container['commentModel']->getAll($task));
        $tasks = $this->container['db']->table('tasks')->eq('project_id', $project)->findAll();
        $this->assertSame(['Shop is down'], array_column($tasks, 'title'), 'an outage that comes back gets a new one at home');
        $this->assertSame((int) $tasks[0]['id'], (int) $this->rows('incidents')[0]['task_id']);
    }

    /** @return iterable<string, array{\Closure, \Closure}> what holds an alert, and what lets it go */
    public static function holds(): iterable
    {
        $monitor = static fn (array $values): \Closure => static function (self $t, int $project, int $id) use ($values): void {
            $t->container['lookoutMonitors']->update($t->monitor($id), array_map(static fn (?int $v): ?int => $v === null ? null : $t->now + $v, $values));
        };
        $settings = static fn (array $values): \Closure => static fn (self $t, int $project) => $t->container['lookoutSettings']->saveProject($project, $values);
        yield 'channel turned off' => [$settings(['task' => false]), $settings(['task' => true])];
        yield 'project closed' => [static fn (self $t, int $project) => $t->container['projectModel']->disable($project), static fn (self $t, int $project) => $t->container['projectModel']->enable($project)];
        yield 'paused' => [$monitor(['paused_at' => 0]), $monitor(['paused_at' => null])];
        yield 'muted' => [$monitor(['muted_until' => 9999]), $monitor(['muted_until' => null])];
        yield 'maintenance' => [$monitor(['held_until' => 9999]), $monitor(['held_until' => null])];
    }

    #[DataProvider('holds')]
    public function testAnAlertThatWaitsFollowsTheSettingsOfNow(\Closure $hold, \Closure $free): void
    {
        $project = $this->project();
        $id = $this->site($project, 'shop.example');
        $this->net['shop.example'] = function (): array {
            $this->now += 17; // two of these and the wait between them leave no time for the alert

            return self::BROKEN;
        };
        $this->sweep();
        $this->net['shop.example'] = self::BROKEN;
        $this->assertSame([[0, null]], array_map(static fn (array $r): array => [(int) $r['tries'], $r['sent_at']], $this->rows('outbox')));

        $hold($this, $project, $id);
        $this->sweep();
        $this->assertSame(0, $this->container['db']->table('tasks')->count());
        $this->assertNull($this->rows('outbox')[0]['sent_at'], 'it waits');
        $free($this, $project, $id);
        $this->sweep();
        $this->assertSame(1, $this->container['db']->table('tasks')->count());
    }

    private function keepRunning(int $seconds): void
    {
        for ($until = $this->now + $seconds; $this->now < $until;) {
            $this->sweep();
        }
    }
}
