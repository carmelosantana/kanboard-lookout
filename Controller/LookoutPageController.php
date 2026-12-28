<?php

namespace Kanboard\Plugin\Lookout\Controller;

use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;

/** What a public page shows, and what becomes of the reports it takes. */
final class LookoutPageController extends BaseController
{
    use Pages;

    public function page(array $typed = [], string $wrong = ''): void
    {
        $project = (int) $this->getProject()['id'];
        $this->needs('draft', $project);
        $page = $this->pageOf($project);
        $now = $this->lookoutPageActions->page((int) $page['id']);
        $chosen = array_column($now['services'], null, 'monitor_id');
        $rows = [];
        foreach ($this->lookoutMonitors->forProject($project) as $m) {
            $id = (int) $m['id'];
            $s = $chosen[$id] ?? null;
            $rows[] = ['m' => $m, 'place' => $s === null ? 1000 + count($rows) : array_search($id, array_keys($chosen), true)] + ($typed['rows'][$id] ?? ['shown' => $s !== null, 'name' => $s['name'] ?? $m['name'], 'group' => $s['group'] ?? '', 'about' => $s['about'] ?? '', 'speed' => $s['speed'] ?? true]);
        }
        usort($rows, static fn (array $a, array $b): int => $a['place'] <=> $b['place']);
        $this->show('public', t('What visitors see'), ['p' => $page, 'now_' => $now, 'rows' => $rows, 'wrong' => $wrong, 'reports' => $typed['reports'] ?? $now['reports'], 'refusal' => $this->lookoutIntake->refusal(), 'publishable' => $this->lookoutShown->refusal($page) === null], 'issues');
    }

    public function save(): void
    {
        $project = $this->posted();
        $id = (int) $this->pageOf($project)['id'];
        $list = fn (string $name): array => is_array($this->sent($name)) ? array_filter($this->sent($name), is_scalar(...)) : [];
        [$shown, $names, $groups, $abouts, $speeds, $places] = array_map($list, ['shown', 'name', 'group', 'about', 'speed', 'position']);
        $rows = [];
        foreach (array_keys($names) as $m) {
            $rows[(int) $m] = ['shown' => isset($shown[$m]), 'name' => (string) $names[$m], 'group' => (string) ($groups[$m] ?? ''), 'about' => (string) ($abouts[$m] ?? ''), 'speed' => isset($speeds[$m])];
        }
        uksort($rows, static fn (int $a, int $b): int => [(int) ($places[$a] ?? 0), $a] <=> [(int) ($places[$b] ?? 0), $b]);
        $services = [];
        foreach ($rows as $m => $row) {
            if ($row['shown']) {
                $services[] = ['monitor_id' => $m] + array_diff_key($row, ['shown' => 1]);
            }
        }
        $reports = $this->text('reports') === '1';
        $changes = ['services' => $services] + ($reports !== $this->lookoutPageActions->page($id)['reports'] ? ['reports' => $reports] : []);
        try {
            $this->guard(fn () => $this->lookoutPageActions->update($id, $changes));
        } catch (InvalidArgumentException $e) {
            $this->page(['rows' => $rows, 'reports' => $reports], $e->getMessage());

            return;
        }
        $this->flash->success(t('Saved.'));
        $this->go('LookoutPageController', 'page', $project, ['id' => $id]);
    }

    public function link(): void
    {
        [$project, $report] = $this->theReport();
        $this->attempt(fn () => $this->lookoutPageActions->link($report, $this->number('issue')), t('Saved.'));
        $this->go('LookoutController', 'reports', $project);
    }

    public function answer(): void
    {
        [$project, $report] = $this->theReport();
        $this->attempt(fn () => $this->lookoutPageActions->answer($report, $this->text('text'), $this->text('fixed') === '1'), t('They can read it at their private link.'));
        $this->go('LookoutController', 'reports', $project);
    }

    private function pageOf(int $project): array
    {
        $page = $this->lookoutShown->find($this->number('id'));
        if ($page === null || (int) $page['project_id'] !== $project) {
            throw new AccessForbiddenException();
        }

        return $page;
    }

    /** @return array{int, int} */
    private function theReport(): array
    {
        $project = $this->posted();
        $report = $this->lookoutReports->find($this->number('report'));
        if ($report === null || (int) $report['project_id'] !== $project) {
            throw new AccessForbiddenException();
        }

        return [$project, (int) $report['id']];
    }
}
