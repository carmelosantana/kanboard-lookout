<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;

/** Everything Lookout says, in one place, so a page, a task and an email call the same thing by the same name. */
final class Words extends Base
{
    /** What went wrong, as a sentence that follows the site's name: "Shop answered 502". */
    public static function error(?string $error, ?int $status = null): string
    {
        return match ($error) {
            'status' => t('answered %d', (int) $status),
            'text' => t('answered, but the text you asked for is missing'),
            'timeout' => t('did not answer in time'),
            'connect' => t('refused the connection'),
            'dropped' => t('dropped the connection'),
            'dns' => t('has a name that could not be found'),
            'tls' => t('could not set up a secure connection'),
            'cert' => t('has a certificate that is not trusted'),
            'cert_expired' => t('has an expired certificate'),
            'cert_name' => t('has a certificate for another name'),
            'redirects' => t('redirects too many times'),
            'downgrade' => t('redirects from https to http'),
            'silent' => t('has not called in time'),
            'private', 'text_private' => t('leads to a private address'),
            'blocked' => t('leads to an address that is never called'),
            'port' => t('uses a port that is not allowed'),
            'headers' => t('needs a header that Vault did not hand out'),
            'invalid' => t('has an address that can\'t be read'),
            default => t('was not checked'),
        };
    }

    /** Why an address was not added. */
    public static function refused(string $why): string
    {
        return match ($why) {
            'invalid' => t('This is not a web address.'),
            'port' => t('Only ports 80, 443, 8080 and 8443 can be watched.'),
            'dns' => t('This name could not be found. Check the spelling.'),
            'private' => t('This is a private address. An administrator can open its range.'),
            'blocked' => t('This address is never called.'),
            'watched' => t('This is watched already.'),
            'full' => t('This project has reached its number of monitors.'),
            'server_full' => t('This server has reached its number of monitors.'),
            'stopped' => t('The administrator has stopped adding monitors.'),
            'name' => t('Give it a name.'),
            'many' => t('Add up to %d at once.', Monitors::PASTE),
            'every' => t('Choose one of the intervals.'),
            'expect' => t('Write statuses like 200-399,403.'),
            'text' => t('The text can be up to 256 bytes long.'),
            'headers' => t('A header needs a plain name and a Vault reference.'),
            default => t('This could not be saved.'),
        };
    }

    public static function span(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => t('%d s', max(0, $seconds)),
            $seconds < 3600 => t('%d min', intdiv($seconds, 60)),
            $seconds < 86400 => $seconds % 3600 < 60 ? t('%d h', intdiv($seconds, 3600)) : t('%d h %d min', intdiv($seconds, 3600), intdiv($seconds % 3600, 60)),
            default => intdiv($seconds % 86400, 3600) === 0 ? t('%d d', intdiv($seconds, 86400)) : t('%d d %d h', intdiv($seconds, 86400), intdiv($seconds % 86400, 3600)),
        };
    }

    /** An address without its query, which can hold a key. */
    public static function shown(string $url): string
    {
        return preg_split('/[?#]/', $url)[0];
    }

    /** @param non-empty-list<array> $rows outbox rows of one kind @return array{string, string} the title, and Markdown */
    public function message(array $rows): array
    {
        $kind = $rows[0]['kind'];
        $count = count($rows);
        $name = $rows[0]['monitor']['name'];
        if ($count === 1) {
            return [match ($kind) {
                'down' => t('%s is down', $name),
                'up' => t('%s is back up', $name),
                default => t('The certificate for %s ends soon', $name),
            }, $this->detail($rows[0]) . "\n\n" . $this->link($rows[0], t('Open in Lookout'))];
        }

        return [match ($kind) {
            'down' => t('%d sites are down', $count),
            'up' => t('%d sites are back up', $count),
            default => t('%d certificates end soon', $count),
        }, implode("\n", array_map(fn (array $r): string => '- ' . $this->link($r, $r['monitor']['name']) . ' ' . $this->detail($r, false), $rows))];
    }

    /** The webhook's body. Slack and Discord refuse or ignore anything but their own field. */
    public function payload(array $rows, string $host): string
    {
        [$title, $body] = $this->message($rows);
        $text = $title . "\n" . $body;
        $value = match ($host) {
            'hooks.slack.com' => ['text' => $text],
            'discord.com', 'discordapp.com' => ['content' => mb_substr($text, 0, 1900), 'allowed_mentions' => ['parse' => []]],
            default => ['event' => $rows[0]['kind'], 'title' => $title] + (count($rows) === 1 ? $this->item($rows[0]) : ['items' => array_map($this->item(...), $rows)]),
        };

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function item(array $row): array
    {
        $m = $row['monitor'];
        $i = $row['incident'];

        return ['monitor' => ['id' => (int) $m['id'], 'name' => $m['name'], 'url' => self::shown($m['url'])]] + ($i === null ? ['certificate_ends' => gmdate(DATE_ATOM, (int) $m['cert_until'])] : ['incident' => [
            'id' => (int) $i['id'], 'reason' => $i['error'], 'status' => $i['status'] === null ? null : (int) $i['status'],
            'started_at' => gmdate(DATE_ATOM, (int) $i['started_at']), 'ended_at' => $i['ended_at'] === null ? null : gmdate(DATE_ATOM, (int) $i['ended_at']),
        ]]) + ['link' => $this->url($row)];
    }

    private function detail(array $row, bool $full = true): string
    {
        $m = $row['monitor'];
        $i = $row['incident'];
        $when = $this->helper->dt;
        $what = $m['kind'] === 'beat' ? self::plain($m['name']) : '<' . self::shown($m['url']) . '>';

        return match ($row['kind']) {
            'down' => ($full ? $what . ' ' : '') . self::error($i['error'], (int) $i['status']) . '.' . ($full
                ? ' ' . t('It started at %s.', $when->datetime($i['started_at'])) . ($i['good_at'] === null ? '' : ' ' . t('It last worked at %s.', $when->datetime($i['good_at']))) : ''),
            'up' => t('It was down for %s.', self::span((int) $i['ended_at'] - (int) $i['started_at'])),
            default => t('It ends on %s.', $when->date($m['cert_until'])),
        };
    }

    private function link(array $row, string $text): string
    {
        return '[' . self::plain($text) . '](' . $this->url($row) . ')';
    }

    private function url(array $row): string
    {
        return $row['incident'] === null
            ? $this->helper->url->to('LookoutController', 'monitor', ['plugin' => 'Lookout', 'project_id' => $row['project_id'], 'id' => $row['monitor_id']], '', true)
            : $this->helper->url->to('LookoutController', 'incident', ['plugin' => 'Lookout', 'project_id' => $row['project_id'], 'id' => $row['incident_id']], '', true);
    }

    /** A name that can't turn into a link or a heading. */
    private static function plain(string $text): string
    {
        return (string) preg_replace('/([\\\\`*_{}\[\]()#+!|<>~@-])/', '\\\\$1', $text);
    }
}
