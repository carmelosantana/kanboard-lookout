<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;

/** What visitors tell us. Their words go to a card on the board and stay there; here is only what they get to see of it. It never changes the state of anything. */
final class Reports extends Base
{
    public const TABLE = 'lookout_reports';
    public const TEXT = 1000;
    public const REPLY = 1000;
    /** Reports a page takes in an hour. A board is no use under a thousand cards. */
    public const HOURLY = 30;
    /** A report this long before an outage was about it. */
    private const BEFORE = 3600;

    /**
     * @param array<string, string> $sent service, what, email, and `once`, the word in the form that becomes the private link
     * @return array{status: int, fields?: array<string, string>} 303 when it was taken, now or a moment ago
     */
    public function send(array $page, array $sent, string $ip): array
    {
        $now = ($this->lookoutClock)();
        $services = array_column($this->lookoutShown->services($page), null, 'public_key');
        $service = $services[$sent['service'] ?? ''] ?? null;
        $what = self::clean($sent['what'] ?? '');
        $email = trim($sent['email'] ?? '');
        $wrong = array_filter([
            'service' => $service === null && ($sent['service'] ?? '') !== 'other' ? 'Choose what it is about.' : null,
            'what' => $what === '' ? 'Tell us what happened.' : (mb_strlen($what) > self::TEXT ? sprintf('Keep it under %d characters.', self::TEXT) : null),
            'email' => $email !== '' && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) ? 'This does not look like an email address.' : null,
        ]);
        if ($wrong !== []) {
            return ['status' => 422, 'fields' => $wrong];
        }
        $hash = hash('sha256', $sent['once']);
        if ($this->db->table(self::TABLE)->eq('secret_hash', $hash)->exists()) {
            return ['status' => 303];
        }
        if ($this->db->table(self::TABLE)->eq('page_id', $page['id'])->gt('at', $now - 3600)->count() >= self::HOURLY) {
            return ['status' => 429];
        }
        $about = $service === null ? 'Something else' : $service['name'];
        $issue = $service === null ? null : $this->openIssue((int) $service['monitor_id']);
        // Written down before it is handed in, so that a second click finds it.
        $row = $this->db->table(self::TABLE)->persist([
            'project_id' => $page['project_id'], 'page_id' => $page['id'], 'monitor_id' => $service['monitor_id'] ?? null, 'about' => $about, 'secret_hash' => $hash,
            'at' => $now, 'state' => 'received', 'issue_id' => $issue['id'] ?? null,
        ]);
        if (!$row) {
            return ['status' => 303];
        }
        $handed = $this->lookoutIntake->hand($this->lookoutShown->settings((int) $page['id'])['form'], ['service' => $about, 'what' => $what, 'email' => $email], $ip);
        if ($handed['status'] !== 202) {
            $this->db->table(self::TABLE)->eq('id', $row)->remove();

            return ['status' => $handed['status'] === 429 ? 429 : 503];
        }
        $task = $handed['task'];
        if ($task > 0) {
            $this->db->table(self::TABLE)->eq('id', $row)->update(['task_id' => $task]);
            $first = trim(strtok($what, "\n"));
            $this->taskModificationModel->update(['id' => $task, 'title' => $about . ': ' . (mb_strlen($first) > 90 ? mb_substr($first, 0, 89) . '…' : $first)], false);
            $this->relate($task, (int) ($issue['task_id'] ?? 0));
        }

