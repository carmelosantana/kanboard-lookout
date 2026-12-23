<?php
use Kanboard\Plugin\Lookout\Model\Monitors;
use Kanboard\Plugin\Lookout\Model\Words;

$e = $this->lookout->e(...);
$id = (int) $m['id'];
$web = $m['kind'] === 'web';
$status = $row['status'];
$paused = $m['paused_at'] !== null;
$muted = (int) $m['muted_until'] > $now;
$held = (int) $m['held_until'] > $now;
$openIncident = array_find($incidents, static fn (array $i): bool => $i['ended_at'] === null);
$do = fn (string $label, string $what, string $class = 'kd-btn'): string => $this->lookout->button($label, 'ManageController', 'apply', $pid, ['ids[]' => $id, 'do' => $what, 'from' => 'monitor'], $class);
?>
<div class="kd lk">
    <?= $this->render('Lookout:partial/head', $page) ?>
    <div class="lk-pagehead">
        <div>
            <a class="lk-link" href="<?= $this->lookout->to('Controller', 'overview', $pid) ?>">← <?= t('Monitors') ?></a>
            <h2><?= $e($m['name']) ?> <?= $this->lookout->state($status) ?></h2>
            <p class="kd-dim"><?php if ($web): ?><a href="<?= $e($m['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e(Words::shown($m['url'])) ?></a><?php else: ?><?= t('A job that calls Lookout') ?> · <?= $e($this->lookout->every((int) $m['every_s'])) ?><?php endif ?></p>
        </div>
        <div class="kd-ctl">
            <?php if ($web && $work && !$paused && $stopped === null): ?>
                <?= $this->lookout->button(t('Check now'), 'WorkController', 'check', $pid, ['id' => $id], 'lk-primary') ?>
            <?php endif ?>
            <?php if ($manage): ?>
                <?php if ($muted): ?><?= $do(t('Unmute'), 'mute:0') ?><?php endif ?>
                <?php if ($held): ?><?= $do(t('End maintenance'), 'hold:0') ?><?php endif ?>
                <?php if (!$paused): ?>
                    <details class="lk-menu">
                        <summary class="kd-btn"><?= t('Quiet') ?></summary>
                        <form method="post" action="<?= $this->lookout->to('ManageController', 'apply', $pid) ?>">
                            <?= $this->lookout->token() ?><input type="hidden" name="ids[]" value="<?= $id ?>"><input type="hidden" name="from" value="monitor">
                            <p><?= t('Mute alerts, keep checking') ?></p>
                            <button name="do" value="mute:60"><?= t('1 hour') ?></button><button name="do" value="mute:480"><?= t('8 hours') ?></button><button name="do" value="mute:1440"><?= t('1 day') ?></button>
                            <p><?= t('Maintenance, left out of the uptime') ?></p>
                            <button name="do" value="hold:60"><?= t('1 hour') ?></button><button name="do" value="hold:240"><?= t('4 hours') ?></button><button name="do" value="hold:1440"><?= t('1 day') ?></button>
                        </form>
                    </details>
                <?php endif ?>
                <?= $do($paused ? t('Resume') : t('Pause'), $paused ? 'resume' : 'pause') ?>
            <?php endif ?>
        </div>
    </div>
    <div class="lk-summary">
        <p><b><?= $web && $status === 'up' && $row['calm'] && !$muted ? t('Works') : $e($row['reason']) ?></b><?php if ($openIncident !== null): ?> · <a class="lk-link" href="<?= $this->lookout->to('Controller', 'incident', $pid, ['id' => $openIncident['id']]) ?>"><?= t('Incident #%d', (int) $openIncident['id']) ?></a><?php endif ?>
            <?php if ($m['checked_at'] !== null && $web): ?><span class="kd-dim">· <?= t('Checked %s ago', $this->lookout->span($now - (int) $m['checked_at'])) ?></span><?php endif ?></p>
        <?php if ($web): ?>
            <nav class="kd-seg" aria-label="<?= t('Time range') ?>"><?php foreach (['24h' => t('24 h'), '7d' => t('7 days'), '30d' => t('30 days'), '90d' => t('90 days')] as $key => $name): ?><a href="<?= $this->lookout->to('Controller', 'monitor', $pid, ['id' => $id, 'range' => $key]) ?>"<?= $key === $range ? ' aria-current="true"' : '' ?>><?= $name ?></a><?php endforeach ?></nav>
        <?php endif ?>
    </div>
    <?php if ($web): ?>
        <?php
        $speeds = array_filter(array_column($series, 'ms'), is_int(...));
        sort($speeds);
        $highs = array_filter(array_column($series, 'high'), is_int(...));
        $step = count($series) > 1 ? $series[1]['at'] - $series[0]['at'] : 60;
        $bands = [];
        foreach (array_reverse($incidents) as $i) {
            $from = (int) floor(((int) $i['started_at'] - $series[0]['at']) / $step);
            $to = (int) floor(((int) ($i['ended_at'] ?? $now) - $series[0]['at']) / $step);
            if ($to >= 0) {
                $bands[] = ['from' => $from, 'to' => $to, 'text' => e('%s: down for %s', $this->dt->datetime($i['started_at']), $this->lookout->span((int) ($i['ended_at'] ?? $now) - (int) $i['started_at']))];
            }
        }
        ?>
        <article class="kd-card kd-flush lk-figures">
            <div class="kd-kpis">
                <?= $this->dash->kpi(e('Uptime'), $sum['percent'] ?? '–') ?>
                <?= $this->dash->kpi(e('Time checked'), $sum['known'] >= .9995 ? '100%' : number_format(floor(1000 * $sum['known']) / 10, 1) . '%') ?>
                <?= $this->dash->kpi(e('Time down'), $sum['down_s'] === 0 ? e('None') : $this->lookout->span($sum['down_s'])) ?>
                <?= $this->dash->kpi(e('Typical response'), $this->lookout->speed($speeds[intdiv(count($speeds), 2)] ?? null)) ?>
                <?= $this->dash->kpi(e('Slowest response'), $this->lookout->speed($highs === [] ? null : max($highs))) ?>
            </div>
            <div class="lk-part">
                <h3><?= t('Response time') ?></h3>
                <?= $this->dash->chart([
                    'name' => e('Response'), 'labels' => array_map(fn (array $p): string => $length > 86400 ? $this->dt->datetime($p['at']) : $this->dt->time($p['at']), $series),
                    'values' => array_column($series, 'ms'), 'bands' => $bands, 'format' => fn (int|float $v): string => $this->lookout->speed((int) $v),
                    'axis' => fn (int|float $v): string => $this->lookout->speed((int) $v), 'caption' => e('A gap means nobody checked, or it failed'), 'labelHeading' => e('Time'), 'empty' => e('No answers in this time.'),
                ]) ?>
            </div>
            <div class="lk-part">
                <header class="kd-ch"><h3><?= t('Last 90 days') ?></h3><small><?= t('One bar a day, UTC') ?></small></header>
                <?php $said = []; $bars = '' ?>
                <?php foreach ($days as $day => $d):
                    $kind = $d === null || array_sum($d) === 0 ? 'none' : ($d['down_s'] > 0 ? 'down' : ($d['up_s'] > 0 ? 'up' : 'held'));
                    $text = gmdate('Y-m-d', $day) . ' · ' . match ($kind) { 'none' => e('Not checked'), 'down' => e('Down for %s', $this->lookout->span($d['down_s'])), 'up' => e('No outage'), 'held' => e('Maintenance') };
                    $kind === 'down' && $said[] = $text;
                    $bars .= '<i class="' . $kind . '" title="' . $e($text) . '"></i>';
                endforeach ?>
                <div class="lk-days" role="img" aria-label="<?= $e($said === [] ? e('No outage in the last 90 days.') : implode('. ', $said)) ?>"><?= $bars ?></div>
                <div class="kd-ends"><span><?= gmdate('Y-m-d', array_key_first($days)) ?></span><span><?= t('Today') ?></span></div>
                <?php if ($said !== []): ?><p class="kd-foot"><?= $e(implode(' • ', array_slice(array_reverse($said), 0, 5))) ?></p><?php endif ?>
                <details class="lk-how"><summary><?= t('How the time is counted') ?></summary><p><?= t('Uptime is the share of checked seconds in which the site worked. Maintenance and time nobody checked are left out, so a gap never counts as up or down.') ?></p></details>
            </div>
        </article>
    <?php endif ?>
    <div class="kd-grid kd-g2">
        <?= $this->render('Lookout:partial/' . ($settings ? 'settings' : 'about'), $page + compact('id', 'web', 'muted', 'paused')) ?>
        <article class="kd-card">
            <header class="kd-ch"><h3><?= t('Incidents') ?></h3></header>
            <?= $this->render('Lookout:partial/incidents', ['incidents' => array_slice($incidents, 0, 5), 'names' => null, 'pid' => $pid, 'now' => $now]) ?>
        </article>
    </div>
</div>
