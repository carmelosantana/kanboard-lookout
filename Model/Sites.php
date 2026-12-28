<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lookout\Net\AddressGuard;

/** The websites Footfall already knows. They are watched without anyone typing them again. */
final class Sites extends Base
{
    private const EVERY = 300;
    /** Seconds to look up the names of a project's new sites. */
    private const LOOKUP = 5;
    /** Seconds before a site that was refused is tried again. */
    private const RETRY = 900;

    /**
     * Adds what is new and follows a site that moved. A run that ends early is continued by the next one, after the
     * project it was at, and what was refused waits before it is tried again. So slow names hold up nobody else.
     */
    public function sync(int $now, int $deadline): void
    {
        if (!isset($this->container['footfallSites']) || $this->lookoutSettings->stoppedAt('adding') > 0) {
            return;
        }
        $ids = array_map(static fn (array $p): int => (int) $p['id'], $this->projectModel->getAllByStatus(1));
        rsort($ids); // downwards, so a project made since the last run waits until all older ones had their turn
        $last = $after = $this->lookoutSettings->kept('sites_after');
        foreach ([...array_filter($ids, static fn (int $id): bool => $id < $after), ...array_filter($ids, static fn (int $id): bool => $id >= $after)] as $id) {
            $done = $this->syncProject($id, $now, $deadline);
            if ($done !== true) {
                $this->lookoutSettings->keep('sites_after', $done === false ? $id : $last);

                return;
            }
            $last = $id;
        }
    }

    /** @return ?bool whether there was time for all of it, or null when there was none left to begin */
    private function syncProject(int $project, int $now, int $deadline): ?bool
    {
        $settings = $this->lookoutSettings->project($project);
        if (!$settings['footfall']) {
            return true;
        }
        $refused = $settings['refused'];
        $retry = $now >= $settings['retry'];
        $sites = $this->found($project);
        $new = array_filter($sites, static fn (array $s): bool => in_array($s['state'], ['moved', 'ready', 'refused'], true) && ($retry || !isset($refused[$s['id']])));
        if ($new !== [] && ($this->lookoutClock)() >= $deadline) {
            return null;
        }
        if ($new !== []) {
            $this->lookoutResolver->begin(min((float) $deadline, microtime(true) + self::LOOKUP), AddressGuard::names(array_map(static fn (array $s): string => 'https://' . $s['domain'], $new)));
        }
        $done = true;
        foreach ($new as $site) {
            if (($this->lookoutClock)() >= $deadline) {
                $done = false;
                break;
            }
            unset($refused[$site['id']]);
            if ($site['state'] === 'moved') {
                $target = $this->lookoutGuard->check('https://' . $site['domain'] . '/');
                if ($target['ok']) {
                    $this->lookoutMonitors->move($site['monitor'], $target['url'], $target['host'], $now);
                    $this->lookoutIncidents->end($site['monitor'], $now);
                } else {
                    $refused[$site['id']] = $target['why'];
                }
            } else {
                $added = $this->add($project, $site, $now);
                if (isset($added['refused'])) {
                    $refused[$site['id']] = $added['refused'];
                }
            }
        }
        $this->lookoutResolver->end();
        $refused = array_intersect_key($refused, array_column($sites, null, 'id'));
        $changes = ($refused !== $settings['refused'] ? ['refused' => $refused] : []) + ($refused !== [] && $new !== [] ? ['retry' => $now + self::RETRY] : []);
        if ($changes !== []) {
            $this->lookoutSettings->saveProject($project, $changes);
        }

        return $done;
    }

    /**
     * Footfall's websites in this project and what became of each.
     *
     * @return list<array{id: int, name: string, domain: string, state: 'watched'|'moved'|'removed'|'refused'|'ready', why: ?string, monitor: ?array}>
     */
    public function found(int $projectId): array
    {
        if (!isset($this->container['footfallSites'])) {
            return [];
        }
        $settings = $this->lookoutSettings->project($projectId);
        $monitors = array_filter($this->lookoutMonitors->forProject($projectId), static fn (array $m): bool => $m['kind'] === 'web');
        $found = [];
        // Footfall counts the visits of Porch's public pages as sites. Watching our own status page would say nothing.
        $own = isset($this->container['porchVisits']) ? $this->container['porchVisits']->sites() : [];
        foreach ($this->container['footfallSites']->forProject($projectId) as $site) {
            $domain = strtolower(trim((string) $site['domain']));
            if ($domain === '' || ($site['kind'] ?? 'web') !== 'web' || in_array((int) $site['id'], $own, true)) {
                continue;
            }
            $id = (int) $site['id'];
            $mine = array_find($monitors, static fn (array $m): bool => $m['source'] === 'footfall' && (int) $m['source_id'] === $id);
            $same = $mine ?? array_find($monitors, static fn (array $m): bool => self::bare($m['host']) === self::bare($domain));
            $state = match (true) {
                $mine !== null && self::bare($mine['host']) !== self::bare($domain) => 'moved',
                $same !== null => 'watched',
                in_array($id, $settings['left'], true) => 'removed',
                isset($settings['refused'][$id]) => 'refused',
                default => 'ready',
            };
            $found[] = ['id' => $id, 'name' => $site['name'], 'domain' => $domain, 'state' => $state, 'why' => $state === 'refused' ? $settings['refused'][$id] : null, 'monitor' => $same];
        }

        return $found;
    }

    /** A person removed it, so it stays away until a person brings it back. */
    public function forget(array $monitor): void
    {
        if ($monitor['source'] === 'footfall') {
            $left = $this->lookoutSettings->project((int) $monitor['project_id'])['left'];
            $this->lookoutSettings->saveProject((int) $monitor['project_id'], ['left' => array_values(array_unique([...$left, (int) $monitor['source_id']]))]);
        }
    }

    /** @return array{id: int}|array{refused: string, id?: int} */
    public function watch(int $projectId, int $siteId, int $now, int $user = 0): array
    {
        $site = array_find($this->found($projectId), static fn (array $s): bool => $s['id'] === $siteId);
        if ($site === null) {
            return ['refused' => 'invalid'];
        }
        $left = $this->lookoutSettings->project($projectId)['left'];
        $this->lookoutSettings->saveProject($projectId, ['left' => array_values(array_diff($left, [$siteId]))]);

        return $this->add($projectId, $site, $now, $user);
    }

    private function add(int $projectId, array $site, int $now, int $user = 0): array
    {
        $with = ['name' => $site['name'], 'every' => self::EVERY, 'source' => 'footfall', 'source_id' => $site['id'], 'user' => $user];
        $added = $this->lookoutMonitors->add($projectId, $site['domain'], $now, $with);
        // Footfall counts www as the same site, and some sites only have that one.
        return ($added['refused'] ?? '') === 'dns' && !str_starts_with($site['domain'], 'www.') ? $this->lookoutMonitors->add($projectId, 'www.' . $site['domain'], $now, $with) : $added;
    }

    private static function bare(string $host): string
    {
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
