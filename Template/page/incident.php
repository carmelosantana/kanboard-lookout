<?php
use Kanboard\Plugin\Lookout\Model\Words;

$e = $this->lookout->e(...);
$isOpen = $i['ended_at'] === null;
$name = $m['name'];
$what = static function (string $facts): string {
    [$error, $status] = explode(' ', $facts . ' ');

    return Words::error($error, (int) $status);
};
$line = [];
foreach ($events as $event) {
    $who = $event['user_id'] > 0 ? $this->lookout->name((int) $event['user_id']) : '';
    $line[] = [(int) $event['at'], $event['kind'], match ($event['kind']) {
        'failed' => e('First failed check: it %s', $what($event['body'])),
        'opened' => $m['kind'] === 'beat' ? e('The outage is open') : e('Checked again, and it still %s', $what($event['body'])),
        'reopened' => e('Down again: it %s', $what($event['body'])),
        'ended' => e('Working again'),
        'taken' => e('%s is on it', $who === '' ? e('Someone') : $who),
        'note' => ($who === '' ? '' : $who . ': ') . $event['body'],
        default => $event['kind'],
    }];
}
foreach ($told as $row) {
    $line[] = [(int) $row['sent_at'], 'told', match ($row['kind'] . ' ' . $row['channel']) {
        'down task' => e('Opened a task on the board'), 'up task' => e('Noted the recovery on the task'),
        'down email', 'up email' => e('Emailed the project\'s managers'), default => e('Sent to the webhook'),
    }];
}
usort($line, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
?>
<div class="kd lk">
    <?= $this->render('Lookout:partial/head', $page) ?>
    <div class="lk-pagehead">
        <div>
            <p class="kd-dim"><?= t('Incident #%d', (int) $i['id']) ?> · <?= $e($this->dt->datetime($i['started_at'])) ?></p>
            <h2><?= $isOpen ? t('%s is down', $name) : t('%s was down', $name) ?> <span<?= $isOpen ? ' class="lk-bad"' : '' ?>>· <?= $e($this->lookout->span((int) ($i['ended_at'] ?? $now) - (int) $i['started_at'])) ?></span></h2>
            <p class="kd-dim"><?= $e(ucfirst(Words::error($i['error'], (int) $i['status']))) ?> · <a class="lk-link" href="<?= $this->lookout->to('Controller', 'monitor', $pid, ['id' => $m['id']]) ?>"><?= t('Open the monitor') ?></a></p>
        </div>
        <div class="kd-ctl">
            <?php if (!$isOpen): ?><span class="lk-state up"><?= $this->lookout->icon('up', 13) ?><?= t('Working again') ?></span>
            <?php elseif ($i['taken_by'] !== null): ?><b><?= t('%s is on it', $this->lookout->name((int) $i['taken_by'])) ?></b>
            <?php elseif ($work): ?><span class="kd-dim"><?= t('Nobody is on it yet') ?></span><?= $this->lookout->button($this->lookout->icon('person') . ' ' . t('I\'m on it'), 'WorkController', 'take', $pid, ['id' => $i['id']], 'lk-primary') ?><?php endif ?>
            <?php if ((int) $i['task_id'] > 0 && $this->user->hasProjectAccess('TaskViewController', 'show', $pid)): ?><a class="lk-link" href="<?= $this->url->href('TaskViewController', 'show', ['task_id' => $i['task_id']]) ?>"><?= t('Task #%d', (int) $i['task_id']) ?></a><?php endif ?>
        </div>
    </div>
    <div class="kd-grid kd-g2">
        <article class="kd-card">
            <header class="kd-ch"><h3><?= t('What changed') ?></h3></header>
            <div class="lk-compare">
                <div><small><?= t('Last good') ?><?= $i['good_at'] === null ? '' : ' · ' . $e($this->dt->datetime($i['good_at'])) ?></small><b><?= $i['good_at'] === null ? t('Not known') : t('Worked') ?></b><?= $i['good_ms'] === null ? '' : $e($this->lookout->speed($i['good_ms'])) ?></div>
                <div><small><?= t('First bad') ?> · <?= $e($this->dt->datetime($i['started_at'])) ?></small><b class="lk-bad"><?= $e(ucfirst(Words::error($i['error'], (int) $i['status']))) ?></b></div>
            </div>
            <?php if ((int) $i['spells'] > 1): ?><p class="kd-foot"><?= t('It came back and failed again within 10 minutes, so this is one incident with %d outages.', (int) $i['spells']) ?></p><?php endif ?>
        </article>
        <article class="kd-card">
            <header class="kd-ch"><h3><?= t('Timeline') ?></h3></header>
            <ol class="lk-timeline"><?php foreach ($line as [$at, $kind, $text]): ?><li class="<?= $kind ?>"><time datetime="<?= gmdate(DATE_ATOM, $at) ?>" title="<?= $e($this->dt->datetime($at)) ?>"><?= $e($this->dt->time($at)) ?></time><span><?= nl2br($e($text)) ?></span></li><?php endforeach ?></ol>
            <?php if ($work): ?>
                <form method="post" class="lk-note" action="<?= $this->lookout->to('WorkController', 'note', $pid) ?>"><?= $this->lookout->token() ?><input type="hidden" name="id" value="<?= (int) $i['id'] ?>">
                    <input type="text" name="text" required maxlength="1000" autocomplete="off" aria-label="<?= t('Note') ?>" placeholder="<?= t('What did you find?') ?>"><button class="kd-btn"><?= t('Add note') ?></button></form>
            <?php endif ?>
        </article>
    </div>
</div>
