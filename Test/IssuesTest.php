<?php

namespace Kanboard\Plugin\Lookout\Test;

use InvalidArgumentException;
use Kanboard\Core\Security\Role;

require_once __DIR__ . '/LookoutTestCase.php';

/** What is wrong, said by people: made by an outage or by hand, kept on the board, shown to visitors only when someone says so. */
class IssuesTest extends LookoutTestCase
{
    private int $project;
    private int $shop;
    private int $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = $this->project();
        $this->shop = $this->site($this->project, 'shop.example | Shop');
        $this->ana = $this->member($this->project, $this->login('ana'), Role::PROJECT_MANAGER);
    }

    private function down(string ...$hosts): void
    {
        foreach ($hosts as $host) {
            $this->net[$host] = ['error' => 'http', 'status' => 502];
        }
        $this->sweep();
    }

    private function issue(int $id = 1): array
    {
        return $this->container['lookoutIssueActions']->issue($id);
    }

    private function does(string $action, mixed ...$args): array
    {
        return $this->container['lookoutIssueActions']->$action(...$args);
    }

    private function refusal(string $action, mixed ...$args): string
    {
        try {
            $this->does($action, ...$args);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
        $this->fail($action . ' was not refused.');
    }

    // --- Made by an outage -------------------------------------------------------------------------------------------

    public function testAnOutageMakesAnIssueThatOnlyTheTeamSees(): void
    {
        $this->down('shop.example');
        $issue = $this->issue();
        $this->assertSame(['outage', 'Shop is down', 'looking', false, false, [$this->shop]], [$issue['kind'], $issue['title'], $issue['stage'], $issue['shown'], $issue['written'], $issue['monitor_ids']]);

        $this->net = [];
        $this->sweep();
        $issue = $this->issue();
        $this->assertSame('over', $issue['stage'], 'nobody wrote anything, so it ends with the outage');
        $this->assertNotNull($issue['ended_at']);
    }

    public function testSitesThatGoDownTogetherAreOneIssueUntilSomeoneWrites(): void
    {
        $blog = $this->site($this->project, 'blog.example | Blog');
        $late = $this->site($this->project, 'late.example | Late');
        $this->down('shop.example', 'blog.example');
        $this->assertCount(1, $this->rows('issues'));
        $this->assertSame([$this->shop, $blog], $this->issue()['monitor_ids']);

        $this->net['shop.example'] = [];
        $this->sweep();
        $this->assertSame('looking', $this->issue()['stage'], 'the blog is still down');

        $this->does('write', 1, 'fixing', 'We know why.', 30, true, 'Our server is out of space');
        $this->down('late.example');
        $this->assertSame([[$this->shop, $blog], [$late]], [$this->issue()['monitor_ids'], $this->issue(2)['monitor_ids']]);
    }

    public function testWhatAPersonShowedDoesNotEndByItself(): void
    {
        $this->down('shop.example');
        $this->does('write', 1, 'fixing', 'We are on it.', null, true, 'The shop is slow');
        $this->net = [];
        $this->sweep();
        $issue = $this->issue();
        $this->assertSame(['fixing', null], [$issue['stage'], $issue['ended_at']]);
        $this->assertNotNull($issue['works_since'], 'the team is told that it can be closed');
        $this->does('write', 1, 'over', 'Fixed.', null);
        $this->assertSame('over', $this->issue()['stage']);
        $this->assertNull($this->issue()['works_since']);
    }

    public function testAnOutageThatComesBackOpensItsIssueAgain(): void
    {
        $this->down('shop.example');
        $this->does('take', 1);
        $this->net = [];
        $this->sweep();
        $this->down('shop.example');
        $this->assertCount(1, $this->rows('issues'));
        $this->assertSame(['looking', null, null], [$this->issue()['stage'], $this->issue()['ended_at'], $this->issue()['taken_by']]);
    }

    public function testTakingEitherOneTakesBoth(): void
    {
        $this->down('shop.example');
        $this->container['lookoutActions']->take(1);
        $this->assertSame('ana', $this->issue()['taken_by']);

        $blog = $this->site($this->project, 'blog.example');
        $this->now += 600;
        $this->down('blog.example');
        $this->does('take', 2);
        $this->assertSame('ana', $this->container['lookoutActions']->incident(2)['acknowledged_by']);
        $this->assertSame($blog, (int) $this->rows('incidents')[1]['monitor_id']);
    }

    // --- The board ---------------------------------------------------------------------------------------------------

    public function testTheIssuesLaneIsMadeWithTheFirstCardAndUsedAgain(): void
    {
        $lanes = fn (): array => array_column($this->container['swimlaneModel']->getAll($this->project), 'name', 'id');
        $this->assertNotContains('Issues', $lanes());
        $this->down('shop.example');
        $task = $this->container['taskFinderModel']->getById($this->issue()['task_id']);
        $this->assertSame('Issues', $lanes()[$task['swimlane_id']]);
        $this->assertSame((int) $task['id'], (int) $this->rows('incidents')[0]['task_id']);

        $made = $this->does('create', $this->project, 'outage', 'Emails arrive late', [], 'looking', 'We are reading the logs.');
        $second = $this->container['taskFinderModel']->getById($made['task_id']);
        $this->assertSame([$task['swimlane_id'], 'Emails arrive late'], [$second['swimlane_id'], $second['title']]);
        $this->assertCount(1, array_keys($lanes(), 'Issues', true));
        $this->assertStringNotContainsString('CANARY', $second['description']);
    }

    public function testALaneWithAnotherNameOrTurnedOffIsRespected(): void
    {
        $this->down('shop.example');
        $lane = (int) $this->container['swimlaneModel']->getByName($this->project, 'Issues')['id'];
        $this->container['swimlaneModel']->update($lane, ['name' => 'Trouble']);
        $second = $this->does('create', $this->project, 'outage', 'Second');
        $this->assertSame($lane, (int) $this->container['taskFinderModel']->getById($second['task_id'])['swimlane_id'], 'renamed, still the same lane');

        $this->container['swimlaneModel']->disable($this->project, $lane);
        $this->assertNull($this->does('create', $this->project, 'outage', 'Third')['task_id'], 'a lane somebody closed stays closed');

        $this->does('setBoard', $this->project, false);
        $this->assertNull($this->does('create', $this->project, 'outage', 'Fourth')['task_id'], 'no lane, no cards for what is written by hand');
    }

    public function testMovingTheCardMovesTheStageOnlyWhereAManagerSaidSo(): void
    {
        $this->down('shop.example');
        $columns = array_map(intval(...), array_column($this->container['columnModel']->getAll($this->project), 'id'));
        $task = $this->container['taskFinderModel']->getById($this->issue()['task_id']);
        $move = function (int $column) use ($task): void {
            $this->container['taskPositionModel']->movePosition($this->project, $task['id'], $column, 1, $task['swimlane_id']);
        };
        $move($columns[2]);
        $this->assertSame('looking', $this->issue()['stage']);

        $this->does('setBoard', $this->project, null, [$columns[1] => 'fixing', $columns[3] => 'watching']);
        $move($columns[1]);
        $this->assertSame('fixing', $this->issue()['stage']);
        $this->assertSame([], $this->issue()['updates'], 'a card says nothing to visitors by itself');
        $this->does('show', 1, true, 'The shop is down');
        $move($columns[3]);
        $this->assertSame(['watching', ['watching']], [$this->issue()['stage'], array_column($this->issue()['updates'], 'stage')]);

        $this->assertStringContainsString('over', $this->refusal('setBoard', $this->project, null, [$columns[1] => 'over']));
        $other = $this->project('Other');
        $this->assertNotSame('', $this->refusal('setBoard', $this->project, null, [(int) $this->container['columnModel']->getAll($other)[0]['id'] => 'fixing']));
    }

    // --- Written by people -------------------------------------------------------------------------------------------

    public function testAPromiseIsKeptOrLateByItself(): void
    {
        $made = $this->does('create', $this->project, 'outage', 'Emails arrive late', [], 'looking', 'We are looking.', 30, true);
        $this->assertSame([true, $this->now + 1800], [$made['shown'], strtotime($made['next_update_by'])]);
        $this->now += 1700;
        $this->assertSame([1, 0], $this->promises($this->does('write', $made['id'], 'fixing', 'Found it.', 15)));
        $this->now += 1000;
        $this->assertTrue($this->issue()['overdue']);
        $this->assertSame([1, 1], $this->promises($this->does('write', $made['id'], 'fixing', 'Sorry, later than we said.', 60)));
        $this->now += 60;
        $over = $this->does('write', $made['id'], 'over', 'All sent.', 60);
        $this->assertSame([[2, 1], null, false], [$this->promises($over), $over['next_update_by'], $over['overdue']]);
        $this->assertNotSame('', $this->refusal('write', $made['id'], 'fixing', '', null), 'an update needs words');
    }

    private function promises(array $issue): array
    {
        return [$issue['promises']['kept'], $issue['promises']['late']];
    }

    public function testNotesAreForTheTeamAndUpdatesCanBeCorrected(): void
    {
        $id = $this->does('create', $this->project, 'outage', 'Emails', [], 'looking', 'We are lokking.', null, true)['id'];
        $this->does('note', $id, 'The provider key ran out.');
        $issue = $this->issue($id);
        $this->assertSame([['The provider key ran out.', 'ana']], array_map(static fn (array $n): array => [$n['text'], $n['by']], $issue['notes']));
        $this->assertSame(['We are lokking.'], array_column($issue['updates'], 'text'));

        $this->now += 60;
        $update = $issue['updates'][0]['id'];
        $fixed = $this->does('correct', $id, $update, 'We are looking.');
        $this->assertSame(['We are looking.', true], [$fixed['updates'][0]['text'], $fixed['updates'][0]['edited_at'] !== null]);
        $this->assertNotSame('', $this->refusal('correct', $id, $issue['notes'][0]['id'], 'x'), 'a note is not an update');
    }

    public function testHidingTakesItAwayAndShowingNeedsATitle(): void
    {
        $this->down('shop.example');
        $this->assertNotSame('', $this->refusal('show', 1, true));
        $this->assertTrue($this->does('show', 1, true, 'The shop is down')['shown']);
        $this->assertFalse($this->does('show', 1, false)['shown']);
        $this->assertSame(['removed' => 1], $this->does('remove', 1));
        $this->assertSame([], $this->does('issues', $this->project)['issues']);
        $this->net = [];
        $this->sweep(); // the outage it came from still ends without trouble
        $this->assertNotNull($this->rows('incidents')[0]['ended_at']);
    }

    // --- Planned work ------------------------------------------------------------------------------------------------

    public function testPlannedWorkStartsAndEndsByItselfAndFailuresInItAreNoOutage(): void
    {
        $from = $this->now + 600;
        $id = $this->does('create', $this->project, 'planned', 'Moving the shop', [$this->shop], null, 'Off for up to an hour.', null, true, $from, $from + 3600)['id'];
        $this->assertSame('announced', $this->issue($id)['stage']);
        $this->now = $from - 60;
        $this->sweep();
        $this->assertSame('under_way', $this->issue($id)['stage']);
        $this->down('shop.example');
        $this->sweep();
        $this->assertSame([], $this->rows('incidents'));

        $this->net = [];
        $this->now = $from + 3600 - 60;
        $this->sweep();
        $this->assertSame('over', $this->issue($id)['stage']);
        $this->assertSame([], $this->rows('incidents'));
    }

    public function testPlannedWorkThatRunsLateStaysOpenAndCanEndEarly(): void
    {
        $id = $this->does('create', $this->project, 'planned', 'Moving', [$this->shop], null, 'Soon.', null, true, $this->now + 60, $this->now + 660)['id'];
        $this->sweep();
        $this->down('shop.example');
        $this->now += 660;
        $this->sweep();
        $this->assertSame(['under_way', true], [$this->issue($id)['stage'], $this->issue($id)['overdue']]);

        $second = $this->does('create', $this->project, 'planned', 'Again', [$this->shop], null, 'Soon.', null, true, $this->now + 60, $this->now + 7200)['id'];
        $this->net = [];
        $this->sweep();
        $this->assertGreaterThan($this->now, (int) $this->monitor($this->shop)['held_until']);
        $this->does('write', $second, 'over', 'Done early.', null);
        $this->assertLessThanOrEqual($this->now, (int) $this->monitor($this->shop)['held_until'], 'watched again from now on');
        $this->assertNotSame('', $this->refusal('create', $this->project, 'planned', 'Backwards', [], null, 'x', null, false, $this->now + 7200, $this->now + 60));
    }

    // --- Who may -----------------------------------------------------------------------------------------------------

    public function testMembersNoteAndTakeManagersWriteAndViewersRead(): void
    {
        $this->down('shop.example');
        $allowed = fn (string $action, array $args): bool => (function () use ($action, $args): bool {
            try {
                $this->does($action, ...$args);

                return true;
            } catch (\JsonRPC\Exception\AccessDeniedException) {
                return false;
            }
        })();
        $all = fn (): array => array_map(static fn (array $c): bool => $allowed(...$c), [
            'read' => ['issue', [1]], 'list' => ['issues', [$this->project]], 'note' => ['note', [1, 'x']], 'take' => ['take', [1]],
            'write' => ['write', [1, 'fixing', 'x', null]], 'show' => ['show', [1, true, 'Down']], 'board' => ['setBoard', [$this->project, true]],
        ]);
        $this->member($this->project, $this->login('mia'), Role::PROJECT_MEMBER);
        $this->assertSame(['read' => true, 'list' => true, 'note' => true, 'take' => true, 'write' => false, 'show' => false, 'board' => false], $all());
        $this->member($this->project, $this->login('vic'), Role::PROJECT_VIEWER);
        $this->assertSame(['read' => true, 'list' => true, 'note' => false, 'take' => false, 'write' => false, 'show' => false, 'board' => false], $all());
        $this->login('out');
        $this->assertNotContains(true, $all());
    }

    public function testAnAgentLimitedToDraftsCanPrepareButNotShow(): void
    {
        $this->container['porchSettings'] = static fn (): object => new class {
            public string $agents = 'draft';

            public function agents(): string
            {
                return $this->agents;
            }
        };
        $this->container['lookoutAccess']->via('mcp');
        $id = $this->does('create', $this->project, 'outage', 'Emails', [], 'looking', 'We are looking.')['id'];
        $this->assertFalse($this->issue($id)['shown']);
        foreach ([fn () => $this->does('show', $id, true), fn () => $this->does('write', $id, 'fixing', 'x', null, true)] as $try) {
            try {
                $try();
                $this->fail('An agent showed something to visitors.');
            } catch (\JsonRPC\Exception\AccessDeniedException) {
                $this->assertFalse($this->issue($id)['shown']);
            }
        }
        $this->container['porchSettings']->agents = 'all';
        $this->assertTrue($this->does('show', $id, true)['shown']);
        $this->container['porchSettings']->agents = 'draft';
        $this->expectException(\JsonRPC\Exception\AccessDeniedException::class);
        $this->does('write', $id, 'fixing', 'Anyone can read this.', null);
    }

    /** Porch's switch, on the side where agents only draft. */
    private function draftsOnly(): object
    {
        $this->container['porchSettings'] = $switch = new class {
            public string $agents = 'draft';

            public function agents(): string
            {
                return $this->agents;
            }
        };

        return $switch;
    }

    private function denied(callable $try, string $why = ''): void
    {
        try {
            $try();
        } catch (\JsonRPC\Exception\AccessDeniedException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail($why ?: 'It was allowed.');
    }

    public function testACardMovesThePublicStageOnlyForWhoMayPublish(): void
    {
        $this->down('shop.example');
        $columns = array_map(intval(...), array_column($this->container['columnModel']->getAll($this->project), 'id'));
        $this->does('setBoard', $this->project, null, [$columns[1] => 'fixing', $columns[2] => 'watching']);
        $task = $this->container['taskFinderModel']->getById($this->issue()['task_id']);
        $move = fn (int $column) => $this->container['taskPositionModel']->movePosition($this->project, $task['id'], $column, 1, $task['swimlane_id']);
        $mia = $this->member($this->project, $this->login('mia'), Role::PROJECT_MEMBER);
        $move($columns[1]);
        $this->assertSame('fixing', $this->issue()['stage'], 'nobody outside sees it');

        $this->actAs($this->ana);
        $this->does('show', 1, true, 'The shop is down');
        $this->actAs($mia);
        $move($columns[2]);
        $this->assertSame(['fixing', []], [$this->issue()['stage'], $this->issue()['updates']]);

        $this->actAs($this->ana);
        for ($i = 0; $i < 201; ++$i) {
            $this->container['db']->table('lookout_updates')->insert(['issue_id' => 1, 'at' => 1, 'stage' => 'fixing', 'team' => 0, 'user_id' => 1, 'body' => 'x']);
        }
        $move($columns[1]);
        $move($columns[2]);
        $this->assertCount(201, $this->issue()['updates'], 'the limit holds here too');
        $this->draftsOnly();
        $this->container['lookoutAccess']->via('mcp');
        $this->denied(fn () => $this->does('setBoard', $this->project, null, [$columns[1] => 'looking']), 'a column can speak to visitors');
        $this->does('setBoard', $this->project, true);
    }

    public function testWithoutPorchNobodyCanSayThatAgentsMayPublish(): void
    {
        $this->container['lookoutAccess']->via('mcp');
        $id = $this->does('create', $this->project, 'outage', 'Emails', [], 'looking', 'We are looking.')['id'];
        $this->denied(fn () => $this->does('show', $id, true), 'the page would come back with Porch');
        $this->denied(fn () => $this->does('create', $this->project, 'outage', 'Emails', [], 'looking', 'x', null, true));
        $this->denied(fn () => $this->does('setBoard', $this->project, true, []));
        $this->container['lookoutAccess']->via('page');
        $this->assertTrue($this->does('show', $id, true)['shown'], 'people may');
        $this->container['lookoutAccess']->via('mcp');
        foreach (['show' => [$id, false], 'write' => [$id, 'over', 'x'], 'edit' => [$id, ['title' => 'x']], 'remove' => [$id]] as $action => $args) {
            $this->denied(fn () => $this->does($action, ...$args), $action);
        }
    }

    public function testNotesAndCardsLeaveRoomForWhatVisitorsRead(): void
    {
        $issue = $this->does('create', $this->project, 'outage', 'Emails', [], 'looking', 'x', null, true);
        $id = $issue['id'];
        $fill = function (int $team, int $most) use ($id): void {
            for ($i = $this->container['db']->table('lookout_updates')->eq('issue_id', $id)->eq('team', $team)->count(); $i < $most; ++$i) {
                $this->container['db']->table('lookout_updates')->insert(['issue_id' => $id, 'at' => $this->now, 'stage' => 'looking', 'team' => $team, 'body' => 'x']);
            }
        };
        $fill(1, 200);
        $this->assertStringContainsString('number of notes', $this->refusal('note', $id, 'One more.'));
        $this->assertSame('fixing', $this->does('write', $id, 'fixing', 'Still room.')['stage']);
        $fill(0, 150);
        $columns = array_map(intval(...), array_column($this->container['columnModel']->getAll($this->project), 'id'));
        $this->does('setBoard', $this->project, true, [$columns[2] => 'watching']);
        $this->container['taskPositionModel']->movePosition($this->project, $issue['task_id'], $columns[2], 1);
        $this->assertSame('fixing', $this->issue($id)['stage'], 'the rest is for words');
        $this->assertSame('watching', $this->does('write', $id, 'watching', 'By hand.')['stage']);
        $fill(0, 200);
        $this->assertStringContainsString('number of updates', $this->refusal('write', $id, 'fixing', 'x'));
        $this->assertSame('over', $this->does('write', $id, 'over', 'It works.')['stage'], 'the end can always be told');
        $this->assertStringContainsString('number of updates', $this->refusal('write', $id, 'over', 'Again.'), 'once');
    }

    public function testAnAgentsPlanTouchesNoSiteUntilAPersonSavesIt(): void
    {
        $switch = $this->draftsOnly();
        $this->container['lookoutAccess']->via('mcp');
        $plan = fn (int $long, bool $show = false): array => $this->does('create', $this->project, 'planned', 'Moving', [$this->shop], null, '', null, $show, $this->now, $this->now + $long);
        $held = fn (): int => (int) $this->monitor($this->shop)['held_until'];
        $draft = $plan(86400);
        $this->assertSame([false, 0], [$draft['maintenance'], $held()]);
        $this->assertFalse($plan(600)['maintenance'], 'a draft is a draft, however short');
        $switch->agents = 'all';
        $this->assertSame([false, 0], [$plan(86400, true)['maintenance'], $held()], 'more than an hour is for people');
        $short = $plan(3600, true);
        $this->assertSame([true, $this->now + 3600], [$short['maintenance'], $held()]);
        $this->denied(fn () => $this->does('edit', $short['id'], ['ends_at' => $this->now + 7200]), 'longer');
        $this->does('edit', $short['id'], ['title' => 'Moving house']);

        $this->container['lookoutAccess']->via('page');
        $saved = $this->does('edit', $draft['id'], ['title' => 'Moving the shop']);
        $this->assertSame([true, $this->now + 86400], [$saved['maintenance'], $held()]);
        $later = $this->does('create', $this->project, 'planned', 'Later', [$this->shop], null, '', null, false, $this->now + 90000, $this->now + 93600)['id'];
        $this->container['lookoutAccess']->via('mcp');
        $this->denied(fn () => $this->does('write', $later, 'under_way', 'Now.'), 'starting early makes it longer');
        $switch->agents = 'draft';
        foreach (['edit' => [['title' => 'x']], 'write' => ['over', 'x'], 'remove' => []] as $action => $args) {
            $this->denied(fn () => $this->does($action, $draft['id'], ...$args), $action);
        }
    }

    public function testAnAgentCantStretchWorkThatHasBegun(): void
    {
        $this->draftsOnly()->agents = 'all';
        $held = fn (): int => (int) $this->monitor($this->shop)['held_until'];
        $end = $this->now + 3600;
        $id = $this->does('create', $this->project, 'planned', 'Mine', [$this->shop], null, '', null, true, $this->now, $end)['id'];
        $this->container['lookoutAccess']->via('mcp');
        $plan = $this->does('create', $this->project, 'planned', 'Moving', [$this->shop], null, '', null, true, $this->now, $end)['id'];
        $days = 6 * 86400;
        foreach ([$id, $plan] as $running) {
            foreach ([['starts_at' => $this->now + $days, 'ends_at' => $this->now + $days + 3600], ['starts_at' => $this->now + 60, 'ends_at' => $this->now + 3660]] as $later) {
                $this->assertStringContainsString('has begun', $this->refusal('edit', $running, $later));
            }
            $this->denied(fn () => $this->does('edit', $running, ['starts_at' => $this->now - 600, 'ends_at' => $this->now + 3601]));
            $this->assertSame($end, $held());
        }
        $this->now += 1800;
        $this->does('edit', $plan, ['ends_at' => $this->now + 3600]);
        $this->assertSame($this->now + 3600, $held(), 'within the hour from now is its own to say');
        $this->container['lookoutAccess']->via('page');
        $this->assertStringContainsString('has begun', $this->refusal('edit', $plan, ['starts_at' => $this->now + 600]), 'for people too');
        $this->does('edit', $plan, ['ends_at' => $this->now + $days]);
        $this->assertSame($this->now + $days, $held());
        $this->container['lookoutAccess']->via('mcp');
        $this->denied(fn () => $this->does('edit', $plan, ['monitor_ids' => [$this->shop]]), 'nor may it put sites into somebody\'s longer work');
    }

    public function testShowingAndWritingDoNotOvertakeEachOther(): void
    {
        $this->draftsOnly();
        $id = $this->does('create', $this->project, 'outage', 'Emails', [], 'looking', 'We are looking.')['id'];
        $this->container['lookoutAccess']->via('mcp');
        // The moment a request waits for its turn, somebody else shows the issue.
        $turns = $this->container['lookoutTurns'];
        unset($this->container['lookoutTurns']);
        $this->container['lookoutTurns'] = new class ($turns, fn () => $this->container['db']->table('lookout_issues')->eq('id', $id)->update(['shown' => 1])) {
            public function __construct(private object $turns, private \Closure $first)
            {
            }

            public function take(callable $work): mixed
            {
                ($this->first)();

                return $this->turns->take($work);
            }
        };
        foreach (['write' => ['fixing', 'x'], 'edit' => [['title' => 'x']], 'correct' => [1, 'x'], 'remove' => []] as $action => $args) {
            $this->container['db']->table('lookout_issues')->eq('id', $id)->update(['shown' => 0]);
            $this->denied(fn () => $this->does($action, $id, ...$args), $action);
        }
    }
}
