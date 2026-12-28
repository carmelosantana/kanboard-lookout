<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use Throwable;

/**
 * What is owed to whom. Each run works it out again from the incidents, so a crash, a mute or a channel turned on late
 * loses nothing, and the outbox makes sure nothing is said twice.
 */
final class Alerts extends Base
{
    private const TABLE = 'lookout_outbox';
    public const CERT_DAYS = 14;
    /** People were told it is back. A reopened incident is news again only if it lasts. */
    private const SETTLE = 300;
    private const TRIES = 8;
    /** Seconds one message may take, and what must be left of a run to begin one. */
    private const LONGEST = 10;
    private const ROOM = 3;

    /** Whatever there is no time for stays in the outbox for the next run. */
    public function run(int $now, int $deadline): void
    {
        if ($this->lookoutSettings->stoppedAt('alerts') > 0) {
            return;
        }
        $this->queue($now);
        $this->ourNetworkIsBack($deadline);
        $this->deliver($now, $deadline, false);
    }

    /** Sends only what an earlier run had no time for. What failed is tried again after the checks, when it may be old news. */
    public function catchUp(int $now, int $deadline): void
    {
        if ($this->lookoutSettings->stoppedAt('alerts') === 0) {
            $this->deliver($now, $deadline, true);
        }
    }

    /** Seconds the next message may take, or 0 when it has to wait for the next run. */
    private function time(int $deadline): int
    {
        $left = $deadline - ($this->lookoutClock)();

        return $left < self::ROOM ? 0 : min(self::LONGEST, $left);
    }

    /** @return list<'task'|'email'|'hook'> the project's channels that are not stopped */
    public function channels(int $projectId): array
    {
        $project = $this->lookoutSettings->project($projectId);
        if (!$this->db->table('projects')->eq('id', $projectId)->eq('is_active', 1)->exists()) {
            return [];
        }

        return array_values(array_filter(['task', 'email', 'hook'], fn (string $c): bool => (bool) $project[$c] && $this->lookoutSettings->stoppedAt($c) === 0));
    }

    /** Tells the administrators, now that mail can leave again. Remembers how far it came. */
    private function ourNetworkIsBack(int $deadline): void
    {
        $since = $this->lookoutSettings->kept('ours_from');
        if ($since === 0 || $this->lookoutSettings->stoppedAt('email') > 0) {
            return;
        }
        $until = $this->lookoutSettings->kept('ours_until');
        foreach ($this->db->table('users')->eq('role', 'app-admin')->eq('is_active', 1)->neq('email', '')->gt('id', $this->lookoutSettings->kept('ours_told'))->asc('id')->findAll() as $admin) {
            if ($this->time($deadline) === 0) {
                return;
            }
            $this->lookoutSettings->keep('ours_told', (int) $admin['id']);
            // Mailing the ones before took time, in which someone may have lost the role.
            $admin = $this->reader((int) $admin['id']);
            if ($admin === null || $admin['role'] !== Role::APP_ADMIN) {
                continue;
            }
            ($this->lookoutMail)($admin, e('Lookout could not check your sites for a while'), '<p>' . htmlspecialchars(e(
                'None of the sites that show whether the internet works answered between %s and %s, so this server\'s own network was the cause. Nothing was marked down for it.',
                $this->helper->dt->datetime($since), $this->helper->dt->datetime($until)
            )) . '</p>');
        }
        $this->lookoutSettings->keep('ours_from', 0);
    }

