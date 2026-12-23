<?php

namespace Kanboard\Plugin\Lookout\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use Kanboard\Plugin\Lookout\Net\AddressGuard;

/** The server's limits and kill switches, and each project's choices. */
final class Settings extends Base
{
    /** Each holds the time it was turned off, so the page can say since when. */
    public const SWITCHES = ['checks', 'alerts', 'beats', 'adding', 'writes', 'private', 'task', 'email', 'hook'];

    /** name => [default, lowest, highest] */
    public const LIMITS = [
        'per_project' => [50, 1, 500], 'per_server' => [200, 1, 5000], 'per_minute' => [100, 1, 1000], 'alerts_hour' => [20, 1, 200],
        'keep_checks' => [14, 2, 90], 'keep_hours' => [90, 14, 400], 'keep_days' => [400, 90, 1500],
    ];

    /**
     * A project's choices and their defaults. `hook` is a Vault reference, never an address, and `hook_by` who lent it. `left` holds Footfall sites a
     * person took off the list, `refused` the ones that could not be added and why.
     */
    public const PROJECT = ['footfall' => true, 'task' => true, 'email' => false, 'hook' => '', 'hook_by' => 0, 'stopped' => 0, 'left' => [], 'refused' => []];

    /** When the switch was turned off, or 0. Read past Kanboard's cache: a long run must notice. */
    public function stoppedAt(string $switch): int
    {
        return (int) $this->db->table('settings')->eq('option', 'lookout_stop_' . $switch)->findOneColumn('value');
    }

    public function stop(string $switch, bool $stop, int $now): void
    {
        if (!in_array($switch, self::SWITCHES, true)) {
            throw new InvalidArgumentException('Unknown switch.');
        }
        if ($stop === ($this->stoppedAt($switch) > 0)) {
            return;
        }
        $this->configModel->save(['lookout_stop_' . $switch => $stop ? $now : 0, 'lookout_back_' . $switch => $stop ? 0 : $now]);
        if (!$stop && in_array($switch, ['checks', 'beats'], true)) {
            $this->forgiveBeats($now);
        }
    }

    /** When the switch was last turned back on. */
    public function backAt(string $switch): int
    {
        return (int) $this->db->table('settings')->eq('option', 'lookout_back_' . $switch)->findOneColumn('value');
    }

    /** Jobs could not reach us, so their silence says nothing: each gets a full turn from now. */
    public function forgiveBeats(int $now, int $projectId = 0): void
    {
        $this->db->execute("UPDATE lookout_monitors SET next_at = ? + every_s + grace_s WHERE kind = 'beat' AND next_at < ? + every_s + grace_s" . ($projectId > 0 ? ' AND project_id = ?' : ''), $projectId > 0 ? [$now, $now, $projectId] : [$now, $now]);
    }

    /** A small value the engine keeps between runs, read past the cache. */
    public function kept(string $name): int
    {
        return (int) $this->db->table('settings')->eq('option', 'lookout_' . $name)->findOneColumn('value');
    }

    public function keep(string $name, int $value): void
    {
        $this->configModel->save(['lookout_' . $name => $value]);
    }

    public function limit(string $name): int
    {
        [$default, $low, $high] = self::LIMITS[$name];
        $value = $this->configModel->get('lookout_' . $name, '');

        return $value === '' ? $default : max($low, min($high, (int) $value));
    }

    /** @param array<string, mixed> $values */
    public function saveLimits(array $values): void
    {
        $clean = [];
        foreach (self::LIMITS as $name => [, $low, $high]) {
            if (isset($values[$name]) && is_numeric($values[$name])) {
                $clean['lookout_' . $name] = max($low, min($high, (int) $values[$name]));
            }
        }
        if ($clean !== []) {
            $this->configModel->save($clean);
        }
    }

    /** Private ranges an administrator opened. None while that switch is off. @return list<string> */
    public function ranges(): array
    {
        return $this->stoppedAt('private') > 0 ? [] : $this->savedRanges();
    }

    /** @return list<string> */
    public function savedRanges(): array
    {
        return array_values(array_filter(self::words((string) $this->configModel->get('lookout_ranges', '')), AddressGuard::isPrivateRange(...)));
    }

    /** Addresses of this server that it can't see itself, such as the public one of its router. @return list<string> */
    public function ownAddresses(): array
    {
        return self::words((string) $this->configModel->get('lookout_own', ''));
    }

    /** Saves both lists, or returns the field and the first entry that is wrong. @return array{string, string}|null */
    public function saveAddresses(string $ranges, string $own): ?array
    {
        $ranges = self::words($ranges);
        $own = self::words($own);
        foreach ($ranges as $range) {
            if (!AddressGuard::isPrivateRange($range)) {
                return ['ranges', $range];
            }
        }
        foreach ($own as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                return ['own', $address];
            }
        }
        $this->configModel->save(['lookout_ranges' => implode(' ', $ranges), 'lookout_own' => implode(' ', $own)]);

        return null;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return array_values(array_unique(array_filter(preg_split('/[\s,]+/', trim($text)) ?: [])));
    }

    public function agentsMayPause(): bool
    {
        return (int) $this->configModel->get('lookout_agents_pause', 0) === 1;
    }

    /** @return array{footfall: bool, task: bool, email: bool, hook: string, hook_by: int, stopped: int, left: list<int>, refused: array<int, string>} */
    public function project(int $projectId): array
    {
        $saved = json_decode((string) $this->db->table('lookout_projects')->eq('project_id', $projectId)->findOneColumn('settings'), true);

        return array_replace(self::PROJECT, array_intersect_key(is_array($saved) ? $saved : [], self::PROJECT));
    }

    /** Whether this project's sites may be asked right now. Read before every request, past the cache. */
    public function mayCheck(int $projectId): bool
    {
        return $this->stoppedAt('checks') === 0 && $this->db->table('projects')->eq('id', $projectId)->eq('is_active', 1)->exists() && $this->project($projectId)['stopped'] === 0;
    }

    /** Only these choices change, even when someone else saves others at the same moment. */
    public function saveProject(int $projectId, array $changes): void
    {
        $this->lookoutTurns->take(fn () => $this->write($projectId, $changes));
    }

    private function write(int $projectId, array $changes): void
    {
        $settings = $this->project($projectId);
        foreach (self::PROJECT as $name => $default) {
            if (array_key_exists($name, $changes)) {
                $settings[$name] = match (gettype($default)) {
                    'boolean' => (bool) $changes[$name],
                    'integer' => (int) $changes[$name],
                    'array' => (array) $changes[$name],
                    default => (string) $changes[$name],
                };
            }
        }
        $json = json_encode($settings, JSON_THROW_ON_ERROR);
        $table = $this->db->table('lookout_projects');
        if (!$table->eq('project_id', $projectId)->exists()) {
            $this->db->table('lookout_projects')->insert(['project_id' => $projectId, 'settings' => $json]);
        } else {
            $this->db->table('lookout_projects')->eq('project_id', $projectId)->update(['settings' => $json]);
        }
    }
}
