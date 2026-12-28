<?php

namespace Kanboard\Plugin\Lookout\Controller;

use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Plugin\Lookout\Model\Take;

/** What a manager says about an outage or planned work, and how the board takes part. */
final class LookoutIssueController extends BaseController
{
    use Pages;

    public function create(array $typed = [], string $wrong = ''): void
    {
        $project = (int) $this->getProject()['id'];
        $this->needs('draft', $project);
        $planned = ($typed['kind'] ?? $this->request->getStringParam('kind')) === 'planned';
        $hour = (intdiv($this->now(), 3600) + 25) * 3600;
        $this->show('compose', $planned ? t('Plan work') : t('Report trouble'), [
            'planned' => $planned, 'wrong' => $wrong, 'monitors' => $this->lookoutMonitors->forProject($project), 'public' => $this->lookoutShown->pages($project) !== [], 'mayShow' => $this->lookoutAccess->may('show', $project),
            'v' => $typed + ['title' => '', 'text' => '', 'monitors' => [], 'stage' => 'looking', 'next' => '30', 'starts' => date('Y-m-d\TH:i', $hour), 'ends' => date('Y-m-d\TH:i', $hour + 3600), 'show' => true],
        ], 'issues');
    }

    public function save(): void
    {
        $project = $this->posted();
        $monitors = $this->sent('monitors');
        $typed = ['kind' => $this->text('kind') === 'planned' ? 'planned' : 'outage', 'title' => $this->text('title'), 'text' => $this->text('text'), 'monitors' => is_array($monitors) ? $monitors : [], 'stage' => $this->text('stage'), 'next' => $this->text('next'),
            'starts' => $this->text('starts'), 'ends' => $this->text('ends'), 'show' => $this->text('show') === '1'];
        $planned = $typed['kind'] === 'planned';
        try {
            $id = 0;
            $this->guard(function () use ($project, $typed, $planned, &$id): void {
                $id = $this->lookoutIssueActions->create($project, $typed['kind'], $typed['title'], $typed['monitors'], $planned || $typed['stage'] === '' ? null : $typed['stage'], $typed['text'], $planned ? null : $typed['next'], $typed['show'],
                    $planned ? $this->clock($typed['starts']) : null, $planned ? $this->clock($typed['ends']) : null)['id'];
            });
        } catch (InvalidArgumentException $e) {
            $this->create($typed, $e->getMessage());

            return;
        }
        $this->go('LookoutController', 'issue', $project, ['id' => $id]);
    }

    public function write(): void
    {
        [$project, $id] = $this->theIssue();
        $this->attempt(fn () => $this->lookoutIssueActions->write($id, $this->text('stage') ?: null, $this->text('text'), $this->text('next'), $this->text('show') === '1' ? true : null, $this->text('title')), t('Written down.'));
        $this->go('LookoutController', 'issue', $project, ['id' => $id]);
    }

    public function edit(): void
    {
        [$project, $id] = $this->theIssue();
        $this->attempt(function () use ($id): void {
            $monitors = $this->sent('monitors');
            $changes = ['title' => $this->text('title')];
            $chosen = array_map(intval(...), is_array($monitors) ? array_values($monitors) : []);
            sort($chosen);
            if ($chosen !== $this->lookoutIssues->monitorIds($id)) { // sites that are gone don't make it about everything
                $changes['monitor_ids'] = $chosen;
            }
            if ($this->text('starts') !== '') {
                $changes += ['starts_at' => $this->clock($this->text('starts')), 'ends_at' => $this->clock($this->text('ends'))];
            }
            $this->lookoutIssueActions->edit($id, $changes);
        }, t('Saved.'));
        $this->go('LookoutController', 'issue', $project, ['id' => $id]);
    }

    public function correct(): void
    {
        [$project, $id] = $this->theIssue();
        $this->attempt(fn () => $this->lookoutIssueActions->correct($id, $this->number('update'), $this->text('text')), t('Corrected.'));
        $this->go('LookoutController', 'issue', $project, ['id' => $id]);
    }

    public function visible(): void
    {
        [$project, $id] = $this->theIssue();
        $on = $this->text('on') === '1';
        $this->attempt(fn () => $this->lookoutIssueActions->show($id, $on, $this->text('title')), $on ? t('Visitors can read it now.') : t('It is off the page.'));
        $this->go('LookoutController', 'issue', $project, ['id' => $id]);
    }

    public function confirm(): void
    {
        $project = (int) $this->getProject()['id'];
        $this->needs('draft', $project);
        $this->response->html($this->template->render('Lookout:page/issue_remove', ['i' => $this->issueOf($project), 'pid' => $project]));
    }

    public function remove(): void
    {
        [$project, $id] = $this->theIssue();
        $this->attempt(fn () => $this->lookoutIssueActions->remove($id), t('Removed.'));
        $this->go('LookoutController', 'issues', $project);
    }

    public function board(): void
    {
        $project = (int) $this->getProject()['id'];
        $this->needs('board', $project);
        $this->show('board', t('Issues on the board'), ['b' => $this->lookoutIssueActions->board($project), 'laneName' => $this->lookoutLane->name($project)], 'issues');
    }

    public function saveBoard(): void
    {
        $project = $this->posted();
        $stages = $this->sent('stage');
        $this->attempt(fn () => $this->lookoutIssueActions->setBoard($project, $this->text('lane') === '1', is_array($stages) ? $stages : []), t('Saved.'));
        $this->go('LookoutIssueController', 'board', $project);
    }

    /** @return array{int, int} the project and the issue in the form */
    private function theIssue(): array
    {
        $project = $this->posted();

        return [$project, (int) $this->issueOf($project)['id']];
    }

    /** A time typed in the reader's own zone, which Kanboard has set for this request. */
    private function clock(string $typed): int
    {
        $at = preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?\z/', $typed) === 1 ? strtotime($typed) : false;

        return $at === false ? throw new InvalidArgumentException(e('Enter when it starts and when it ends.')) : $at;
    }
}
