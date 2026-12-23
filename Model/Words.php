<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;

/**
 * Everything Lookout says, in one place, so a page, a task and an email call the same thing by the same name. It is plain
 * text from e(), never t(), which escapes for HTML: a template escapes it once, and a task title or an API reply not at all.
 */
final class Words extends Base
{
    /** What went wrong, as a sentence that follows the site's name: "Shop answered 502". */
    public static function error(?string $error, ?int $status = null): string
    {
        return match ($error) {
            'status' => e('answered %d', (int) $status),
            'text' => e('answered, but the text you asked for is missing'),
            'timeout' => e('did not answer in time'),
            'connect' => e('refused the connection'),
            'dropped' => e('dropped the connection'),
            'dns' => e('has a name that could not be found'),
            'tls' => e('could not set up a secure connection'),
            'cert' => e('has a certificate that is not trusted'),
            'cert_expired' => e('has an expired certificate'),
            'cert_name' => e('has a certificate for another name'),
            'redirects' => e('redirects too many times'),
            'downgrade' => e('redirects from https to http'),
            'silent' => e('has not called in time'),
            'private', 'text_private' => e('leads to a private address'),
            'blocked' => e('leads to an address that is never called'),
            'port' => e('uses a port that is not allowed'),
            'headers' => e('needs a header that Vault did not hand out'),
            'headers_http' => e('needs a header from Vault, which is only sent over https'),
            'invalid' => e('has an address that can\'t be read'),
            default => e('was not checked'),
        };
    }

    /** Why an address was not added. */
    public static function refused(string $why): string
    {
        return match ($why) {
            'invalid' => e('This is not a web address.'),
            'port' => e('Only ports 80, 443, 8080 and 8443 can be watched.'),
            'dns' => e('This name could not be found. Check the spelling.'),
            'private' => e('This is a private address. An administrator can open its range.'),
            'blocked' => e('This address is never called.'),
            'watched' => e('This is watched already.'),
            'full' => e('This project has reached its number of monitors.'),
            'server_full' => e('This server has reached its number of monitors.'),
            'stopped' => e('The administrator has stopped adding monitors.'),
            'name' => e('Give it a name.'),
            'many' => e('Add up to %d at once.', Monitors::PASTE),
            'every' => e('Choose one of the intervals.'),
            'expect' => e('Write statuses like 200-399,403.'),
            'text' => e('The text can be up to 256 bytes long.'),
            'headers' => e('A header needs a plain name and a Vault reference. It looks like vault://12/password.'),
            'headers_http' => e('A header from Vault is only sent to an https address.'),
            'vault_off' => e('Vault is not handing anything out. An administrator can turn on its Server sharing.'),
            'vault_text' => e('This site gets a header from Vault. Only someone who can open that entry can change the text to look for.'),
            'vault_entry' => e('You can only use an entry if you can open it in Vault yourself. Ask its owner to share it with you.'),
            default => e('This could not be saved.'),
        };
    }

    public static function span(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => e('%d s', max(0, $seconds)),
            $seconds < 3600 => e('%d min', intdiv($seconds, 60)),
            $seconds < 86400 => $seconds % 3600 < 60 ? e('%d h', intdiv($seconds, 3600)) : e('%d h %d min', intdiv($seconds, 3600), intdiv($seconds % 3600, 60)),
            default => intdiv($seconds % 86400, 3600) === 0 ? e('%d d', intdiv($seconds, 86400)) : e('%d d %d h', intdiv($seconds, 86400), intdiv($seconds % 86400, 3600)),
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
                'down' => e('%s is down', $name),
                'up' => e('%s is back up', $name),
                default => e('The certificate for %s ends soon', $name),
            }, $this->detail($rows[0]) . "\n\n" . $this->link($rows[0], e('Open in Lookout'))];
        }

        return [match ($kind) {
            'down' => e('%d sites are down', $count),
            'up' => e('%d sites are back up', $count),
            default => e('%d certificates end soon', $count),
        }, implode("\n", array_map(fn (array $r): string => '- ' . $this->link($r, $r['monitor']['name']) . ' ' . $this->detail($r, false), $rows))];
    }

    /** The webhook's body. Slack and Discord refuse or ignore anything but their own field. */
    public function payload(array $rows, string $host): string
    {
        [$title, $body] = $this->message($rows);

        return $this->fit($title . "\n" . $body, ['event' => $rows[0]['kind'], 'title' => $title] + (count($rows) === 1 ? $this->item($rows[0]) : ['items' => array_map($this->item(...), $rows)]), $host);
    }

    public function test(string $title, string $text, string $host): string
    {
        return $this->fit($title . "\n" . $text, ['event' => 'test', 'title' => $title], $host);
    }

    private function fit(string $text, array $value, string $host): string
    {
        $value = match ($host) {
            'hooks.slack.com' => ['text' => $text],
            'discord.com', 'discordapp.com' => ['content' => mb_substr($text, 0, 1900), 'allowed_mentions' => ['parse' => []]],
            default => $value,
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
                ? ' ' . e('It started at %s.', $when->datetime($i['started_at'])) . ($i['good_at'] === null ? '' : ' ' . e('It last worked at %s.', $when->datetime($i['good_at']))) : ''),
            'up' => e('It was down for %s.', self::span((int) $i['ended_at'] - (int) $i['started_at'])),
            default => e('It ends on %s.', $when->date($m['cert_until'])),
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