    /** One marked message through one channel, right away. @return ?string why it could not be sent */
    public function test(int $projectId, string $channel, int $userId, int $now): ?string
    {
        if (!in_array($channel, ['email', 'hook'], true) || !in_array($channel, $this->channels($projectId), true) || $this->lookoutSettings->stoppedAt('alerts') > 0) {
            return e('Turn this on and save it first.');
        }
        $full = $this->lookoutTurns->take(function () use ($projectId, $channel, $userId, $now): bool {
            if ($this->db->table(Events::TABLE)->eq('project_id', $projectId)->eq('kind', 'tested')->gt('at', $now - 60)->count() >= 3 || !$this->lookoutTurns->count('test', $userId, 10, $now)) {
                return true;
            }
            $this->lookoutEvents->add(['id' => 0, 'project_id' => $projectId], 'tested', $channel, $now, $userId);

            return false;
        });
        if ($full) {
            return e('That was a lot of tests in a minute. Wait a little.');
        }
        $title = e('Test from Lookout');
        $text = e('This is a test. Alerts for this project arrive here.');
        try {
            if ($channel === 'email') {
                return ($this->lookoutMail)($this->userModel->getById($userId), $title, '<p>' . htmlspecialchars($text) . '</p>') ? null : e('Kanboard has no working email settings, or you have no address in your profile.');
            }
            $url = $this->lookoutSecrets->hook($projectId);

            return ($this->lookoutPost)($url, $this->lookoutWords->test($title, $text, (string) parse_url($url, PHP_URL_HOST)), self::LONGEST) ? null : e('The webhook did not accept it.');
        } catch (Throwable) {
            return e('Vault did not hand out the webhook. Share the entry with Lookout there.');
        }
    }

    private function queue(int $now): void
    {
        $open = $this->db->table(Incidents::TABLE)->columns('lookout_incidents.id AS incident_id', 'lookout_incidents.spells', 'lookout_monitors.id', 'lookout_monitors.project_id', 'lookout_monitors.state_since', 'lookout_monitors.paused_at', 'lookout_monitors.muted_until', 'lookout_monitors.held_until')
            ->join(Monitors::TABLE, 'id', 'monitor_id')->isNull('lookout_incidents.ended_at')->findAll();
        foreach ($open as $m) {
            if (!self::quiet($m, $now) && ((int) $m['spells'] === 1 || $now - (int) $m['state_since'] >= self::SETTLE)) {
                $this->put($m, 'down', "down:{$m['incident_id']}:{$m['spells']}", $this->channels((int) $m['project_id']), $now, (int) $m['incident_id']);
            }
        }

        // Only where the outage itself was told.
        $over = $this->db->table(Incidents::TABLE)->gte('ended_at', $now - 86400)->findAll();
        foreach ($over as $i) {
            $told = $this->db->table(self::TABLE)->eq('about', "down:{$i['id']}:{$i['spells']}")->in('outcome', ['sent', 'digest'])->findAllByColumn('channel');
            $channels = array_values(array_intersect($told, $this->channels((int) $i['project_id'])));
            $this->put(['id' => $i['monitor_id'], 'project_id' => $i['project_id']], 'up', "up:{$i['id']}:{$i['spells']}", $channels, $now, (int) $i['id']);
        }

        $ending = $this->db->table(Monitors::TABLE)->gt('cert_until', $now)->lte('cert_until', $now + self::CERT_DAYS * 86400)->findAll();
        foreach ($ending as $m) {
            if (!self::quiet($m, $now)) {
                $this->put($m, 'cert', "cert:{$m['id']}:{$m['cert_until']}", $this->channels((int) $m['project_id']), $now);
            }
        }
    }

    private static function quiet(array $monitor, int $now): bool
    {
        return $monitor['paused_at'] !== null || (int) $monitor['muted_until'] > $now || (int) $monitor['held_until'] > $now;
    }

    /** Whether this may go out as things are set right now. What may not waits, and is told once it may. */
    private function mayTell(array $row): bool
    {
        $monitor = $this->lookoutMonitors->find((int) $row['monitor_id']);

        return $monitor !== null && !self::quiet($monitor, ($this->lookoutClock)()) && $this->lookoutSettings->stoppedAt('alerts') === 0
            && in_array($row['channel'], $this->channels((int) $row['project_id']), true);
    }

