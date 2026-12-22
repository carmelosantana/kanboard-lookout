<?php

namespace Kanboard\Plugin\Lookout\Model;

use Kanboard\Core\Base;

/** Jobs that call us. Hearing nothing in time is the failure. */
final class Beats extends Base
{
    private const APART = 10;

    /** @return 'ok'|'soon'|'unknown'|'stopped' */
    public function take(#[\SensitiveParameter] string $token, int $now): string
    {
        $monitor = $this->lookoutMonitors->byToken($token);
        if ($monitor === null) {
            return 'unknown';
        }
        if ($this->lookoutSettings->stoppedAt('beats') > 0) {
            return 'stopped';
        }
        $this->db->startTransaction();
        $next = $now + (int) $monitor['every_s'] + (int) $monitor['grace_s'];
        $changed = $this->db->execute('UPDATE lookout_monitors SET beat_at = ?, checked_at = ?, next_at = ? WHERE id = ? AND (beat_at IS NULL OR beat_at <= ?)', [$now, $now, $next, $monitor['id'], $now - self::APART])->rowCount();
        if ($changed === 1 && $monitor['paused_at'] === null) {
            $this->db->table('lookout_checks')->insert(['monitor_id' => $monitor['id'], 'at' => $now, 'ok' => 1]);
            $this->lookoutMonitors->update($monitor, ['good_at' => $now, 'error' => null] + ($monitor['state'] === 'up' ? [] : ['state' => 'up', 'state_since' => $now]));
            if ($monitor['state'] === 'down') {
                $this->lookoutIncidents->end($monitor, $now);
            } elseif ($monitor['state'] === 'new') {
                $this->lookoutEvents->add($monitor, 'first_ok', '', $now);
            }
        }
        $this->db->closeTransaction();

        return $changed === 1 ? 'ok' : 'soon';
    }

    /** The jobs whose time and grace have both run out. */
    public function overdue(int $now): void
    {
        if ($this->lookoutSettings->stoppedAt('beats') > 0) {
            return;
        }
        $late = $this->db->table(Monitors::TABLE)->eq('kind', 'beat')->eq('state', 'up')->isNull('paused_at')->lte('next_at', $now)->findAll();
        foreach ($late as $monitor) {
            if ((int) $monitor['held_until'] > $now || $this->lookoutSettings->project((int) $monitor['project_id'])['stopped'] > 0) {
                continue;
            }
            $this->db->startTransaction();
            $changed = $this->db->execute("UPDATE lookout_monitors SET state = 'down', state_since = ?, error = 'silent' WHERE id = ? AND state = 'up' AND next_at <= ?", [$now, $monitor['id'], $now])->rowCount();
            if ($changed === 1) {
                $this->lookoutIncidents->open($monitor, (int) $monitor['next_at'], $now, 'silent', null);
            }
            $this->db->closeTransaction();
        }
    }
}
