<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Lookout\Net;

use Closure;
use InvalidArgumentException;

/**
 * Decides whether an address may be called. Anyone who can add a monitor can make this server send requests, so every
 * request, and every hop of a redirect, passes here first.
 *
 *  - Only http and https, on four ports, to a plain host name or a canonical address, with no user part.
 *  - Every address a name resolves to must pass. One bad answer refuses the name.
 *  - Private networks are refused unless an administrator opened that range.
 *  - Metadata, link-local, reserved and documentation addresses are always refused, and so is every IPv6 form that
 *    carries an IPv4 address.
 *  - The caller connects to the returned address and asks for the returned URL, so neither a second DNS answer nor
 *    another reading of the URL can move the request.
 */
final class AddressGuard
{
    public const PORTS = [80, 443, 8080, 8443];

    private const PRIVATE = [
        '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '198.18.0.0/15', '::1/128', 'fc00::/7',
    ];

    /** Wins over PRIVATE, and no setting opens it. */
    private const BLOCKED = [
        '0.0.0.0/8', '100.100.100.200/32', '169.254.0.0/16', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '168.63.129.16/32', // public, but on Azure it answers only from inside the machine
        'fd00:ec2::254/128', '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20',
    ];

    private Closure $resolver;

    /**
     * @param list<string> $openRanges private ranges an administrator opened
     * @param ?Closure(string): list<string> $resolver replaces DNS in tests
     * @param list<int> $ports
     */
    public function __construct(private readonly array $openRanges = [], ?Closure $resolver = null, private readonly array $ports = self::PORTS)
    {
        foreach ($openRanges as $range) {
            if (!self::isPrivateRange($range)) {
                throw new InvalidArgumentException('Not a private range.');
            }
        }
        $this->resolver = $resolver ?? self::resolve(...);
    }

    /** Whether an administrator may open this range: written as a network, wholly private, and nothing blocked in it. */
    public static function isPrivateRange(string $range): bool
    {
        if (preg_match('~^([0-9a-f.:]+)/(\d{1,3})$~i', $range, $m) !== 1 || ($net = @inet_pton($m[1])) === false || (int) $m[2] > 8 * strlen($net)) {
            return false;
        }
        $bits = (int) $m[2];
        $inside = false;
        foreach (self::PRIVATE as $private) {
            $inside = $inside || ($bits >= (int) explode('/', $private)[1] && self::inRange($net, $private));
        }
        foreach (self::BLOCKED as $blocked) {
            [$address, $size] = explode('/', $blocked);
            $overlap = self::inRange($net, $blocked) || self::inRange((string) inet_pton($address), $range);
            // Two single addresses sit inside ranges people do open. classify() refuses them on their own.
            if ($overlap && !(in_array($blocked, ['100.100.100.200/32', 'fd00:ec2::254/128'], true) && $bits <= ($size === '32' ? 10 : 8))) {
                return false;
            }
        }

        return $inside;
    }

    /**
     * @return array{ok: true, url: string, scheme: string, host: string, port: int, ip: string, path: string}
     *       | array{ok: false, why: 'invalid'|'port'|'dns'|'private'|'blocked'}
     */
    public function check(string $url): array
    {
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return self::no('invalid');
        }
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        if (!in_array($scheme, ['http', 'https'], true) || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return self::no('invalid');
        }
        $default = $scheme === 'https' ? 443 : 80;
        $port = $parts['port'] ?? $default;
        if (!in_array($port, $this->ports, true)) {
            return self::no('port');
        }

        $host = strtolower($parts['host']);
        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false && ($host === $bare) !== str_contains($bare, ':')) {
            $ips = [$bare];
        } elseif (self::plainName($host)) {
            $ips = array_values(array_unique(($this->resolver)($host)));
        } else {
            return self::no('invalid');
        }
        if ($ips === []) {
            return self::no('dns');
        }
        $verdicts = array_map($this->classify(...), $ips);
        foreach (['blocked', 'private'] as $why) {
            if (in_array($why, $verdicts, true)) {
                return self::no($why);
            }
        }

        $path = $parts['path'] ?? '/';
        $v4 = array_values(array_filter($ips, static fn (string $ip): bool => !str_contains($ip, ':')));

        return [
            'ok' => true,
            'url' => $scheme . '://' . $host . ($port === $default ? '' : ':' . $port) . $path . (isset($parts['query']) ? '?' . $parts['query'] : ''),
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'ip' => $v4[0] ?? $ips[0],
            'path' => $path,
        ];
    }

    /** Whether an address that passed did so only because an administrator opened its range. */
    public static function isPrivateAddress(string $ip): bool
    {
        $bin = @inet_pton($ip);

        return $bin === false || self::inAny($bin, self::PRIVATE);
    }

    /** public | private | blocked. Anything that does not parse is blocked. */
    private function classify(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false || self::inAny($bin, self::BLOCKED)) {
            return 'blocked';
        }
        if (self::inAny($bin, self::PRIVATE)) {
            return self::inAny($bin, $this->openRanges) ? 'public' : 'private';
        }

        // Outside global unicast sit mapped, compatible, NAT64, link-local and multicast forms.
        return strlen($bin) === 16 && !self::inRange($bin, '2000::/3') ? 'blocked' : 'public';
    }

    /** Letters, digits and hyphens. curl reads 2130706433 and 0x7f.1 as addresses, so a last label like that is refused. */
    private static function plainName(string $host): bool
    {
        if (strlen($host) > 253 || $host === 'localhost' || str_ends_with($host, '.localhost')) {
            return false;
        }
        $labels = explode('.', $host);
        foreach ($labels as $label) {
            if (preg_match('/^[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?$/D', $label) !== 1) {
                return false;
            }
        }

        return preg_match('/^(0x[0-9a-f]*|[0-9]+)$/D', end($labels)) !== 1;
    }

    /** @param list<string> $ranges */
    private static function inAny(string $bin, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::inRange($bin, $range)) {
                return true;
            }
        }

        return false;
    }

    private static function inRange(string $bin, string $range): bool
    {
        [$net, $bits] = explode('/', $range);
        $net = (string) inet_pton($net);
        if (strlen($net) !== strlen($bin)) {
            return false;
        }
        $bytes = intdiv((int) $bits, 8);
        $rest = (int) $bits % 8;
        $mask = (0xff << (8 - $rest)) & 0xff;

        return substr($bin, 0, $bytes) === substr($net, 0, $bytes)
            && ($rest === 0 || (ord($bin[$bytes]) & $mask) === (ord($net[$bytes]) & $mask));
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $ips = @gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            $ips[] = (string) ($record['ipv6'] ?? '');
        }

        return array_values(array_filter($ips));
    }

    private static function no(string $why): array
    {
        return ['ok' => false, 'why' => $why];
    }
}
