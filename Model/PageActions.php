<?php

namespace Kanboard\Plugin\Lookout\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;

/** What a public page shows and what its visitors reported. The page's address, name and domains are Porch's to change. */
final class PageActions extends Base
{
    public const PAGE_SIZE = 50;

    public function page(mixed $id): array
    {
        return $this->view($this->lookoutAccess->page('read', $id));
    }

    /** @param mixed $changes services (the whole list, in order), reports, or both */
    public function update(mixed $id, mixed $changes): array
    {
        $changes = is_array($changes) ? array_filter($changes, static fn (mixed $v): bool => $v !== null) : [];
        $page = $this->lookoutAccess->page('draft', $id);
        if ($changes === [] || array_diff(array_keys($changes), ['services', 'reports']) !== []) {
            throw new InvalidArgumentException('Send services, reports or both.');
        }
        if (isset($changes['services'])) {
            $this->change($id, fn (array $page): array => $this->services($page, $changes['services']));
        }
        if (isset($changes['reports'])) {
            $this->lookoutShown->takeReports($page, (bool) $changes['reports'], fn (callable $keep) => $this->held($id, $keep));
        }

        return $this->view($page);
    }

    /** Shows one more site or job, or changes one that is there. What is left out stays. @param mixed $changes name, group, about, speed, place (1 is first) */
    public function put(mixed $id, mixed $monitor, mixed $changes): array
    {
        $page = $this->lookoutAccess->page('draft', $id);
        $monitor = Take::whole($monitor, 'monitor_id');
        $changes = is_array($changes) ? array_filter($changes, static fn (mixed $v): bool => $v !== null) : [];
        $place = isset($changes['place']) ? Take::whole($changes['place'], 'place') : null;
        $this->change($id, function (array $page, array $now) use ($monitor, $changes, $place): array {
            $at = array_search($monitor, array_column($now, 'monitor_id'), true);
            $one = ['monitor_id' => $monitor] + array_intersect_key($changes, ['name' => 1, 'group' => 1, 'about' => 1, 'speed' => 1]) + ($at === false ? [] : $now[$at]);
            $others = array_values(array_filter($now, static fn (array $s): bool => $s['monitor_id'] !== $monitor));
            array_splice($others, $place === null ? ($at === false ? count($others) : $at) : max(0, $place - 1), 0, [$one]);

            return $this->services($page, $others);
        });

        return $this->view($page);
    }

    /** Takes one site or job off the page. */
    public function drop(mixed $id, mixed $monitor): array
    {
        $page = $this->lookoutAccess->page('draft', $id);
        $monitor = Take::whole($monitor, 'monitor_id');
        $this->change($id, function (array $page, array $now) use ($monitor): array {
            $others = array_values(array_filter($now, static fn (array $s): bool => $s['monitor_id'] !== $monitor));

            return count($others) < count($now) ? $this->services($page, $others) : throw new InvalidArgumentException(e('That is not on the page.'));
        });

        return $this->view($page);
    }

    public function reports(mixed $projectId, mixed $before = 0): array
    {
        $project = $this->lookoutAccess->need('read', $projectId);
        $query = $this->db->table(Reports::TABLE)->eq('project_id', $project)->desc('id')->limit(self::PAGE_SIZE + 1);
        if (Take::whole($before, 'before') > 0) {
            $query->lt('id', (int) $before);
        }
        $rows = $query->findAll();

        return ['reports' => array_map($this->report(...), array_slice($rows, 0, self::PAGE_SIZE)), 'more' => count($rows) > self::PAGE_SIZE];
    }

    /** Says that a report is about this issue, or with null that it is not. */
    public function link(mixed $id, mixed $issue): array
    {
        [$report, $target] = $this->lookoutTurns->take(function () use ($id, $issue): array {
            $report = $this->lookoutAccess->report('show', $id); // the sender sees it at once
            $target = $issue === null || $issue === '' || (int) $issue === 0 ? null : $this->lookoutAccess->issue('read', $issue);
            if ($target !== null && ((int) $target['project_id'] !== (int) $report['project_id'] || $target['kind'] !== 'outage')) {
                throw new InvalidArgumentException(e('Choose an issue of this project.'));
            }
            $this->lookoutReports->link($report, $target);

            return [$report, $target];
        });
        $this->lookoutReports->relate((int) $report['project_id'], (int) $report['task_id'], (int) ($target['task_id'] ?? 0));

        return ['report' => $this->report($this->lookoutReports->find((int) $report['id']))];
    }