    private function put(array $monitor, string $kind, string $about, array $channels, int $now, ?int $incident = null): void
    {
        if ($channels === []) {
            return;
        }
        $known = $this->db->table(self::TABLE)->eq('about', $about)->findAllByColumn('channel');
        foreach (array_diff($channels, $known) as $channel) {
            $this->db->table(self::TABLE)->insert([
                'project_id' => $monitor['project_id'], 'monitor_id' => $monitor['id'], 'incident_id' => $incident, 'about' => $about,
                'kind' => $kind, 'channel' => $channel, 'created_at' => $now, 'due_at' => $now,
            ]);
        }
    }

    private function deliver(int $now, int $deadline, bool $late): void
    {
        $groups = [];
        $waiting = $this->db->table(self::TABLE)->isNull('sent_at')->lte('due_at', $now)->asc('id');
        if ($late) {
            $waiting->eq('tries', 0);
        }
        foreach ($waiting->findAll() as $row) {
            $row['monitor'] = $this->lookoutMonitors->find((int) $row['monitor_id']);
            $row['incident'] = $row['incident_id'] === null ? null : $this->lookoutIncidents->find((int) $row['incident_id']);
            if (!self::stillTrue($row, $now)) {
                $this->mark([$row], ['sent_at' => $now, 'outcome' => 'late']);
            } elseif ($this->mayTell($row)) {
                $groups[$row['project_id'] . ' ' . $row['channel']][$row['kind']][] = $row;
            }
        }
        $back = $this->lookoutSettings->backAt('alerts');
        $queues = [];
        foreach ($this->fairly($groups) as $kinds) {
            $first = reset($kinds)[0];
            $left = $this->lookoutSettings->limit('alerts_hour') - $this->sentThisHour((int) $first['project_id'], $first['channel'], $now);
            $queue = [];
            foreach ($kinds as $rows) {
                // What piled up while alerts were stopped is one message, not one each.
                $old = array_filter($rows, static fn (array $r): bool => $r['incident'] !== null && (int) $r['incident']['confirmed_at'] <= $back);
                $new = array_udiff($rows, $old, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
                $messages = [...(count($old) > 1 ? [array_values($old)] : array_map(static fn (array $r): array => [$r], array_values($old))), ...array_map(static fn (array $r): array => [$r], array_values($new))];
                if ($left < count($messages)) {
                    $messages = $left < 1 ? [] : [...array_slice($messages, 0, $left - 1), array_merge(...array_slice($messages, $left - 1))];
                }
                $left -= count($messages);
                array_push($queue, ...$messages);
            }
            $queues[] = $queue;
        }
        // One message each in turn, so a project with many can't keep the others waiting.
        for ($turn = 0; $queues = array_filter($queues, static fn (array $q): bool => isset($q[$turn])); ++$turn) {
            foreach ($queues as $queue) {
                foreach ($this->parts($queue[$turn]) as $part) {
                    if ($this->time($deadline) === 0) {
                        return;
                    }
                    // Sending the ones before took time, in which someone may have changed their mind.
                    $this->send(array_values(array_filter($part, $this->mayTell(...))), count($queue[$turn]) > 1, $now, $deadline);
                }
            }
        }
    }

    /**
     * Webhooks last, because only they wait for a server of the project's choice, and whoever was served longest ago
     * first. A failed try counts as served, and so does a mail that only some have yet.
     *
     * @param array<string, array> $groups by project and channel
     */
    private function fairly(array $groups): array
    {
        $served = [];
        foreach ($groups === [] ? [] : $this->db->execute('SELECT project_id, channel, MAX(turn_at) AS served FROM lookout_outbox GROUP BY project_id, channel')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $served[$row['project_id'] . ' ' . $row['channel']] = (int) $row['served'];
        }
        // Who was never served counts from its first message, so a new project doesn't go ahead of one that waits longer.
        $since = static fn (string $key): array => [
            str_ends_with($key, 'hook'), $served[$key] ?: min(array_map(static fn (array $rows): int => (int) $rows[0]['created_at'], $groups[$key])), $served[$key] > 0,
        ];
        uksort($groups, static fn (string $a, string $b): int => $since($a) <=> $since($b));

        return $groups;
    }

    /** One message, or on the board one for each task it is about, which each start by looking at the settings and the time. */
    private function parts(array $rows): array
    {
        if ($rows[0]['channel'] !== 'task') {
            return [$rows];
        }
        $tasks = [];
        foreach ($rows as $row) {
            $task = (int) ($row['incident']['task_id'] ?? 0);
            if ($task > 0 && (int) $this->taskFinderModel->getProjectId($task) !== (int) $row['project_id']) {
                $this->letGo($task, [$row]);
                $task = 0;
                $row['incident'] = $row['incident'] === null ? null : ['task_id' => null] + $row['incident'];
            }
            $tasks[$task][] = $row;
        }

        return array_values($tasks);
    }

    private static function stillTrue(array $row, int $now): bool
    {
        $incident = $row['incident'];

        return $row['monitor'] !== null && match ($row['kind']) {
            'down' => $incident !== null && $incident['ended_at'] === null && $row['about'] === "down:{$incident['id']}:{$incident['spells']}",
            'up' => $incident !== null && $incident['ended_at'] !== null && (int) $incident['ended_at'] > $now - 86400 && $row['about'] === "up:{$incident['id']}:{$incident['spells']}",
            default => (int) $row['monitor']['cert_until'] === (int) substr((string) strrchr($row['about'], ':'), 1),
        };
    }

    /** Messages, not rows: a digest is one. */
    private function sentThisHour(int $projectId, string $channel, int $now): int
    {
        $rows = $this->db->table(self::TABLE)->eq('project_id', $projectId)->eq('channel', $channel)->gt('sent_at', $now - 3600)->in('outcome', ['sent', 'digest'])->findAll();
        $digests = array_filter($rows, static fn (array $r): bool => $r['outcome'] === 'digest');

        return count($rows) - count($digests) + count(array_unique(array_map(static fn (array $r): string => $r['kind'] . $r['sent_at'], $digests)));
    }

    /** @param bool $digest whether these rows are, or are part of, one message about several things */
    private function send(array $rows, bool $digest, int $now, int $deadline): void
    {
        // Claimed first, so two runs at once can't both send it. A crash leaves it to be tried again in five minutes.
        $rows = array_values(array_filter($rows, fn (array $r): bool => $this->db->execute('UPDATE lookout_outbox SET due_at = ?, turn_at = ? WHERE id = ? AND due_at = ? AND sent_at IS NULL', [$now + 300, ($this->lookoutClock)(), $r['id'], $r['due_at']])->rowCount() === 1));
        if ($rows === []) {
            return;
        }
        try {
            $sent = match ($rows[0]['channel']) {
                'task' => $this->toTask($rows),
                'email' => $this->toEmail($rows, min($deadline, ($this->lookoutClock)() + self::LONGEST)), // the rest of a long list waits its turn
                'hook' => $this->toHook($rows, $this->time($deadline)),
            };
        } catch (Throwable $e) {
            $this->logger->warning('Lookout: an alert could not be sent by ' . $rows[0]['channel'] . ' (' . get_class($e) . ')');
            $sent = false;
        }
        if ($sent === null) { // no time for all of it, which is not a failure
            $this->mark($rows, ['due_at' => $now]);

            return;
        }
        if ($sent) {
            $this->mark($rows, ['sent_at' => $now, 'outcome' => $digest ? 'digest' : 'sent']);

            return;
        }
        foreach ($rows as $row) {
            $tries = (int) $row['tries'] + 1;
            $this->mark([$row], $tries >= self::TRIES ? ['tries' => $tries, 'sent_at' => $now, 'outcome' => 'failed'] : ['tries' => $tries, 'due_at' => $now + min(3600, 30 * 2 ** ($tries - 1)), 'outcome' => 'retry']);
        }
    }

    private function mark(array $rows, array $values): void
    {
        $this->db->table(self::TABLE)->in('id', array_column($rows, 'id'))->update($values);
    }

    /** The outage as a task on the board, or a comment on the one it has. Kanboard then tells its members the way each of them chose. */
    private function toTask(array $rows): bool
    {
        [$title, $body] = $this->lookoutWords->message($rows);
        $kind = $rows[0]['kind'];
        $task = (int) ($rows[0]['incident']['task_id'] ?? 0);
        $project = (int) $rows[0]['project_id'];
        $said = $this->lookoutLane->say($task, $project, $title . "\n\n" . $body);
        if ($said !== null) {
            return $said;
        }
        $this->letGo($task, $rows);
        if ($kind === 'up') { // a task someone deleted needs no news of the recovery
            return true;
        }
        $task = (int) $this->taskCreationModel->create(['project_id' => $project, 'title' => $title, 'description' => $body, 'color_id' => $kind === 'down' ? 'red' : 'yellow']
            + ($kind === 'down' ? $this->lookoutLane->place($project) : [])
            + ($kind === 'cert' ? ['date_due' => min(array_map(static fn (array $r): int => (int) $r['monitor']['cert_until'], $rows))] : []));
        if ($kind === 'down') {
            $this->lookoutLane->held($task, $project, function () use ($rows, $task): void {
                $this->db->table(Incidents::TABLE)->in('id', array_column($rows, 'incident_id'))->update(['task_id' => $task]);
                $this->lookoutIssues->carded(array_map(intval(...), array_column($rows, 'incident_id')), $task);
            });
        }

        return $task > 0;
    }

    /** The task was deleted, or moved to people who have no business with this news. */
    private function letGo(int $task, array $rows): void
    {
        if ($task > 0) {
            $this->db->table(Incidents::TABLE)->in('id', array_column($rows, 'incident_id'))->eq('task_id', $task)->update(['task_id' => null]);
        }
    }

    /** Somebody who can get mail right now. */
    private function reader(int $id): ?array
    {
        return $this->db->table('users')->eq('id', $id)->eq('is_active', 1)->neq('email', '')->findOne() ?: null;
    }

    /** @return ?bool null when some managers still have to hear it. The rows remember who did. */
    private function toEmail(array $rows, int $deadline): ?bool
    {
        [$title, $body] = $this->lookoutWords->message($rows);
        $ids = array_keys($this->projectUserRoleModel->getAllUsersGroupedByRole((int) $rows[0]['project_id'])['project-manager'] ?? []);
        $told = array_values(array_intersect(...array_map(static fn (array $r): array => (array) json_decode((string) $r['told'], true), [$rows[0], ...$rows])));
        $sent = $told !== [];
        sort($ids);
        foreach (array_diff($ids, $told) as $id) {
            if ($this->time($deadline) === 0 || !array_all($rows, fn (array $r): bool => $this->mayTell($r))) {
                return null;
            }
            // Mailing the ones before took time, in which someone may have left.
            $user = $this->reader((int) $id);
            if ($user === null || $this->projectUserRoleModel->getUserRole((int) $rows[0]['project_id'], $id) !== Role::PROJECT_MANAGER) {
                continue;
            }
            if (($this->lookoutMail)($user, $title, $this->helper->text->markdown($body, true))) {
                $sent = true;
                $told[] = (int) $user['id'];
                $this->mark($rows, ['told' => json_encode(array_values($told))]);
            }
        }

        return $sent;
    }

    private function toHook(array $rows, int $seconds): bool
    {
        $project = (int) $rows[0]['project_id'];
        $url = $this->lookoutSecrets->hook($project);

        return ($this->lookoutPost)($url, $this->lookoutWords->payload($rows, (string) parse_url($url, PHP_URL_HOST)), $seconds);
    }
}
