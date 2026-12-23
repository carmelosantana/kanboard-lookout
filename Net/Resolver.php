<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Lookout\Net;

/**
 * Looks names up with a time limit. PHP's own lookup has none, and a dead name server would hold up a whole run. It asks
 * the servers in /etc/resolv.conf over UDP, many names at once, and reads /etc/hosts first. What it finds is only a
 * proposal: AddressGuard judges every address.
 */
final class Resolver
{
    /** For one name, with every try. */
    public const SECONDS = 3.0;
    private const TRIES = 3;
    /** Names looked up side by side. Each holds up to three sockets. */
    private const AT_ONCE = 100;
    private const A = 1;
    private const AAAA = 28;
    private const CNAME = 5;

    /** @var array<string, list<string>> */
    private array $known = [];
    /** @var array<string, \Generator> lookups under way. Each gives the sockets it waits for. */
    private array $looking = [];
    private ?float $deadline = null;
    private bool $keeps = false;

    /**
     * @param ?string $config what /etc/resolv.conf says, for tests
     * @param ?string $hosts what /etc/hosts says, for tests
     */
    public function __construct(private readonly ?string $config = null, private readonly ?string $hosts = null, private readonly int $port = 53)
    {
    }

    /**
     * Starts a run: no lookup lasts beyond the deadline, and each name is asked for once. These names are looked up
     * right away, side by side.
     *
     * @param list<string> $hosts
     */
    public function begin(float $deadline, array $hosts = []): void
    {
        $this->known = $this->looking = [];
        $this->deadline = $deadline;
        $this->keeps = true;
        $this->many($hosts);
    }

    public function end(): void
    {
        $this->known = $this->looking = [];
        $this->deadline = null;
        $this->keeps = false;
    }

    /** @return list<string> every address of this name, or none */
    public function of(string $host): array
    {
        return $this->many([$host])[$host];
    }

    /** @param list<string> $hosts @return array<string, list<string>> */
    public function many(array $hosts): array
    {
        $waiting = $hosts = array_values(array_unique($hosts));
        while (($waiting = array_filter($waiting, fn (string $host): bool => !$this->ready($host))) !== []) {
            $this->wait(0.2);
        }
        $found = array_intersect_key($this->known, array_flip($hosts));
        if (!$this->keeps) {
            $this->known = [];
        }

        return $found;
    }

    /** Whether of() can answer at once. If not, the lookup starts as soon as there is room, and wait() moves it on. */
    public function ready(string $host): bool
    {
        if (!isset($this->known[$host]) && !isset($this->looking[$host]) && count($this->looking) < self::AT_ONCE) {
            $this->looking[$host] = $this->lookup($host);
            $this->settle($host);
        }

        return isset($this->known[$host]);
    }

    /** Lets the lookups under way go on, for at most this long while nothing arrives. */
    public function wait(float $seconds): void
    {
        $read = array_merge(...array_values(array_map(static fn (\Generator $g): array => $g->current(), $this->looking)));
        if ($read === []) {
            return;
        }
        $none = null;
        @stream_select($read, $none, $none, 0, (int) (1_000_000 * $seconds));
        foreach ($this->looking as $host => $lookup) {
            $lookup->next();
            $this->settle($host);
        }
    }

    private function settle(string $host): void
    {
        if (!$this->looking[$host]->valid()) {
            $this->known[$host] = $this->looking[$host]->getReturn();
            unset($this->looking[$host]);
        }
    }

    /** @return \Generator<int, list<resource>, void, list<string>> */
    private function lookup(string $host): \Generator
    {
        $local = $this->local($host);
        if ($local !== []) {
            return $local;
        }
        [$servers, $search, $dots] = $this->config();
        $names = [...(substr_count($host, '.') < $dots ? array_map(static fn (string $s): string => $host . '.' . strtolower($s), $search) : []), $host];
        $end = min(microtime(true) + self::SECONDS, $this->deadline ?? INF);
        foreach ($servers === [] ? [] : $names as $i => $name) {
            $now = microtime(true);
            $found = yield from $this->query($name, $servers, $now + ($end - $now) / (count($names) - $i));
            if ($found !== []) {
                return $found;
            }
        }

        return [];
    }

