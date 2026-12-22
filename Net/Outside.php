<?php

namespace Kanboard\Plugin\Lookout\Net;

use Kanboard\Core\Base;

/** The real network and mail. Rules live elsewhere, so this stays small enough to read in one go. */
final class Outside extends Base
{
    private const POST_SECONDS = 10;

    /** @param array<string, array> $specs @return array<string, array> */
    public function ask(array $specs, int $deadline): array
    {
        $settings = $this->lookoutSettings;
        $open = $settings->ranges() !== [];
        $guard = $this->lookoutGuard;
        $stopped = static fn (): bool => $settings->stoppedAt('checks') > 0 || ($open && $settings->stoppedAt('private') > 0);

        return (new Pool($stopped))->run(array_map(static fn (array $spec): Probe => new Probe($spec, $guard), $specs), (float) $deadline);
    }

    /** Sends one webhook. The address passes the same guard as a monitor's, and a redirect is not followed. */
    public function post(#[\SensitiveParameter] string $url, string $body): bool
    {
        $target = $this->lookoutGuard->check($url);
        if (!$target['ok'] || ($target['scheme'] !== 'https' && !AddressGuard::isPrivateAddress($target['ip']))) {
            return false;
        }
        $handle = curl_init();
        curl_setopt_array($handle, [
            CURLOPT_URL => $target['url'],
            CURLOPT_RESOLVE => [trim($target['host'], '[]') . ':' . $target['port'] . ':' . (str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'])],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Expect:'],
            CURLOPT_USERAGENT => 'Lookout/1.0 (alert)',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_TIMEOUT => self::POST_SECONDS,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => static fn ($handle, string $chunk): int => strlen($chunk), // the reply is not kept
        ]);
        curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        return $status >= 200 && $status < 300;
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
