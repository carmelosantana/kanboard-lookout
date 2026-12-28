<?php $e = $this->lookout->e(...); $states = ['received' => t('Waiting'), 'linked' => t('Belongs to an issue'), 'fixed' => t('Fixed'), 'closed' => t('Closed')]; $board = $this->user->hasProjectAccess('TaskViewController', 'show', $pid) ?>
<div class="kd lk">
    <?= $this->render('Lookout:partial/head', $page) ?>
    <article class="kd-card"><header class="kd-ch"><h3><?= t('Reports from visitors') ?></h3></header>
        <p class="kd-dim"><?= t('What they wrote is on the card. Each of them has a private link that shows the state here and your answer.') ?></p>
        <?php if ($reports === []): ?><p class="kd-none"><?= t('Nothing yet.') ?></p><?php endif ?>
        <?php foreach ($reports as $r): $hidden = $this->lookout->token() . '<input type="hidden" name="report" value="' . $r['id'] . '">' ?>
            <div class="lk-item"><div><b><?= $e($r['about']) ?></b><p class="kd-fl"><?= $e($this->dt->datetime(strtotime($r['at']))) ?> · <?= $states[$r['state']] ?><?php if ($r['issue_id'] !== null): ?> · <a class="lk-link" href="<?= $this->lookout->to('Controller', 'issue', $pid, ['id' => $r['issue_id']]) ?>"><?= t('Open the issue') ?></a><?php endif ?></p>
                <?php if ($r['reply'] !== null): ?><p><?= nl2br($e($r['reply'])) ?></p><?php endif ?>
                <?php if ($manage): ?><details class="lk-fix"><summary><?= $r['reply'] === null ? t('Answer or link it') : t('Change the answer') ?></summary>
                    <form method="post" class="lk-compose" action="<?= $this->lookout->to('PageController', 'answer', $pid) ?>"><?= $hidden ?><label><?= t('Your answer') ?><textarea name="text" rows="2" required maxlength="1000"><?= $e($r['reply'] ?? '') ?></textarea></label><div class="lk-send"><label class="lk-tick"><input type="checkbox" name="fixed" value="1" checked> <?= t('It is fixed') ?></label><button class="kd-btn"><?= t('Send') ?></button></div></form>
                    <?php if ($openIssues !== [] || $r['issue_id'] !== null): ?><form method="post" class="lk-note" action="<?= $this->lookout->to('PageController', 'link', $pid) ?>"><?= $hidden ?><select name="issue" aria-label="<?= t('Issue') ?>"><option value="0"><?= t('No issue') ?></option><?php foreach ($openIssues as $o): ?><option value="<?= $o['id'] ?>"<?= $o['id'] === $r['issue_id'] ? ' selected' : '' ?>><?= $e($o['title']) ?></option><?php endforeach ?></select><button class="kd-btn"><?= t('Link') ?></button></form><?php endif ?></details><?php endif ?></div>
                <?php if ($r['task_id'] !== null && $board): ?><a class="lk-link" href="<?= $this->url->href('TaskViewController', 'show', ['task_id' => $r['task_id']]) ?>"><?= t('Task #%d', $r['task_id']) ?></a><?php endif ?></div>
        <?php endforeach ?>
    </article>
</div>
