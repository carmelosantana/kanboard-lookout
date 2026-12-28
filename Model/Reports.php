<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;

/** What visitors tell us. Their words go to a card on the board and stay there; here is only what they get to see of it. It never changes the state of anything. */
final class Reports extends Base
{
    public const TABLE = 'lookout_reports';
    public const TEXT = 1000;
    public const REPLY = 1000;
    /** Reports a page takes in an hour, from here to twice as many. A board is no use under a thousand cards. */
    private const HOURLY = 20;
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
        $form = $this->lookoutShown->settings((int) $page['id'])['form'];
        $about = $service === null ? 'Something else' : $service['name'];
        // Written down before it is handed in, so that a second click finds it and its place in the hour is taken.
        $row = $this->lookoutTurns->take(function () use ($page, $service, $about, $hash, $now, $form): int {
            $all = fn () => $this->db->table(self::TABLE);
            $issue = $service === null ? null : $this->openIssue((int) $service['monitor_id']);

            return match (true) {
                $all()->eq('secret_hash', $hash)->exists() => 0,
                $all()->eq('page_id', $page['id'])->gt('at', $now - 3600)->count() >= self::most((int) $page['id'], $form, $now) => -1,
                default => (int) $all()->persist([
                    'project_id' => $page['project_id'], 'page_id' => $page['id'], 'monitor_id' => $service['monitor_id'] ?? null, 'about' => $about, 'secret_hash' => $hash,
                    'at' => $now, 'state' => 'received', 'issue_id' => $issue['id'] ?? null,
                ]),
            };
        });
        if ($row < 1) {
            return ['status' => $row === 0 ? 303 : 429];
        }
        $handed = $this->lookoutIntake->hand($form, ['service' => $about, 'what' => $what, 'email' => $email], $ip);
        if ($handed['status'] !== 202) {
            $this->db->table(self::TABLE)->eq('id', $row)->remove();

            return ['status' => $handed['status'] === 429 ? 429 : 503];
        }
        $task = $handed['task'];
        $this->lookoutLane->held($task, (int) $page['project_id'], function () use ($row, $task, $what, $about): void {
            $this->db->table(self::TABLE)->eq('id', $row)->update(['task_id' => $task]);
            $first = trim(strtok($what, "\n"));
            $this->taskModificationModel->update(['id' => $task, 'title' => $about . ': ' . (mb_strlen($first) > 90 ? mb_substr($first, 0, 89) . '…' : $first)], false);
            $this->point($row);
        });