    /** What the person who reported it reads at their private link. */
    public function answer(mixed $id, mixed $text, mixed $fixed = false): array
    {
        $report = $this->lookoutAccess->report('show', $id);
        $this->lookoutReports->answer($report, Take::text($text, Reports::REPLY), (bool) $fixed, ($this->lookoutClock)());

        return ['report' => $this->report($this->lookoutReports->find((int) $report['id']))];
    }

    /** Runs $work with the page as it is now, if it may still be changed. Nobody publishes it before that is done. */
    private function held(mixed $id, callable $work): void
    {
        $this->lookoutTurns->take(function () use ($id, $work): void {
            $this->lookoutShown->hold($id);
            $work($this->lookoutAccess->page('draft', $id));
        });
    }

    /** @param callable(array, list<array>): list<array> $work gets the page and the list as view() gives it */
    private function change(mixed $id, callable $work): void
    {
        $this->held($id, fn (array $page) => $this->lookoutShown->change($page, function (array $now) use ($page, $work): array {
            $services = $work($page, array_map(self::service(...), $now));
            if ($services === [] && $page['published_at'] !== null) {
                throw new InvalidArgumentException(e('Visitors read this page now. Leave at least one site or job, or take the page down first.'));
            }

            return $services;
        }));
    }

    private static function service(array $s): array
    {
        return ['monitor_id' => (int) $s['monitor_id'], 'key' => $s['public_key'], 'name' => $s['name'], 'group' => $s['team'], 'about' => $s['about'], 'speed' => (int) $s['speed'] === 1];
    }

    /** @return list<array{monitor_id: int, name: string, team: string, about: string, speed: int}> */
    private function services(array $page, mixed $sent): array
    {
        if (!is_array($sent) || count($sent) > Shown::MOST) {
            throw new InvalidArgumentException(e('A page shows up to %d sites and jobs.', Shown::MOST));
        }
        $known = array_map(intval(...), array_column($this->lookoutMonitors->forProject((int) $page['project_id']), 'id'));
        $services = [];
        foreach (array_values($sent) as $one) {
            $id = is_array($one) && (is_int($one['monitor_id'] ?? null) || ctype_digit((string) ($one['monitor_id'] ?? ''))) ? (int) $one['monitor_id'] : 0;
            if (!in_array($id, $known, true) || isset($services[$id])) {
                throw new InvalidArgumentException(e('Choose monitors of this project, each once.'));
            }
            $services[$id] = [
                'monitor_id' => $id, 'name' => Take::line($one['name'] ?? null, Shown::NAME, e('Give each one a public name of up to %d characters.', Shown::NAME)),
                'team' => self::maybe($one['group'] ?? '', Shown::TEAM), 'about' => self::maybe($one['about'] ?? '', Shown::ABOUT), 'speed' => (int) (bool) ($one['speed'] ?? true),
            ];
        }

        return array_values($services);
    }

    private static function maybe(mixed $value, int $most): string
    {
        return $value === '' || $value === null ? '' : Take::line($value, $most, e('Keep it under %d characters.', $most));
    }

    private function view(array $page): array
    {
        $settings = $this->lookoutShown->settings((int) $page['id']);

        return [
            'page_id' => (int) $page['id'], 'project_id' => (int) $page['project_id'], 'published' => $page['published_at'] !== null, 'address' => $this->container['porchPages']->address($page),
            'services' => array_map(self::service(...), $this->lookoutShown->services($page)),
            'reports' => $settings['reports'],
        ];
    }

    private function report(array $r): array
    {
        $issue = $r['issue_id'] === null ? null : $this->lookoutIssues->find((int) $r['issue_id']);

        return [
            'id' => (int) $r['id'], 'page_id' => (int) $r['page_id'], 'about' => $r['about'], 'monitor_id' => $r['monitor_id'] === null ? null : (int) $r['monitor_id'], 'at' => Take::iso($r['at']), 'state' => $this->lookoutReports->state($r, $issue),
            'issue_id' => $issue === null ? null : (int) $issue['id'], 'task_id' => $r['task_id'] === null ? null : (int) $r['task_id'], 'reply' => $r['reply'], 'replied_at' => Take::iso($r['replied_at']),
        ];
    }
}
