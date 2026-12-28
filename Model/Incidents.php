<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lookout\Engine\Judge;

/** Outages, from the first failure to the recovery. A site that comes and goes stays one incident. */
final class Incidents extends Base
{
    public const TABLE = 'lookout_incidents';
    public const NOTE = 1000;
    public const NOTES = 100;

    public function open(array $monitor, int $started, int $at, ?string $error, ?int $status): int
    {
        $last = $this->db->table(self::TABLE)->eq('monitor_id', $monitor['id'])->desc('id')->findOne();
        if ($last !== null && $last !== false && ($last['ended_at'] === null || $started - (int) $last['ended_at'] <= Judge::FLAP)) {
            $id = (int) $last['id'];
            if ($last['ended_at'] !== null) {
                $this->db->table(self::TABLE)->eq('id', $id)->update([
                    'ended_at' => null, 'spells' => (int) $last['spells'] + 1, 'taken_by' => null, 'taken_at' => null, 'error' => $error, 'status' => $status,
                ]);
                $this->lookoutEvents->add($monitor, 'reopened', self::facts($error, $status), $at, 0, $id);
                $this->lookoutIssues->follow($monitor, $id, $started, $at);
            }

            return $id;
        }
        $this->db->table(self::TABLE)->insert([
            'project_id' => $monitor['project_id'], 'monitor_id' => $monitor['id'], 'started_at' => $started, 'confirmed_at' => $at,
            'error' => $error, 'status' => $status, 'good_at' => $monitor['good_at'], 'good_ms' => $monitor['good_ms'],
        ]);
        $id = (int) $this->db->getLastId();
        $this->lookoutEvents->add($monitor, 'failed', self::facts($error, $status), $started, 0, $id);
        $this->lookoutEvents->add($monitor, 'opened', self::facts($error, $status), $at, 0, $id);
        $this->lookoutIssues->follow($monitor, $id, $started, $at);

        return $id;
    }

    public function end(array $monitor, int $at): void
    {
        $open = $this->db->table(self::TABLE)->eq('monitor_id', $monitor['id'])->isNull('ended_at')->findOne();
        if ($open) {
            $this->db->table(self::TABLE)->eq('id', $open['id'])->update(['ended_at' => $at]);
            $this->lookoutEvents->add($monitor, 'ended', '', $at, 0, (int) $open['id']);
            $this->lookoutIssues->recovered((int) $open['id'], $at);
        }
    }

    public function find(int $id): ?array
    {
        return $this->db->table(self::TABLE)->eq('id', $id)->findOne() ?: null;
    }

    /** Someone is on it. The first to say so is kept. */
    public function take(array $incident, int $user, int $at): bool
    {
        $taken = $incident['ended_at'] === null && $this->db->execute('UPDATE lookout_incidents SET taken_by = ?, taken_at = ? WHERE id = ? AND taken_by IS NULL', [$user, $at, $incident['id']])->rowCount() === 1;
        if ($taken) {
            $this->lookoutEvents->add(['id' => (int) $incident['monitor_id'], 'project_id' => (int) $incident['project_id']], 'taken', '', $at, $user, (int) $incident['id']);
            $this->lookoutIssues->takenWith((int) $incident['id'], $user, $at);
        }

        return $taken;
    }

    /** @return ?string why the note is refused: empty, long or full */
    public function note(array $incident, string $text, int $user, int $at): ?string
    {
        $text = trim((string) preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r\n", "\n", $text)));
        if ($text === '') {
            return 'empty';
        }
        if (mb_strlen($text) > self::NOTE) {
            return 'long';
        }

        return $this->lookoutTurns->take(function () use ($incident, $text, $user, $at): ?string {
            if ($this->db->table(Events::TABLE)->eq('incident_id', $incident['id'])->eq('kind', 'note')->count() >= self::NOTES) {
                return 'full';
            }
            $this->lookoutEvents->add(['id' => (int) $incident['monitor_id'], 'project_id' => (int) $incident['project_id']], 'note', $text, $at, $user, (int) $incident['id']);

            return null;
        });
    }

    /** Kept as our own words for it, never the site's. */
    private static function facts(?string $error, ?int $status): string
    {
        return trim($error . ' ' . $status);
    }
}
