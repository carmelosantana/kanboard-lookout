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

    /** Adds what is new and follows a site that moved. */
    public function sync(int $now, int $deadline): void
    {
        if (!isset($this->container['footfallSites']) || $this->lookoutSettings->stoppedAt('adding') > 0) {
            return;
        }
        foreach ($this->projectModel->getAllByStatus(1) as $project) {
            $settings = $this->lookoutSettings->project((int) $project['id']);
            if (!$settings['footfall']) {
                continue;
            }
            $refused = [];
            $sites = $this->found((int) $project['id']);
            $new = array_filter($sites, static fn (array $s): bool => in_array($s['state'], ['moved', 'ready', 'refused'], true));
            if ($new !== []) {
                $this->lookoutResolver->begin(min((float) $deadline, microtime(true) + self::LOOKUP), AddressGuard::names(array_map(static fn (array $s): string => 'https://' . $s['domain'], $new)));
            }
            foreach ($sites as $site) {
                if (($this->lookoutClock)() >= $deadline) {
                    $this->lookoutResolver->end();

                    return; // the next run goes on
                }
                if ($site['state'] === 'moved') {
                    $target = $this->lookoutGuard->check('https://' . $site['domain'] . '/');
                    if ($target['ok']) {
                        $this->lookoutMonitors->move($site['monitor'], $target['url'], $target['host'], $now);
                        $this->lookoutIncidents->end($site['monitor'], $now);
                    }
                } elseif (in_array($site['state'], ['ready', 'refused'], true)) {
                    $added = $this->add((int) $project['id'], $site, $now);
                    if (isset($added['refused'])) {
                        $refused[$site['id']] = $added['refused'];
                    }
                }
            }
            $this->lookoutResolver->end();
            if ($refused !== $settings['refused']) {
                $this->lookoutSettings->saveProject((int) $project['id'], ['refused' => $refused]);
            }
        }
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
        foreach ($this->container['footfallSites']->forProject($projectId) as $site) {
            $domain = strtolower(trim((string) $site['domain']));
            if ($domain === '' || ($site['kind'] ?? 'web') !== 'web') {
                continue;
            }
            $id = (int) $site['id'];
            $own = array_find($monitors, static fn (array $m): bool => $m['source'] === 'footfall' && (int) $m['source_id'] === $id);
            $same = $own ?? array_find($monitors, static fn (array $m): bool => self::bare($m['host']) === self::bare($domain));
            $state = match (true) {
                $own !== null && self::bare($own['host']) !== self::bare($domain) => 'moved',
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
