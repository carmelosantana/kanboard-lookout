<?php
$e = $this->lookout->e(...);
$over = $i['stage'] === 'over';
$planned = $i['kind'] === 'planned';
$stages = $this->lookout->stages($i['kind']);
$at = fn (?string $iso): string => $iso === null ? '' : $e($this->dt->datetime(strtotime($iso)));
$hidden = $this->lookout->token() . '<input type="hidden" name="id" value="' . $i['id'] . '">';
$next = [15 => t('15 minutes'), 30 => t('30 minutes'), 60 => t('1 hour'), 120 => t('2 hours'), 240 => t('4 hours'), 1440 => t('1 day')];
?>
<div class="kd lk">
    <?= $this->render('Lookout:partial/head', $page) ?>
    <div class="lk-pagehead">
        <div>
            <p class="kd-dim"><?= $planned ? t('Planned work') : t('Outage') ?> · <?= $at($i['started_at']) ?><?= $planned ? ' – ' . $at($i['ended_at']) : '' ?></p>
            <h2><?= $e($i['title']) ?> <?= $this->lookout->shown($i['shown']) ?></h2>
            <p class="kd-dim"><?= $stages[$i['stage']] ?><?php if ($i['next_update_by'] !== null): ?> · <span<?= $i['overdue'] ? ' class="lk-bad"' : '' ?>><?= $i['overdue'] ? t('The next update was promised by %s', $at($i['next_update_by'])) : t('Next update by %s', $at($i['next_update_by'])) ?></span><?php endif ?>
                <?php if ($i['promises']['kept'] + $i['promises']['late'] > 0): ?> · <?= t('%d of %d updates came in time', $i['promises']['kept'], $i['promises']['kept'] + $i['promises']['late']) ?><?php endif ?></p>
        </div>
        <div class="kd-ctl">
            <?php if ($over): ?><span class="lk-state up"><?= $this->lookout->icon('up', 13) ?><?= t('Over') ?></span>
            <?php elseif ($i['taken_by'] !== null): ?><b><?= t('%s is on it', $this->lookout->name((int) $row['taken_by'])) ?></b>
            <?php elseif ($work): ?><span class="kd-dim"><?= t('Nobody is on it yet') ?></span><?= $this->lookout->button($this->lookout->icon('person') . ' ' . t('I\'m on it'), 'WorkController', 'takeIssue', $pid, ['id' => $i['id']], 'lk-primary') ?><?php endif ?>
        </div>
    </div>
    <?php if ($i['works_since'] !== null): ?><p class="lk-hint"><?= t('The checks have passed since %s. If it is fixed, write a last update and choose "%s".', $at($i['works_since']), $stages['over']) ?></p><?php endif ?>
    <?php if ($planned && !$over && !$i['maintenance']): ?><p class="lk-hint"><?= t('An agent planned this. Its sites are watched as usual until a person saves the plan under "%s".', t('Change the title, the sites or the time')) ?></p><?php endif ?>
    <div class="kd-grid kd-g2">
        <article class="kd-card lk-out">
            <header class="kd-ch"><h3><?= $this->lookout->icon('globe') ?> <?= t('On the page') ?></h3>
                <?php if ($mayShow && $i['shown']): ?><?= $this->lookout->button(t('Take it off the page'), 'IssueController', 'visible', $pid, ['id' => $i['id'], 'on' => 0]) ?><?php endif ?></header>
            <?php if ($pages === []): ?><p class="kd-dim"><?= t('This project has no public page yet. What you write is kept for when it has one.') ?></p>
            <?php elseif (!$i['shown']): ?><p class="kd-dim"><?= $incidents !== [] && (int) $row['shown'] === 0 ? t('Visitors see that it does not work, and nothing more.') : t('Visitors can\'t read this.') ?></p><?php endif ?>
            <?php if ($mayWrite): ?>
                <form method="post" class="lk-compose" action="<?= $this->lookout->to('IssueController', 'write', $pid) ?>"><?= $hidden ?>
                    <?php if (!$i['shown'] && $mayShow): ?><label><?= t('Title') ?><input type="text" name="title" maxlength="120"<?= $i['written'] ? ' value="' . $e($i['title']) . '"' : ' placeholder="' . t('Checkout fails for some people') . '"' ?>></label><?php endif ?>
                    <label><?= t('Update') ?><textarea name="text" rows="3" required maxlength="2000" placeholder="<?= t('What do you know, and what should people do now?') ?>"></textarea></label>
                    <div class="lk-fields">
                        <label><?= t('Where it stands') ?><select name="stage"><?php foreach ($stages as $key => $label): ?><option value="<?= $key ?>"<?= $key === $i['stage'] ? ' selected' : '' ?>><?= $label ?></option><?php endforeach ?></select></label>
                        <?php if (!$planned): ?><label><?= t('Next update within') ?><select name="next"><option value=""><?= t('No promise') ?></option><?php foreach ($next as $minutes => $label): ?><option value="<?= $minutes ?>"<?= $minutes === 30 && !$over ? ' selected' : '' ?>><?= $label ?></option><?php endforeach ?></select></label><?php endif ?>
                    </div>
                    <div class="lk-send"><?php if ($mayShow && !$i['shown']): ?><label class="lk-tick"><input type="checkbox" name="show" value="1" checked> <?= t('Show it to visitors') ?></label><?php endif ?><button class="kd-btn lk-primary"><?= $i['shown'] ? t('Publish the update') : t('Save the update') ?></button></div>
                    <?php if (!$planned): ?><p class="kd-foot"><?= t('The page shows the time you promise. If it passes without an update, the page says so.') ?></p><?php endif ?>
                </form>
            <?php endif ?>
            <?php if ($i['updates'] !== []): ?><ol class="lk-timeline"><?php foreach (array_reverse($i['updates']) as $u): ?>
                <li><time datetime="<?= $e($u['at']) ?>" title="<?= $at($u['at']) ?>"><?= $e($this->dt->time(strtotime($u['at']))) ?></time><div><b><?= $stages[$u['stage']] ?></b><?= $u['edited_at'] !== null ? ' <small class="kd-dim">' . t('changed') . '</small>' : '' ?><br><?= nl2br($e($u['text'])) ?>
                    <?php if ($mayWrite): ?><details class="lk-fix"><summary><?= t('Correct it') ?></summary><form method="post" action="<?= $this->lookout->to('IssueController', 'correct', $pid) ?>"><?= $hidden ?><input type="hidden" name="update" value="<?= $u['id'] ?>"><textarea name="text" rows="3" required maxlength="2000" aria-label="<?= t('Update') ?>"><?= $e($u['text']) ?></textarea><button class="kd-btn"><?= t('Save') ?></button></form></details><?php endif ?></div></li>
            <?php endforeach ?></ol><?php endif ?>
        </article>
        <article class="kd-card lk-in">
            <header class="kd-ch"><h3><?= $this->lookout->icon('person') ?> <?= t('Only your team') ?></h3><?php if ($i['task_id'] !== null && $this->user->hasProjectAccess('TaskViewController', 'show', $pid)): ?><a class="lk-link" href="<?= $this->url->href('TaskViewController', 'show', ['task_id' => $i['task_id']]) ?>"><?= t('Task #%d', $i['task_id']) ?></a><?php endif ?></header>
            <?php if ($i['notes'] === []): ?><p class="kd-dim"><?= t('Notes here are never on the page.') ?></p><?php else: ?>
                <ol class="lk-timeline"><?php foreach ($i['notes'] as $n): ?><li><time datetime="<?= $e($n['at']) ?>" title="<?= $at($n['at']) ?>"><?= $e($this->dt->time(strtotime($n['at']))) ?></time><span><?= $n['by'] === null ? '' : '<b>' . $this->lookout->called($n['by']) . '</b> ' ?><?= nl2br($e($n['text'])) ?></span></li><?php endforeach ?></ol><?php endif ?>
            <?php if ($work): ?><form method="post" class="lk-note" action="<?= $this->lookout->to('WorkController', 'noteIssue', $pid) ?>"><?= $hidden ?><input type="text" name="text" required maxlength="2000" autocomplete="off" aria-label="<?= t('Note') ?>" placeholder="<?= t('What did you find?') ?>"><button class="kd-btn"><?= t('Add note') ?></button></form><?php endif ?>
            <?php if ($incidents !== []): ?><h4><?= t('What the checks saw') ?></h4><?= $this->render('Lookout:partial/incidents', ['incidents' => $incidents, 'names' => $names, 'pid' => $pid, 'now' => $now]) ?><?php endif ?>
            <?php if ($i['reports'] > 0): ?><p class="kd-foot"><a class="lk-link" href="<?= $this->lookout->to('Controller', 'reports', $pid) ?>"><?= $i['reports'] === 1 ? t('1 visitor reported this') : t('%d visitors reported this', $i['reports']) ?></a></p><?php endif ?>
            <?php if ($mayWrite): ?>
                <details class="lk-fix"><summary><?= t('Change the title, the sites or the time') ?></summary><form method="post" class="lk-compose" action="<?= $this->lookout->to('IssueController', 'edit', $pid) ?>"><?= $hidden ?>
                    <label><?= t('Title') ?><input type="text" name="title" required maxlength="120" value="<?= $e($i['title']) ?>"></label>
                    <?php if ($planned && !$over): ?><div class="lk-fields"><label><?= t('Starts') ?><input type="datetime-local" name="starts" required value="<?= date('Y-m-d\TH:i', (int) $row['started_at']) ?>"></label><label><?= t('Ends') ?><input type="datetime-local" name="ends" required value="<?= date('Y-m-d\TH:i', (int) $row['ended_at']) ?>"></label></div><?php endif ?>
                    <?= $this->render('Lookout:partial/pick', ['monitors' => $monitors, 'chosen' => $i['monitor_ids']]) ?>
                    <button class="kd-btn"><?= t('Save') ?></button></form></details>
                <p class="kd-foot"><a class="lk-danger js-modal-confirm" href="<?= $this->lookout->to('IssueController', 'confirm', $pid, ['id' => $i['id']]) ?>"><?= t('Remove this issue…') ?></a></p>
            <?php endif ?>
        </article>
    </div>
</div>
