<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lookout\Engine\Judge;
use Kanboard\Plugin\Lookout\Net\Probe;

/** What is watched. Callers have checked who may ask; this checks what they ask for. */
final class Monitors extends Base
{
    public const TABLE = 'lookout_monitors';
    public const EVERY = [60, 300, 900, 3600];
    public const PASTE = 20;
    public const NAME = 80;
    private const OPTIONS = ['method' => 'GET', 'expect' => '200-399', 'timeout' => 10, 'text' => '', 'headers' => [], 'lent' => []];

    /**
     * Adds one site from "address" or "address | name".
     *
     * @param array{name?: string, every?: int, source?: string, source_id?: int, user?: int} $with
     * @return array{id: int}|array{refused: string, id?: int} a reason from Probe::ERRORS, or watched, full, server_full, stopped
     */
    public function add(int $projectId, string $line, int $now, array $with = []): array
    {
        if ($this->lookoutSettings->stoppedAt('adding') > 0) {
            return ['refused' => 'stopped'];
        }
        [$address, $name] = array_map('trim', explode('|', $line, 2)) + [1 => ''];
        $url = self::address($address);
        $target = $url === null ? ['ok' => false, 'why' => 'invalid'] : $this->lookoutGuard->check($url);
        if (!$target['ok']) {
            return ['refused' => $target['why']];
        }
        return $this->insert($projectId, [
            'kind' => 'web',
            'name' => Probe::clean(($with['name'] ?? '') !== '' ? $with['name'] : ($name !== '' ? $name : $target['host']), self::NAME),
            'url' => $target['url'],
            'host' => $target['host'],
            'every_s' => in_array($with['every'] ?? null, self::EVERY, true) ? $with['every'] : 60,
        ], $now, $with);
    }

    /** Adds a job that calls us. The token is returned once and only its hash is kept. @return array{id: int, token: string}|array{refused: string} */
    public function addBeat(int $projectId, string $name, int $every, int $grace, int $now, int $user = 0): array
    {
        if ($this->lookoutSettings->stoppedAt('adding') > 0) {
            return ['refused' => 'stopped'];
        }
        $name = Probe::clean($name, self::NAME);
        if ($name === '') {
            return ['refused' => 'name'];
        }
        $token = self::token();
        $made = $this->insert($projectId, [
            'kind' => 'beat', 'name' => $name, 'url' => '', 'host' => '',
            'every_s' => max(60, min(31 * 86400, $every)), 'grace_s' => max(60, min(7 * 86400, $grace)), 'beat_hash' => hash('sha256', $token),
        ], $now, ['user' => $user]);

        return isset($made['id']) ? $made + ['token' => $token] : $made;
    }

    public function newToken(array $monitor): string
    {
        $token = self::token();
        $this->update($monitor, ['beat_hash' => hash('sha256', $token)]);

        return $token;
    }

    public function find(int $id): ?array
    {
        return $this->db->table(self::TABLE)->eq('id', $id)->findOne() ?: null;
    }

    public function byToken(string $token): ?array
    {
        return preg_match('/^[a-f0-9]{64}$/D', $token) === 1
            ? ($this->db->table(self::TABLE)->eq('beat_hash', hash('sha256', $token))->findOne() ?: null) : null;
    }

    /** @return list<array> */
    public function forProject(int $projectId): array
    {
        return $this->db->table(self::TABLE)->eq('project_id', $projectId)->asc('name')->asc('id')->findAll();
    }

    public function update(array $monitor, array $values): void
    {
        $this->db->table(self::TABLE)->eq('id', $monitor['id'])->update($values);
    }

    /** Follows a site to its new address. Its headers were lent for the old one and stay behind. */
    public function move(array $monitor, string $url, string $host, int $now): void
    {
        $this->update($monitor, [
            'url' => $url, 'host' => $host, 'options' => json_encode(['headers' => [], 'lent' => []] + self::options($monitor), JSON_THROW_ON_ERROR),
            'state' => 'new', 'state_since' => $now, 'next_at' => $now, 'error' => null, 'checked_at' => null, 'cert_until' => null,
        ]);
    }

