<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;
use Throwable;

/**
 * Counting and then adding is two steps, and two requests at once could both count the last free place. Whatever has a
 * limit goes through here, one at a time. The work must stay short and never touch the network.
 */
final class Turns extends Base
{
    private bool $inside = false;

    /** @template T @param callable(): T $work @return T */
    public function take(callable $work): mixed
    {
        if ($this->inside) {
            return $work();
        }
        $this->inside = true;
        $this->db->startTransaction();
        try {
            // Writing first holds this row, or all of SQLite, until the end. Nothing is read before that.
            $this->db->execute('UPDATE lookout_turns SET turn = turn + 1 WHERE id = 1');
            $result = $work();
            $this->db->closeTransaction();

            return $result;
        } catch (Throwable $e) {
            $this->db->cancelTransaction();
            throw $e;
        } finally {
            $this->inside = false;
        }
    }

    /** Counts one more thing this person started, unless they started $most of its kind in the last minute. Only inside take(). */
    public function count(string $kind, int $user, int $most, int $now, int $monitor = 0): bool
    {
        $table = 'lookout_counts';
        $this->db->table($table)->lt('at', $now - 3600)->remove();
        if ($this->db->table($table)->eq('user_id', $user)->eq('kind', $kind)->gt('at', $now - 60)->count() >= $most) {
            return false;
        }

        return $this->db->table($table)->insert(['user_id' => $user, 'kind' => $kind, 'monitor_id' => $monitor, 'at' => $now]);
    }

    /** Whether anyone started this for the monitor in the last so many seconds. */
    public function counted(string $kind, int $monitor, int $seconds, int $now): bool
    {
        return $this->db->table('lookout_counts')->eq('monitor_id', $monitor)->eq('kind', $kind)->gt('at', $now - $seconds)->exists();
    }
}
