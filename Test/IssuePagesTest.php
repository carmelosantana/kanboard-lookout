<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Security\Role;

require_once __DIR__ . '/PagesTestCase.php';
require_once __DIR__ . '/PorchStub.php';

/** The team's side: the Issues tab, one issue with what visitors read beside what only the team reads, and the setup. */
class IssuePagesTest extends PagesTestCase
{
    private int $shop;
    private PorchStub $porch;
    private IntakeStub $intake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['porchPages'] = $this->container['porchSettings'] = $this->porch = new PorchStub();
        $this->container['lookoutIntake'] = $this->intake = new IntakeStub($this->container);
        $this->shop = $this->site($this->project, 'shop.example | Shop');
        $this->porch->add($this->project, 1);
        $this->container['lookoutShown']->changed($this->porch->find(1), 'created');
    }

    private function down(): void
    {
        $this->net['shop.example'] = ['error' => 'http', 'status' => 502];
        $this->sweep();
    }

    public function testTheListSaysWhatVisitorsCanRead(): void
    {
        $this->assertStringContainsString('Nothing is wrong', $this->get('LookoutController', 'issues'));
        $this->down();
        $html = $this->get('LookoutController', 'issues');
        $this->assertStringContainsString('Shop is down', $html);
        $this->assertStringContainsString('Nobody wrote to visitors yet', $html);
        $this->container['lookoutIssueActions']->show(1, true, 'The <b>shop</b> is down');
        $html = $this->get('LookoutController', 'issues');
        $this->assertStringContainsString('The &lt;b&gt;shop&lt;/b&gt; is down', $html);
        $this->assertStringContainsString('On the page', $html);
        $this->porch->pages[1]['published_at'] = $this->now;
        $this->assertStringContainsString('>kb.example/porch/sunroom</a>', $this->get('LookoutController', 'issues'));
    }

    public function testAManagerWritesOnOneSideAndEverybodyNotesOnTheOther(): void
    {
        $this->down();
        $html = $this->get('LookoutController', 'issue', ['id' => 1]);
        $this->assertStringContainsString('Only your team', $html);
        $this->assertStringContainsString('name="show"', $html);
        $this->post('LookoutIssueController', 'write', ['id' => 1, 'stage' => 'fixing', 'text' => 'We are on it.', 'next' => 30, 'show' => 1, 'title' => 'The shop is down']);
        $this->assertSame('redirect', $this->answer[0]);
        $this->post('LookoutWorkController', 'noteIssue', ['id' => 1, 'text' => 'Disk is full.']);
        $this->post('LookoutWorkController', 'takeIssue', ['id' => 1]);
        $issue = $this->container['lookoutIssueActions']->issue(1);
        $this->assertSame([true, 'fixing', 'We are on it.', 'Disk is full.', 'ana'], [$issue['shown'], $issue['stage'], $issue['updates'][0]['text'], $issue['notes'][0]['text'], $issue['taken_by']]);
        $html = $this->get('LookoutController', 'issue', ['id' => 1]);
        $this->assertStringContainsString('Next update by', $html);

        $this->post('LookoutIssueController', 'write', ['id' => 1, 'stage' => 'fixing', 'text' => ' ']);
        $this->assertStringContainsString('Write something first', $this->flash());
        $this->post('LookoutIssueController', 'correct', ['id' => 1, 'update' => $issue['updates'][0]['id'], 'text' => 'We are fixing it.']);
        $this->post('LookoutIssueController', 'visible', ['id' => 1, 'on' => 0]);
        $issue = $this->container['lookoutIssueActions']->issue(1);
        $this->assertSame([false, 'We are fixing it.'], [$issue['shown'], $issue['updates'][0]['text']]);
        $this->post('LookoutIssueController', 'remove', ['id' => 1]);
        $this->assertSame([], $this->rows('issues'));
    }

    public function testPlannedWorkIsTypedInTheReadersOwnTime(): void
    {
        date_default_timezone_set('Europe/Rome');
        $start = $this->now + 86400;
        $this->assertStringContainsString('datetime-local', $this->get('LookoutIssueController', 'create', ['kind' => 'planned']));
        $this->post('LookoutIssueController', 'save', ['kind' => 'planned', 'title' => 'Moving', 'monitors' => [$this->shop], 'text' => 'Off for an hour.', 'starts' => date('Y-m-d\TH:i', $start), 'ends' => date('Y-m-d\TH:i', $start + 3600), 'show' => 1]);
        $row = $this->rows('issues')[0];
        $this->assertSame([$start, $start + 3600, 1], [(int) $row['started_at'], (int) $row['ended_at'], (int) $row['shown']]);

        $html = $this->post('LookoutIssueController', 'save', ['kind' => 'planned', 'title' => 'Typed <title>', 'text' => 'Typed text', 'starts' => 'x', 'ends' => '']);
        $this->assertSame('html', $this->answer[0], 'nothing typed is lost');
        $this->assertStringContainsString('Typed &lt;title&gt;', $html);
        $this->assertStringContainsString('Typed text', $html);
        date_default_timezone_set('UTC');
    }

    public function testThePageSetupChoosesAndNamesWhatVisitorsSee(): void
    {
        $blog = $this->site($this->project, 'blog.example | Blog intern');
        $html = $this->get('LookoutPageController', 'page', ['id' => 1]);
        $this->assertStringContainsString('Blog intern', $html);
        $this->post('LookoutPageController', 'save', ['id' => 1, 'shown' => [$blog => 1], 'name' => [$blog => 'Our blog', $this->shop => 'Shop'], 'group' => [$blog => 'Reading'], 'about' => [$blog => ''], 'speed' => [$blog => 1], 'position' => [$blog => 1, $this->shop => 2], 'reports' => 1]);
        $page = $this->container['lookoutPageActions']->page(1);
        $this->assertSame([['Our blog', 'Reading', true]], array_map(static fn (array $s): array => [$s['name'], $s['group'], $s['speed']], $page['services']));
        $this->assertSame([true, 'on'], [$page['reports'], $this->intake->state]);

        $this->porch->pages[1]['published_at'] = $this->now;
        $this->assertStringContainsString('This is on <a href="https://kb.example/porch/sunroom"', $this->get('LookoutPageController', 'page', ['id' => 1]));
        $this->intake->refusal = 'Reports need the Packet plugin.';
        $this->assertStringContainsString('Reports need the Packet plugin.', $this->get('LookoutPageController', 'page', ['id' => 1]));
        $html = $this->post('LookoutPageController', 'save', ['id' => 1, 'shown' => [$blog => 1], 'name' => [$blog => ''], 'group' => [$blog => 'Kept']]);
        $this->assertSame('html', $this->answer[0]);
        $this->assertStringContainsString('value="Kept"', $html);
    }

    public function testTheBoardSettingsAreSaved(): void
    {
        $columns = array_map(intval(...), array_column($this->container['columnModel']->getAll($this->project), 'id'));
        $this->assertStringContainsString('Issues lane', $this->get('LookoutIssueController', 'board'));
        $this->post('LookoutIssueController', 'saveBoard', ['stage' => [$columns[2] => 'fixing', $columns[0] => '']]);
        $board = $this->container['lookoutIssueActions']->board($this->project);
        $this->assertSame([false, [null, null, 'fixing', null]], [$board['lane'], array_column($board['columns'], 'stage')]);
    }

    public function testReportsAreListedAndAnsweredWithoutTheirWords(): void
    {
        $this->post('LookoutPageController', 'save', ['id' => 1, 'shown' => [$this->shop => 1], 'name' => [$this->shop => 'Shop'], 'reports' => 1]);
        $this->container['lookoutReports']->send($this->porch->find(1), ['service' => 'other', 'what' => 'Secret words', 'once' => str_repeat('a', 22)], '203.0.113.9');
        $html = $this->get('LookoutController', 'reports');
        $this->assertStringContainsString('Something else', $html);
        $this->assertStringNotContainsString('Secret words', $html);
        $this->post('LookoutPageController', 'answer', ['report' => 1, 'text' => 'Thank you.', 'fixed' => 1]);
        $this->assertSame('fixed', $this->container['lookoutPageActions']->reports($this->project)['reports'][0]['state']);
    }

    public function testNothingOfAnotherProjectAndNothingForAMember(): void
    {
        $other = $this->project('Other');
        $this->porch->add($other, 2);
        $this->container['lookoutIssues']->add($other, ['kind' => 'outage', 'title' => 'x', 'stage' => 'looking', 'started_at' => $this->now], [], 0, $this->now);
        $forbidden = function (\Closure $try): void {
            try {
                $try();
                $this->fail('Allowed.');
            } catch (AccessForbiddenException) {
                $this->addToAssertionCount(1);
            }
        };
        $forbidden(fn () => $this->get('LookoutController', 'issue', ['id' => 1]));
        $forbidden(fn () => $this->get('LookoutPageController', 'page', ['id' => 2]));
        $forbidden(fn () => $this->post('LookoutIssueController', 'write', ['id' => 1, 'text' => 'x']));
        $this->down();
        $this->member($this->project, $this->login('mia'), Role::PROJECT_MEMBER);
        $forbidden(fn () => $this->post('LookoutIssueController', 'write', ['id' => 2, 'text' => 'x', 'stage' => 'fixing']));
        $forbidden(fn () => $this->post('LookoutIssueController', 'visible', ['id' => 2, 'on' => 1]));
        $forbidden(fn () => $this->post('LookoutPageController', 'save', ['id' => 1]));
        $this->assertStringNotContainsString('name="show"', $this->get('LookoutController', 'issue', ['id' => 2]));
    }
}
