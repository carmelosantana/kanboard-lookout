<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;
use UnexpectedValueException;

/**
 * What Lookout takes from Vault, and who may ask it to.
 *
 * Vault only knows that an entry is shared with Lookout, not for which project. So a person can lend an entry only if
 * Vault lets them open it themselves, and what they lend is kept for one use: a header for one site, or one project's
 * webhook. Whatever is not on record as lent for exactly that use is never read.
 */
final class Secrets extends Base
{
    public const REFUSALS = ['vault_off', 'vault_entry', 'headers_http'];

    public static function isRef(string $ref): bool
    {
        return preg_match('~^vault://[1-9][0-9]{0,17}/[^/@?#\s]{1,384}$~D', $ref) === 1;
    }

    /** Why this person may not lend this entry, or null when they may. It never says whether the entry exists. */
    public function refusal(int $user, string $ref): ?string
    {
        if (!isset($this->container['vaultSecrets'])) {
            return 'vault_off';
        }
        $entry = self::isRef($ref) ? $this->container['vaultSecrets']->describe($ref)->entryId : null;

        return $user > 0 && $entry !== null && ($this->lookoutVault)($user, $entry) ? null : 'vault_entry';
    }

    /** Saves the project's webhook. One that is saved already may stay, whoever lent it. @return ?string why not */
    public function lendHook(int $project, int $user, string $ref): ?string
    {
        $saved = $this->lookoutSettings->project($project);
        if ($ref === $saved['hook'] && ($ref === '' || $saved['hook_by'] > 0)) {
            return null;
        }
        $why = $ref === '' ? null : $this->refusal($user, $ref);
        if ($why === null) {
            $this->lookoutSettings->saveProject($project, ['hook' => $ref, 'hook_by' => $ref === '' ? 0 : $user]);
        }

        return $why;
    }

    public function hook(int $project): string
    {
        $saved = $this->lookoutSettings->project($project);
        if ($saved['hook'] === '' || $saved['hook_by'] < 1) {
            throw new UnexpectedValueException('Nobody lent this project a webhook.');
        }

        return $this->container['vaultSecrets']->read('Lookout', $saved['hook'], 'project:' . $project)->reveal();
    }

    /** @return array<string, string> the monitor's headers with their values */
    public function headers(array $monitor): array
    {
        $options = Monitors::options($monitor);
        $values = [];
        foreach ($options['headers'] as $name => $ref) {
            if (!self::lent($monitor, $name, $ref) || !str_starts_with($monitor['url'], 'https://')) {
                throw new UnexpectedValueException('This header was not lent for this site.');
            }
            $values[$name] = $this->container['vaultSecrets']->read('Lookout', $ref, 'monitor:' . $monitor['id'])->reveal();
            if ($values[$name] === '' || preg_match('/[\r\n\0]/', $values[$name]) === 1) { // it could add a header of its own
                throw new UnexpectedValueException('Not usable as a header.');
            }
        }

        return $values;
    }

    /** Whether a person lent this entry for this header of this very site. */
    public static function lent(array $monitor, string $name, string $ref): bool
    {
        $options = Monitors::options($monitor);

        return ($options['headers'][$name] ?? null) === $ref && ($options['lent']['by'][$name] ?? 0) > 0
            && ($options['lent']['to'] ?? '') === self::site($monitor['url']);
    }

    /** The part of an address that a header is lent for. */
    public static function site(string $url): string
    {
        $parts = parse_url($url);

        return $parts['scheme'] . '://' . $parts['host'] . ':' . ($parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80));
    }
}
