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
}