        return ['status' => 303];
    }

    /**
     * The limit is another one each hour. Whoever fills it up learns that it is full, and not how many reports were there
     * before. The form's id is a secret of ours.
     */
    public static function most(int $page, string $form, int $now): int
    {
        return self::HOURLY + hexdec(substr(hash_hmac('sha256', $page . ' ' . intdiv($now, 3600), $form), 0, 8)) % (self::HOURLY + 1);
    }

    /** What the person with the private link sees. @return ?array{at: string, service: string, state: string, notice: ?array, reply: ?string} */
    public function receipt(array $page, string $secret): ?array
    {
        $row = $this->db->table(self::TABLE)->eq('secret_hash', hash('sha256', $secret))->eq('page_id', $page['id'])->findOne();
        if (!$row) {
            return null;
        }
        $issue = $row['issue_id'] === null ? null : $this->lookoutIssues->find((int) $row['issue_id']);

        $notice = $issue === null ? null : $this->lookoutPublic->notice($page, $issue['public_key']);
        if ($issue !== null && $notice === null) {
            // Not on this page, so it goes by what the page does show: the outages of its own sites. What nobody showed and no check saw is said by whoever linked it.
            $facts = $this->lookoutPublic->facts($page, $issue);
            $over = $facts === null ? $issue['stage'] === 'over' : $facts !== [] && array_all($facts, static fn (array $i): bool => $i['ended_at'] !== null);
            $issue['stage'] = $over ? 'over' : 'looking';
        }

        return [
            'at' => Take::iso($row['at']), 'service' => $row['about'], 'state' => $this->state($row, $issue), 'reply' => $row['reply'],
            'notice' => $notice === null ? null : ['key' => $notice['key'], 'title' => $notice['title']],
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
        if ($row['task_id'] === null) {
            return 'received';
        }
        $task = $this->db->table('tasks')->eq('id', $row['task_id'])->columns('project_id', 'is_active')->findOne();

        // What another project does with a card that moved there is not told here.
        return $task && ((int) $task['is_active'] === 1 || (int) $task['project_id'] !== (int) $row['project_id']) ? 'received' : 'closed';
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
     * @param ?int $at the first report on this page about it
     * @param ?list<array> $incidents the outages this page knows of, or null when the checks saw nothing at all
     * @return ?array{minutes: ?int}
     */
    public static function first(array $issue, ?int $at, ?array $incidents): ?array
    {
        if ($at === null || $incidents === []) {
            return null;
        }
        $seen = $incidents === null ? (int) $issue['created_at'] : min(array_map(static fn (array $i): int => (int) $i['confirmed_at'], $incidents));
        $minutes = intdiv($seen - $at, 60);

        return $minutes < 1 ? null : ['minutes' => $incidents === null ? null : $minutes];
    }

    public function find(int $id): ?array
    {
        return $this->db->table(self::TABLE)->eq('id', $id)->findOne() ?: null;
    }

    public function link(array $report, ?array $issue): void
    {
        $this->db->table(self::TABLE)->eq('id', $report['id'])->update(['issue_id' => $issue['id'] ?? null, 'state' => 'received']);
        $this->lookoutShown->refresh((int) $report['project_id']);
    }

    public function answer(array $report, string $reply, bool $fixed, int $now): void
    {
        $this->db->table(self::TABLE)->eq('id', $report['id'])->update(['reply' => $reply, 'replied_at' => $now, 'state' => $fixed ? 'fixed' : 'closed']);
    }

    /**
     * What a new report about this site belongs to, as far as its page says so already: something written, or an outage of
     * this very site. Anything else is a draft or was taken off the page, and the sender would read that we know about it.
     */
    private function openIssue(int $monitor): ?array
    {
        $open = fn () => $this->db->table(Issues::TABLE)->eq('kind', 'outage')->neq('stage', 'over')->desc('id');
        $down = $this->db->table(Incidents::TABLE)->columns('id')->eq('monitor_id', $monitor)->isNull('ended_at');

        return $open()->eq('shown', 1)->inSubquery('id', $this->db->table('lookout_issue_monitors')->columns('issue_id')->eq('monitor_id', $monitor))->findOne()
            ?: ($open()->eq('shown', 0)->inSubquery('id', $this->db->table('lookout_issue_incidents')->columns('issue_id')->inSubquery('incident_id', $down))->findOne() ?: null);
    }

    /**
     * The card of a report ends with the way to its issue. Kanboard's own links between cards are no use here: they show
     * the other card's title, project and column to people who may not open it, also after it went to another project.
     */
    public function point(int $id): void
    {
        $report = $this->find($id);
        $task = (int) ($report['task_id'] ?? 0);
        $this->lookoutLane->held($task, (int) ($report['project_id'] ?? 0), fn () => $this->pointNow($this->find($id), $task)); // read again: somebody may have linked it to another one
    }

    private function pointNow(?array $report, int $task): void
    {
        if ((int) ($report['task_id'] ?? 0) !== $task) {
            return;
        }
        $issue = $report['issue_id'] === null ? null : $this->lookoutIssues->find((int) $report['issue_id']);
        $text = (string) $this->db->table('tasks')->eq('id', $task)->findOneColumn('description');
        $new = preg_replace('/\n\n\[' . preg_quote(e('Open the issue'), '/') . '\]\([^()\s]*\)\z/', '', $text) . ($issue === null ? '' : "\n\n" . $this->lookoutLane->link($issue));
        if ($new !== $text) {
            $this->taskModificationModel->update(['id' => $task, 'description' => $new], false);
        }
    }

    private static function clean(mixed $text): string
    {
        return is_string($text) && mb_check_encoding($text, 'UTF-8') ? trim((string) preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r\n", "\n", $text))) : '';
    }
}
