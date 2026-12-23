<?php

namespace Kanboard\Plugin\Lookout\Net;

use Kanboard\Core\Base;

/** The real network and mail. Rules live elsewhere, so this stays small enough to read in one go. */
final class Outside extends Base
{
    /** A webhook's answer is not read beyond this, headers and all. */
    private const REPLY_LIMIT = 16_384;

    /** @param array<string, array> $specs @return array<string, array> */
    public function ask(array $specs, int $deadline): array
    {
        $settings = $this->lookoutSettings;
        $open = $settings->ranges() !== [];
        $guard = $this->lookoutGuard;
        $stopped = static fn (): bool => $settings->stoppedAt('checks') > 0 || ($open && $settings->stoppedAt('private') > 0);
        // One request can serve several projects. It goes out while any of them still wants it. A witness has none.
        $skip = static fn (string $key): bool => $specs[$key]['projects'] !== [] && array_filter($specs[$key]['projects'], $settings->mayCheck(...)) === [];
        $this->lookoutResolver->begin((float) $deadline, AddressGuard::names(array_column($specs, 'url')));
        try {
            return (new Pool($stopped, $skip))->run(array_map(static fn (array $spec): Probe => new Probe($spec, $guard), $specs), (float) $deadline);
        } finally {
            $this->lookoutResolver->end();
        }
    }

    /** Sends one webhook. The address passes the same guard as a monitor's, and a redirect is not followed. */
    public function post(#[\SensitiveParameter] string $url, string $body, int $seconds): bool
    {
        $end = microtime(true) + $seconds;
        $this->lookoutResolver->begin($end);
        try {
            $target = $this->lookoutGuard->check($url);
        } finally {
            $this->lookoutResolver->end();
        }

        return $target['ok'] && ($target['scheme'] === 'https' || AddressGuard::isPrivateAddress($target['ip'])) && self::send($target, $body, $end - microtime(true));
    }

    /** @param array $target what the guard returned @param array<int, mixed> $extra more curl options, for a test's own server */
    public static function send(#[\SensitiveParameter] array $target, string $body, float $seconds, array $extra = []): bool
    {
        if ($seconds < 0.1) {
            return false;
        }
        $left = self::REPLY_LIMIT;
        $handle = curl_init();
        curl_setopt_array($handle, $extra + [
            CURLOPT_URL => $target['url'],
            CURLOPT_RESOLVE => [trim($target['host'], '[]') . ':' . $target['port'] . ':' . (str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'])],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Expect:'],
            CURLOPT_USERAGENT => 'Lookout/1.0 (alert)',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_TIMEOUT_MS => (int) (1000 * $seconds),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$left): int {
                $left -= strlen($line);

                return $left > 0 ? strlen($line) : 0;
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$left, &$answered): int {
                $answered = true; // the headers are complete, and the rest is not needed
                $left -= strlen($chunk);

                return $left > 0 ? strlen($chunk) : 0;
            },
        ]);
        $whole = curl_exec($handle) !== false;
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        return ($whole || $answered) && $status >= 200 && $status < 300;
    }

    public function mail(array $user, string $subject, string $html): bool
    {
        if ((string) $user['email'] === '' || !$this->mailWorks()) {
            return false;
        }
        $this->emailClient->send($user['email'], $user['name'] ?: $user['username'], $subject, $html, 'Kanboard Lookout', '');

        return true;
    }

    /** Kanboard sends from this address until someone sets up email, and such mail goes nowhere. */
    public function mailWorks(): bool
    {
        $sender = trim((string) $this->helper->mail->getMailSenderAddress());

        return filter_var($sender, FILTER_VALIDATE_EMAIL) !== false && strcasecmp($sender, 'notifications@kanboard.local') !== 0
            && in_array($this->helper->mail->getMailTransport(), array_keys($this->emailClient->getAvailableTransports()), true);
    }
}
