<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Lookout\Engine;

/** The rules that decide what a check means. No database, no network, no clock. */
final class Judge
{
    /** Seconds between the first failure and the check that confirms it. */
    public const RECHECK = 20;
    /** A failure this soon after a recovery belongs to the same incident. */
    public const FLAP = 600;
    /** We did not ask, so the site is neither up nor down. */
    public const REFUSED = ['unchecked', 'headers', 'invalid', 'port', 'private', 'blocked', 'text_private', 'headers_http'];
    /** Nothing came back, which can also be our own network. */
    private const SILENT = ['timeout', 'connect', 'dns', 'tls', 'dropped'];

    /** @param 'new'|'up'|'again'|'down' $state */
    public static function next(string $state, bool $ok): string
    {
        return match (true) {
            $ok => 'up',
            $state === 'new' => 'new', // it never worked: a typing mistake, not an outage
            $state === 'up' => 'again',
            default => 'down',
        };
    }

    /** Whether this answer says nothing about the site. A site that redirects somewhere forbidden is broken, though. */
    public static function refused(array $result, bool $privateStopped = false): bool
    {
        return in_array($result['error'], self::REFUSED, true) && (($result['hops'] ?? []) === [] || ($privateStopped && $result['error'] === 'private'));
    }

    public static function silent(?string $error): bool
    {
        return in_array($error, self::SILENT, true);
    }

    /**
     * Whether so much went silent at once that the fault is on our side. Counted by address, because many sites on one
     * dead server are a real outage.
     *
     * @param list<array{ip: ?string, error: ?string}> $results checks of sites that worked a moment ago
     */
    public static function ours(array $results): bool
    {
        $addresses = [];
        foreach ($results as $result) {
            if (in_array($result['error'], self::REFUSED, true)) {
                continue; // nobody was asked
            }
            $addresses[$result['ip'] ?? ''] = ($addresses[$result['ip'] ?? ''] ?? true) && self::silent($result['error']);
        }

        return count($addresses) >= 3 && 2 * count(array_filter($addresses)) > count($addresses);
    }

    /** The next whole minute on this monitor's own beat, so an hour's checks don't all land together. */
    public static function nextAt(int $now, int $every, int $id): int
    {
        $phase = $id * 60 % $every;

        return intdiv($now - $phase, $every) * $every + $every + $phase;
    }
}
