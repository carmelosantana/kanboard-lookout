<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Lookout\Net;

/**
 * One check of one address. It says what to ask next and takes the answer, until nothing is left to ask. It never
 * touches the network itself, so every rule here can be tested without one.
 *
 *     while ($options = $probe->request()) { $probe->answer(ask($options)); }
 *     $probe->result();
 *
 * A result holds no page text, header, query string or raw error. `error` is one of the words in ERRORS.
 */
final class Probe
{
    public const MAX_REDIRECTS = 5;
    public const TITLE_LENGTH = 80;
    public const ERRORS = [
        'invalid', 'port', 'dns', 'private', 'blocked', 'downgrade', 'redirects', 'text_private', // refused before asking
        'timeout', 'connect', 'tls', 'cert', 'cert_expired', 'cert_name', 'dropped', // no answer
        'status', 'text', // an answer that does not count as up
    ];

    /** OpenSSL's verify results. Everything else about a certificate is "cert". */
    private const VERIFY = [10 => 'cert_expired', 62 => 'cert_name'];

    private string $url;
    private string $origin = '';
    private bool $away = false;
    private ?array $target = null;
    private float $spent = 0.0;
    private int $status = 0;
    private ?int $certUntil = null;
    private array $hops = [];
    private ?string $error = null;
    private bool $done = false;
    private ?string $title = null;

