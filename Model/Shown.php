<?php

namespace Kanboard\Plugin\Lookout\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use Throwable;

/** What the project's public pages show, and under which names. The pages themselves are Porch's; without it there are none. */
final class Shown extends Base
{
    public const TABLE = 'lookout_shown';
    public const KIND = 'uptime';
    public const MOST = 60;
    public const NAME = 80;
    public const TEAM = 60;
    public const ABOUT = 160;
    /** `form` is Packet's id for this page's reports. It is never on the page. */
    private const SETTINGS = ['reports' => false, 'form' => ''];

    /** Something changed, so nothing old is served. */
    public function refresh(int $project): void
    {
        foreach ($this->pages($project) as $page) {
            $this->container['porchPages']->forget((int) $page['id']);
        }
    }

    /** @return list<array> Porch's pages of our kind */
    public function pages(int $project): array
    {
        return isset($this->container['porchPages']) ? $this->container['porchPages']->ofProject($project, self::KIND) : [];
    }

    public function find(int $id): ?array
    {
        $page = isset($this->container['porchPages']) ? $this->container['porchPages']->find($id) : null;

        return $page !== null && $page['kind'] === self::KIND ? $page : null;
    }

    /** Holds the page until the turn ends, so that nobody publishes it before the change is in. Only inside a turn. */
    public function hold(mixed $id): void
    {
        if (isset($this->container['porchPages']) && is_numeric($id)) {
            $this->container['porchPages']->hold((int) $id);
        }
    }

    /** The services of a page in their order, each with its monitor. @return list<array> */
    public function services(array $page): array
    {
        $rows = $this->db->table(self::TABLE)->eq('page_id', $page['id'])->asc('position')->asc('monitor_id')->findAll();
        $monitors = $rows === [] ? [] : array_column($this->db->table(Monitors::TABLE)->in('id', array_column($rows, 'monitor_id'))->eq('project_id', $page['project_id'])->findAll(), null, 'id');

        return array_values(array_filter(array_map(static fn (array $r): array => $r + ['monitor' => $monitors[$r['monitor_id']] ?? null], $rows), static fn (array $r): bool => $r['monitor'] !== null));
    }

    /**
     * Replaces the list by what $work makes of the present one. Nobody else changes it in between. A service that stays
     * keeps its public key, so links and badges go on working.
     *
     * @param callable(list<array>): list<array> $work
     */
    public function change(array $page, callable $work): void
    {
        $this->lookoutTurns->take(function () use ($page, $work): void {
            $services = $work($this->services($page));
            $keys = array_column($this->db->table(self::TABLE)->eq('page_id', $page['id'])->findAll(), 'public_key', 'monitor_id');
            $this->db->table(self::TABLE)->eq('page_id', $page['id'])->remove();
            foreach ($services as $i => $service) {
                $this->db->table(self::TABLE)->insert($service + ['page_id' => $page['id'], 'public_key' => $keys[$service['monitor_id']] ?? Issues::key(), 'position' => $i]);
            }
        });
        $this->refresh((int) $page['project_id']);
    }

    /** @return array{reports: bool, form: string} */
    public function settings(int $id): array
    {
        $saved = json_decode((string) $this->db->table('lookout_pages')->eq('page_id', $id)->findOneColumn('settings'), true);

        return array_replace(self::SETTINGS, array_intersect_key(is_array($saved) ? $saved : [], self::SETTINGS));
    }

    /**
     * Turns the report form on or off. Packet keeps the form, and so the project's other limits on it.
     *
     * @param callable(callable(): void): void $commit runs what it gets, if this may still be done
     */
    public function takeReports(array $page, bool $on, callable $commit): void
    {
        $settings = $this->settings((int) $page['id']);
        if ($on) {
            $why = $this->lookoutIntake->refusal();
            if ($why !== null) {
                throw new InvalidArgumentException($why);
            }
            $project = (int) $page['project_id'];
            $settings['form'] = $this->lookoutIntake->open($project, $page['title'], $this->lookoutLane->place($project), $settings['form']);
        }
        // Packet has its own transactions, so its form is ready before and closed after. A form nobody shows takes nothing.
        try {
            $commit(fn () => $this->keep($page, ['reports' => $on] + $settings));
        } catch (Throwable $e) {
            if ($on && !$this->settings((int) $page['id'])['reports']) {
                $this->lookoutIntake->close($settings['form']);
            }
            throw $e;
        }
        if (!$on && $settings['form'] !== '') {
            $this->lookoutIntake->close($settings['form']);
        }
    }

    public function keep(array $page, array $settings): void
    {
        $json = json_encode($settings, JSON_THROW_ON_ERROR);
        if ($this->db->table('lookout_pages')->eq('page_id', $page['id'])->exists()) {
            $this->db->table('lookout_pages')->eq('page_id', $page['id'])->update(['settings' => $json]);
        } else {
            $this->db->table('lookout_pages')->insert(['page_id' => $page['id'], 'project_id' => $page['project_id'], 'settings' => $json]);
        }
        $this->refresh((int) $page['project_id']);
    }

    /** Porch says what happened to a page. */
    public function changed(array $page, string $what): void
    {
        if ($what === 'created') {
            $this->keep($page, self::SETTINGS);
        }
        if ($what === 'removed') {
            $form = $this->settings((int) $page['id'])['form'];
            if ($form !== '') {
                $this->lookoutIntake->close($form);
            }
            foreach ([self::TABLE, 'lookout_pages', Reports::TABLE] as $table) {
                $this->db->table($table)->eq('page_id', $page['id'])->remove();
            }
        }
    }

    /** @return ?string why the page can't be published yet */
    public function refusal(array $page): ?string
    {
        return $this->services($page) === [] ? e('Choose at least one site or job to show.') : null;
    }
}