    /** @param list<string> $servers @return \Generator<int, list<resource>, void, list<string>> */
    private function query(string $name, array $servers, float $end): \Generator
    {
        $open = [self::A => true, self::AAAA => true]; // what waits for an answer
        $found = $sockets = $sent = [];
        for ($try = 0; $try < self::TRIES && $open !== []; ++$try) {
            $now = microtime(true);
            if ($now >= $end) {
                break;
            }
            $server = $servers[$try % count($servers)];
            // A new socket each time gives a new source port, and being connected it only hears that server.
            $socket = @stream_socket_client('udp://' . (str_contains($server, ':') ? "[$server]" : $server) . ':' . $this->port, $errno, $message, 1);
            if ($socket === false) {
                continue;
            }
            stream_set_blocking($socket, false);
            $sockets[] = $socket;
            $sent[] = [];
            $last = count($sockets) - 1;
            foreach (array_keys($open) as $type) {
                do {
                    $id = random_int(0, 65535);
                } while (isset($sent[$last][$id]));
                $sent[$last][$id] = $type;
                // The last try leaves out EDNS, which some old routers do not answer.
                @fwrite($socket, self::question($id, $name, $type, $try < self::TRIES - 1));
            }
            $until = $now + ($end - $now) / (self::TRIES - $try);
            while ($open !== [] && microtime(true) < $until) {
                yield $sockets;
                foreach ($sockets as $i => $ready) {
                    // A few at a time, so a flood of forged answers can't hold up the others.
                    for ($n = 0; $n < 8 && ($packet = (string) @stream_socket_recvfrom($ready, 4096)) !== ''; ++$n) {
                        $answer = self::answer($packet);
                        if ($answer === null || $answer['name'] !== $name || ($sent[$i][$answer['id']] ?? null) !== $answer['type'] || !isset($open[$answer['type']])) {
                            continue;
                        }
                        if (in_array($answer['code'], [0, 3], true)) { // answered, or no such name. Anything else is worth another try.
                            unset($open[$answer['type']]);
                            $found = [...$found, ...$answer['ips']];
                        }
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }

    private static function question(int $id, string $name, int $type, bool $edns): string
    {
        $labels = implode('', array_map(static fn (string $l): string => chr(strlen($l)) . $l, explode('.', $name)));

        return pack('n6', $id, 0x0100, 1, 0, 0, $edns ? 1 : 0) . $labels . "\0" . pack('n2', $type, 1) . ($edns ? "\0" . pack('n2Nn', 41, 1232, 0, 0) : '');
    }

    /**
     * What a packet says about the one name it was asked for, followed through its aliases.
     *
     * @return ?array{id: int, code: int, name: string, type: int, ips: list<string>} null for anything malformed or cut short
     */
    public static function answer(string $packet): ?array
    {
        $length = strlen($packet);
        if ($length < 17) {
            return null;
        }
        $head = unpack('nid/nflags/nquestions/nanswers', $packet);
        [$name, $at] = self::name($packet, 12);
        // An answer to a plain query, and not truncated.
        if (($head['flags'] & 0xfa00) !== 0x8000 || $head['questions'] !== 1 || $name === null || $at + 4 > $length) {
            return null;
        }
        [, $type, $class] = unpack('n2', $packet, $at);
        if ($class !== 1 || !in_array($type, [self::A, self::AAAA], true)) {
            return null;
        }
        $at += 4;
        $addresses = $aliases = [];
        for ($i = 0; $i < $head['answers']; ++$i) {
            [$owner, $at] = self::name($packet, $at);
            if ($owner === null || $at + 10 > $length) {
                return null;
            }
            $record = unpack('ntype/nclass/Nttl/nsize', $packet, $at);
            $at += 10;
            $end = $at + $record['size'];
            if ($end > $length || $record['class'] !== 1) {
                return null;
            }
            if ($record['type'] === $type) {
                if ($record['size'] !== ($type === self::A ? 4 : 16)) {
                    return null;
                }
                $addresses[$owner][] = (string) inet_ntop(substr($packet, $at, $record['size']));
            } elseif ($record['type'] === self::CNAME) {
                [$target, $after] = self::name($packet, $at);
                if ($target === null || $after !== $end) {
                    return null;
                }
                $aliases[$owner] = $target;
            }
            $at = $end;
        }
        $real = $name;
        for ($steps = 0; $steps < 16 && isset($aliases[$real]); ++$steps) {
            $real = $aliases[$real];
        }

        return ['id' => $head['id'], 'code' => $head['flags'] & 15, 'name' => $name, 'type' => $type, 'ips' => isset($aliases[$real]) ? [] : $addresses[$real] ?? []];
    }

    /** @return array{?string, int} the name at this place and where it ends */
    private static function name(string $packet, int $at): array
    {
        $labels = [];
        $after = null;
        for ($steps = 0; $steps < 128; ++$steps) {
            $size = ord($packet[$at] ?? "\xff");
            if ($size === 0) {
                return [strtolower(implode('.', $labels)), $after ?? $at + 1];
            }
            if ($size >= 0xc0) { // a pointer to an earlier place
                if (!isset($packet[$at + 1])) {
                    break;
                }
                $after ??= $at + 2;
                $at = ($size & 0x3f) << 8 | ord($packet[$at + 1]);
            } elseif ($size < 64 && $at + $size < strlen($packet)) {
                $labels[] = substr($packet, $at + 1, $size);
                $at += 1 + $size;
            } else {
                break;
            }
        }

        return [null, $at];
    }

    /** @return array{list<string>, list<string>, int} servers, search domains and how many dots make a name complete */
    private function config(): array
    {
        $servers = $search = [];
        $dots = 1;
        foreach (preg_split('/\R/', $this->config ?? (string) @file_get_contents('/etc/resolv.conf')) as $line) {
            $words = preg_split('/\s+/', trim($line));
            if ($words[0] === 'nameserver' && filter_var($words[1] ?? '', FILTER_VALIDATE_IP) !== false) {
                $servers[] = $words[1];
            } elseif ($words[0] === 'search' || $words[0] === 'domain') {
                $search = array_slice(array_filter(array_slice($words, 1), static fn (string $w): bool => preg_match('/^[a-z0-9_]([a-z0-9_.-]{0,180}[a-z0-9_])?$/D', $w) === 1), 0, 6);
            } elseif ($words[0] === 'options' && preg_match('/\bndots:(\d)/', $line, $m) === 1) {
                $dots = (int) $m[1];
            }
        }

        return [$servers === [] && $this->config === null ? ['127.0.0.1'] : array_slice($servers, 0, 3), array_values($search), $dots];
    }

    /** @return list<string> */
    private function local(string $host): array
    {
        $ips = [];
        foreach (preg_split('/\R/', $this->hosts ?? (string) @file_get_contents('/etc/hosts', false, null, 0, 262_144)) as $line) {
            $words = preg_split('/\s+/', strtolower(trim(explode('#', $line)[0])));
            if (in_array($host, array_slice($words, 1), true) && filter_var($words[0], FILTER_VALIDATE_IP) !== false) {
                $ips[] = $words[0];
            }
        }

        return $ips;
    }
}