    /**
     * @param array{url: string, method?: string, expect?: string, timeout?: int, text?: string, headers?: array<string, string>, title?: bool} $spec
     *     `expect` lists statuses and ranges, as in "200-399,403". `title` keeps the page's title, to suggest a name.
     */
    public function __construct(#[\SensitiveParameter] private readonly array $spec, private readonly AddressGuard $guard)
    {
        $this->url = $spec['url'];
    }

    /** The next request as curl options, or null when the check is over. @return array<int, mixed>|null */
    public function request(): ?array
    {
        if ($this->done) {
            return null;
        }
        $target = $this->guard->check($this->url);
        if (!$target['ok']) {
            return $this->stop($target['why']);
        }
        if ($this->target !== null && $this->target['scheme'] === 'https' && $target['scheme'] === 'http') {
            return $this->stop('downgrade');
        }
        $needsBody = ($this->spec['text'] ?? '') !== '' || ($this->spec['title'] ?? false);
        if (($this->spec['text'] ?? '') !== '' && AddressGuard::isPrivateAddress($target['ip'])) {
            return $this->stop('text_private');
        }
        $left = (int) round(1000 * (($this->spec['timeout'] ?? 10) - $this->spent));
        if ($left < 1) {
            return $this->stop('timeout');
        }

        // Once a redirect has left the site, its headers are gone for good.
        $origin = $target['scheme'] . '://' . $target['host'] . ':' . $target['port'];
        $this->origin = $this->origin === '' ? $origin : $this->origin;
        $this->away = $this->away || $origin !== $this->origin;
        $this->target = $target;

        $headers = ['Accept: text/html,application/xhtml+xml,application/json;q=0.9,*/*;q=0.8'];
        foreach ($this->away ? [] : $this->spec['headers'] ?? [] as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        $ip = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];

        return [
            CURLOPT_URL => $target['url'],
            CURLOPT_RESOLVE => [trim($target['host'], '[]') . ':' . $target['port'] . ':' . $ip],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CERTINFO => true,
            CURLOPT_CONNECTTIMEOUT_MS => $left,
            CURLOPT_TIMEOUT_MS => $left,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Lookout/1.0 (uptime check)',
            CURLOPT_HTTPHEADER => $headers,
        ] + (($this->spec['method'] ?? 'GET') === 'HEAD' && !$needsBody ? [CURLOPT_NOBODY => true] : []);
    }

    /** @param array{errno: int, verify: int, status: int, seconds: float, location: string, body: string, cert_until: ?int} $answer */
    public function answer(array $answer): void
    {
        $this->spent += $answer['seconds'];
        $this->certUntil = $answer['cert_until'] ?? $this->certUntil;
        if ($answer['errno'] !== 0) {
            $this->stop(match ($answer['errno']) {
                CURLE_OPERATION_TIMEDOUT => 'timeout',
                CURLE_COULDNT_CONNECT, CURLE_COULDNT_RESOLVE_HOST => 'connect',
                CURLE_SSL_PEER_CERTIFICATE, CURLE_SSL_CACERT => self::VERIFY[$answer['verify']] ?? 'cert',
                CURLE_SSL_CONNECT_ERROR => 'tls',
                default => 'dropped',
            });

            return;
        }

        $this->status = $answer['status'];
        if (in_array($this->status, [301, 302, 303, 307, 308], true) && $answer['location'] !== '' && !self::matches((string) $this->status, $this->spec['expect'] ?? '', true)) {
            if (count($this->hops) === self::MAX_REDIRECTS) {
                $this->stop('redirects');

                return;
            }
            $this->url = self::join($this->target, $answer['location']);
            $this->hops[] = ['status' => $this->status, 'to' => self::shown($this->url)];

            return;
        }

        $this->done = true;
        if ($this->spec['title'] ?? false) {
            $this->title = self::pageTitle($answer['body']);
        }
        if (!self::matches((string) $this->status, $this->spec['expect'] ?? '200-399')) {
            $this->error = 'status';
        } elseif (($this->spec['text'] ?? '') !== '' && !str_contains($answer['body'], $this->spec['text'])) {
            $this->error = 'text';
        }
    }

    /** @return array{ok: bool, error: ?string, status: int, ms: ?int, cert_until: ?int, hops: list<array{status: int, to: string}>, ip: ?string, title?: string} */
    public function result(): array
    {
        return [
            'ok' => $this->done && $this->error === null,
            'error' => $this->error,
            'status' => $this->status,
            'ms' => $this->target === null ? null : (int) round(1000 * $this->spent),
            'cert_until' => $this->certUntil,
            'hops' => $this->hops,
            'ip' => $this->target['ip'] ?? null, // to tell our own outage from theirs; never stored
        ] + ($this->title === null ? [] : ['title' => $this->title]);
    }

    /** Text from a website, made safe to keep: one line, no control or direction characters, cut to $length. */
    public static function clean(string $text, int $length): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return '';
        }
        $text = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\s]+/u', ' ', $text);

        return trim(mb_substr(trim((string) preg_replace('/ {2,}/', ' ', $text)), 0, $length));
    }

    /** Whether "200-399,403" holds this status. With $listed, only when it is named on its own, not by a range. */
    private static function matches(string $status, string $expect, bool $listed = false): bool
    {
        foreach (explode(',', $expect) as $part) {
            $range = explode('-', trim($part));
            if (count($range) === 2 ? !$listed && $status >= $range[0] && $status <= $range[1] : $range[0] === $status) {
                return true;
            }
        }

        return false;
    }

    private static function pageTitle(string $body): string
    {
        return preg_match('~<title[^>]*>(.*?)</title>~is', $body, $m) === 1
            ? self::clean(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), self::TITLE_LENGTH)
            : '';
    }

    /** Where a Location header leads. The guard judges what comes out. */
    private static function join(array $from, string $location): string
    {
        $location = str_replace(' ', '%20', trim($location));
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $location) === 1) {
            return $location;
        }
        $origin = $from['scheme'] . '://' . $from['host'] . ($from['port'] === ($from['scheme'] === 'https' ? 443 : 80) ? '' : ':' . $from['port']);
        [$path, $query] = explode('?', $location, 2) + [1 => null];
        $path = explode('#', $path)[0];
        $tail = $query === null ? '' : '?' . $query;

        return match (true) {
            str_starts_with($location, '//') => $from['scheme'] . ':' . $location,
            $path === '' => $origin . $from['path'] . $tail,
            str_starts_with($path, '/') => $origin . $path . $tail,
            default => $origin . self::climb(substr($from['path'], 0, (int) strrpos($from['path'], '/')) . '/' . $path) . $tail,
        };
    }

    private static function climb(string $path): string
    {
        $kept = [];
        foreach (explode('/', substr($path, 1)) as $part) {
            if ($part === '..') {
                array_pop($kept);
            } elseif ($part !== '.') {
                $kept[] = $part;
            }
        }

        return '/' . implode('/', $kept);
    }

    /** A redirect's target without its query, which can hold a session. */
    private static function shown(string $url): string
    {
        return self::clean(preg_split('/[?#]/', (string) preg_replace('~//[^/@]*@~', '//', $url))[0], 200);
    }

    private function stop(string $error): null
    {
        $this->done = true;
        $this->error = $error;

        return null;
    }
}