        return ['status' => 303];
    }

    /** What the person with the private link sees. @return ?array{at: string, service: string, state: string, notice: ?array, reply: ?string} */
    public function receipt(array $page, string $secret): ?array
    {
        $row = $this->db->table(self::TABLE)->eq('secret_hash', hash('sha256', $secret))->eq('page_id', $page['id'])->findOne();
        if (!$row) {
            return null;
        }
        $issue = $row['issue_id'] === null ? null : $this->lookoutIssues->find((int) $row['issue_id']);

        return [
            'at' => Take::iso($row['at']), 'service' => $row['about'], 'state' => $this->state($row, $issue), 'reply' => $row['reply'],
            'notice' => $issue !== null && (int) $issue['shown'] === 1 ? ['key' => $issue['public_key'], 'title' => $issue['title']] : null,
        ];
    }

    /** received, linked, fixed or closed. A card somebody closed closes the report, unless a person already answered. */
    public function state(array $row, ?array $issue): string
    {
        if ($row['state'] !== 'received') {
            return $row['state'];
        }
        if ($issue !== null) {
            return $issue['stage'] === 'over' ? 'fixed' : 'linked';
        }
        $task = $row['task_id'] === null ? null : $this->db->table('tasks')->eq('id', $row['task_id'])->findOneColumn('is_active');

        return $row['task_id'] === null || (int) $task === 1 ? 'received' : 'closed';
    }

    /** The latest reports about this site belong to its new issue. */
    public function join(int $issue, int $monitor, int $now): void
    {
        $this->db->table(self::TABLE)->eq('monitor_id', $monitor)->eq('state', 'received')->isNull('issue_id')->gte('at', $now - self::BEFORE)->update(['issue_id' => $issue]);
    }

    public function count(int $issue): int
    {
        return $this->db->table(self::TABLE)->eq('issue_id', $issue)->count();
    }

    /**
     * Whether visitors knew before we did: how many minutes before the checks were sure, or null minutes when the checks
     * never saw it and a person wrote because of them.
     *
     * @return ?array{minutes: ?int}
     */
    public function first(array $issue): ?array
    {
        $at = $issue['kind'] === 'outage' ? $this->db->table(self::TABLE)->eq('issue_id', $issue['id'])->asc('at')->findOneColumn('at') : false;
        if (!$at) {
            return null;
        }
        $incidents = $this->lookoutIssues->incidents((int) $issue['id']);
        $seen = $incidents === [] ? (int) $issue['created_at'] : min(array_map(static fn (array $i): int => (int) $i['confirmed_at'], $incidents));
        $minutes = intdiv($seen - (int) $at, 60);

        return $minutes < 1 ? null : ['minutes' => $incidents === [] ? null : $minutes];
    }

    public function find(int $id): ?array
    {
        return $this->db->table(self::TABLE)->eq('id', $id)->findOne() ?: null;
    }

    public function link(array $report, ?array $issue): void
    {
        $this->db->table(self::TABLE)->eq('id', $report['id'])->update(['issue_id' => $issue['id'] ?? null, 'state' => 'received']);
        $this->relate((int) $report['task_id'], (int) ($issue['task_id'] ?? 0));
        $this->lookoutShown->refresh((int) $report['project_id']);
    }

    public function answer(array $report, string $reply, bool $fixed, int $now): void
    {
        $this->db->table(self::TABLE)->eq('id', $report['id'])->update(['reply' => $reply, 'replied_at' => $now, 'state' => $fixed ? 'fixed' : 'closed']);
    }

    private function openIssue(int $monitor): ?array
    {
        $ids = array_column($this->db->table('lookout_issue_monitors')->eq('monitor_id', $monitor)->findAll(), 'issue_id');

        return $ids === [] ? null : ($this->db->table(Issues::TABLE)->in('id', $ids)->eq('kind', 'outage')->neq('stage', 'over')->desc('id')->findOne() ?: null);
    }

    /** Both cards name each other. */
    private function relate(int $task, int $other): void
    {
        if ($task > 0 && $other > 0 && $task !== $other && $this->taskFinderModel->exists($other)) {
            $this->taskLinkModel->create($task, $other, 1); // "relates to", which every Kanboard has
        }
    }

    private static function clean(mixed $text): string
    {
        return is_string($text) && mb_check_encoding($text, 'UTF-8') ? trim((string) preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r\n", "\n", $text))) : '';
    }
}
