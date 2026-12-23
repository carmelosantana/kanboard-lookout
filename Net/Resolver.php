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
    /** For one batch of names, with every try. */
    public const SECONDS = 3.0;
    private const TRIES = 3;
    private const BATCH = 100;
    private const A = 1;
    private const AAAA = 28;
    private const CNAME = 5;

    /** @var array<string, list<string>> */
    private array $known = [];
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
        $this->known = [];
        $this->deadline = $deadline;
        $this->keeps = true;
        $this->many($hosts);
    }

    public function end(): void
    {
        $this->known = [];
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
        $found = array_intersect_key($this->known, array_flip($hosts));
        $asking = [];
        foreach (array_unique($hosts) as $host) {
            if (!isset($found[$host])) {
                $local = $this->local($host);
                $local === [] ? $asking[] = $host : $found[$host] = $local;
            }
        }
        foreach (array_chunk($asking, self::BATCH) as $batch) {
            $found += $this->ask($batch);
        }
        if ($this->keeps) {
            $this->known += $found;
        }

        return $found;
    }

    /** @param list<string> $hosts @return array<string, list<string>> */
    private function ask(array $hosts): array
    {
        [$servers, $search, $dots] = $this->config();
        $found = array_fill_keys($hosts, []);
        $names = []; // host => what is still to be tried for it
        foreach ($hosts as $host) {
            $short = substr_count($host, '.') < $dots;
            $names[$host] = [...($short ? array_map(static fn (string $s): string => $host . '.' . $s, $search) : []), $host];
        }
        $end = min(microtime(true) + self::SECONDS, $this->deadline ?? INF);
        while ($names !== [] && $servers !== [] && microtime(true) < $end) {
            $round = array_map(static fn (array $list): string => $list[0], $names);
            $answers = $this->round(array_values(array_unique($round)), $servers, $end);
            foreach ($round as $host => $name) {
                array_shift($names[$host]);
                $found[$host] = $answers[$name];
                if ($found[$host] !== [] || $names[$host] === []) {
                    unset($names[$host]);
                }
            }
        }

        return $found;
    }

    /** @param list<string> $names @param list<string> $servers @return array<string, list<string>> */
    private function round(array $names, array $servers, float $end): array
    {
        $found = array_fill_keys($names, []);
        $open = []; // name and type that wait for an answer
        foreach ($names as $name) {
            $open[$name . ' ' . self::A] = $open[$name . ' ' . self::AAAA] = true;
        }
        $sockets = $sent = [];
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
            foreach (array_keys($open) as $question) {
                [$name, $type] = explode(' ', $question);
                do {
                    $id = random_int(0, 65535);
                } while (isset($sent[count($sockets) - 1][$id]));
                $sent[count($sockets) - 1][$id] = $question;
                // The last try leaves out EDNS, which some old routers do not answer.
                @fwrite($socket, self::question($id, $name, (int) $type, $try < self::TRIES - 1));
            }
            $until = $now + ($end - $now) / (self::TRIES - $try);
            while ($open !== [] && ($left = $until - microtime(true)) > 0) {
                $read = $sockets;
                $none = null;
                if (!@stream_select($read, $none, $none, 0, (int) min(200_000, 1 + 1_000_000 * $left))) {
                    continue;
                }
                foreach ($read as $i => $ready) {
                    $packet = (string) @stream_socket_recvfrom($ready, 4096);
                    $answer = $packet === '' ? null : self::answer($packet);
                    $question = $answer === null ? '' : $answer['name'] . ' ' . $answer['type'];
                    if ($answer === null || ($sent[$i][$answer['id']] ?? null) !== $question || !isset($open[$question])) {
                        continue;
                    }
                    if (in_array($answer['code'], [0, 3], true)) { // answered, or no such name. Anything else is worth another try.
                        unset($open[$question]);
                        $found[$answer['name']] = [...$found[$answer['name']], ...$answer['ips']];
                    }
                }
            }
        }

        return array_map(static fn (array $ips): array => array_values(array_unique($ips)), $found);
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