    /** A person's edits. Returns why one is refused, or null when all are saved. */
    public function edit(array $monitor, array $changes, int $user = 0): ?string
    {
        $values = [];
        $options = self::options($monitor);
        if (isset($changes['name'])) {
            $values['name'] = Probe::clean((string) $changes['name'], self::NAME);
            if ($values['name'] === '') {
                return 'name';
            }
        }
        if (isset($changes['every'])) {
            if (!in_array((int) $changes['every'], self::EVERY, true) && $monitor['kind'] === 'web') {
                return 'every';
            }
            $values['every_s'] = max(60, min(31 * 86400, (int) $changes['every']));
        }
        if (isset($changes['grace'])) {
            $values['grace_s'] = max(60, min(7 * 86400, (int) $changes['grace']));
        }
        if (isset($changes['method'])) {
            $options['method'] = $changes['method'] === 'HEAD' ? 'HEAD' : 'GET';
        }
        if (isset($changes['timeout'])) {
            $options['timeout'] = max(1, min(30, (int) $changes['timeout']));
        }
        if (isset($changes['expect'])) {
            $options['expect'] = str_replace(' ', '', (string) $changes['expect']);
            if (preg_match('/^[1-5]\d\d(-[1-5]\d\d)?(,[1-5]\d\d(-[1-5]\d\d)?){0,9}$/D', $options['expect']) !== 1) {
                return 'expect';
            }
        }
        if (isset($changes['text'])) {
            $options['text'] = trim((string) $changes['text']);
            if (strlen($options['text']) > 256 || !mb_check_encoding($options['text'], 'UTF-8')) {
                return 'text';
            }
        }
        if (isset($changes['headers'])) {
            $by = $options['lent']['by'] ?? [];
            $options['headers'] = $options['lent'] = [];
            foreach ((array) $changes['headers'] as $name => $ref) {
                $name = (string) $name;
                $ref = (string) $ref;
                if (preg_match('/^[A-Za-z0-9-]{1,64}$/D', $name) !== 1 || in_array(strtolower($name), ['host', 'content-length', 'transfer-encoding', 'connection'], true) || !Secrets::isRef($ref)) {
                    return 'headers';
                }
                if (!str_starts_with($monitor['url'], 'https://')) {
                    return 'headers_http';
                }
                // What is in use here already may stay. Anything new has to be this person's to lend.
                $lent = Secrets::lent($monitor, $name, $ref);
                $why = $lent ? null : $this->lookoutSecrets->refusal($user, $ref);
                if ($why !== null) {
                    return $why;
                }
                $options['headers'][$name] = $ref;
                $options['lent'] = ['to' => Secrets::site($monitor['url']), 'by' => [$name => $lent ? $by[$name] : $user] + ($options['lent']['by'] ?? [])];
            }
            if (count($options['headers']) > 3) {
                return 'headers';
            }
        }
        // A page that repeats its headers would answer guesses at one, so a new text is for who may read them all.
        if ($options['text'] !== '' && $options['text'] !== self::options($monitor)['text']) {
            foreach ($options['headers'] as $ref) {
                if ($this->lookoutSecrets->refusal($user, $ref) !== null) {
                    return 'vault_text';
                }
            }
        }
        $this->update($monitor, $values + ['options' => json_encode($options, JSON_THROW_ON_ERROR)]);

        return null;
    }

    public function remove(array $monitor, int $user, int $now): void
    {
        $this->db->startTransaction();
        $this->lookoutEvents->add($monitor, 'removed', $monitor['name'], $now, $user);
        $this->db->table(self::TABLE)->eq('id', $monitor['id'])->remove();
        $this->db->closeTransaction();
    }

    /** `lent` says for which site the headers are and who lent each. @return array{method: string, expect: string, timeout: int, text: string, headers: array<string, string>, lent: array{}|array{to: string, by: array<string, int>}} */
    public static function options(array $monitor): array
    {
        $saved = json_decode((string) $monitor['options'], true);

        return array_replace(self::OPTIONS, array_intersect_key(is_array($saved) ? $saved : [], self::OPTIONS));
    }

    /**
     * What a person sees now. A stored "up" only counts while checks still run, so this may say "unchecked".
     *
     * @return 'paused'|'unchecked'|'maintenance'|'new'|'up'|'again'|'down'
     */
    public static function status(array $monitor, int $now, bool $stopped = false): string
    {
        return match (true) {
            $monitor['paused_at'] !== null => 'paused',
            $stopped => 'unchecked',
            $monitor['kind'] === 'web' && $now > (int) $monitor['next_at'] + 2 * max(60, (int) $monitor['every_s']) => 'unchecked',
            in_array($monitor['error'], Judge::REFUSED, true) => 'unchecked',
            (int) $monitor['held_until'] > $now => 'maintenance',
            default => $monitor['state'],
        };
    }

    /** A typed address as a full URL, or null. The guard still judges it. */
    public static function address(string $typed): ?string
    {
        $typed = trim($typed);
        if ($typed === '' || preg_match('/\s/', $typed) === 1) {
            return null;
        }
        $url = preg_match('~^[a-z][a-z0-9+.-]*://~i', $typed) === 1 ? $typed : 'https://' . $typed;
        $host = parse_url($url, PHP_URL_HOST);
        if (is_string($host) && preg_match('/[^\x00-\x7f]/', $host) === 1 && function_exists('idn_to_ascii')) {
            $url = str_replace('//' . $host, '//' . (idn_to_ascii($host) ?: 'invalid host'), $url);
        }

        return $url;
    }

    private function insert(int $projectId, array $values, int $now, array $with): array
    {
        return $this->lookoutTurns->take(fn (): array => $this->insertNow($projectId, $values, $now, $with));
    }

    private function insertNow(int $projectId, array $values, int $now, array $with): array
    {
        if ($values['kind'] === 'web') {
            foreach ($this->db->table(self::TABLE)->eq('project_id', $projectId)->eq('host', $values['host'])->eq('kind', 'web')->findAll() as $monitor) {
                if ($monitor['url'] === $values['url']) {
                    return ['refused' => 'watched', 'id' => (int) $monitor['id']];
                }
            }
        }
        if ($this->db->table(self::TABLE)->eq('project_id', $projectId)->count() >= $this->lookoutSettings->limit('per_project')) {
            return ['refused' => 'full'];
        }
        if ($this->db->table(self::TABLE)->count() >= $this->lookoutSettings->limit('per_server')) {
            return ['refused' => 'server_full'];
        }
        $this->db->table(self::TABLE)->insert($values + [
            'project_id' => $projectId, 'options' => '{}', 'source' => $with['source'] ?? 'hand', 'source_id' => $with['source_id'] ?? null,
            'added_by' => $with['user'] ?? 0, 'created_at' => $now, 'state' => 'new', 'state_since' => $now, 'next_at' => $now,
        ]);
        $id = (int) $this->db->getLastId();
        $this->lookoutEvents->add(['id' => $id, 'project_id' => $projectId], 'added', $values['name'], $now, $with['user'] ?? 0);

        return ['id' => $id];
    }

    private static function token(): string
    {
        return bin2hex(random_bytes(32));
    }
}
