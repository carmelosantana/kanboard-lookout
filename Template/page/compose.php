<?php $e = $this->lookout->e(...); $next = [15 => t('15 minutes'), 30 => t('30 minutes'), 60 => t('1 hour'), 120 => t('2 hours'), 240 => t('4 hours'), 1440 => t('1 day')] ?>
<div class="kd lk">
    <?= $this->render('Lookout:partial/head', $page) ?>
    <div class="lk-pagehead"><div><h2><?= $planned ? t('What are you going to do?') : t('What is wrong?') ?></h2><p class="kd-dim"><?= $planned ? t('Failures in this time are not an outage. It begins and ends by itself.') : t('For trouble the checks don\'t see. An outage they see is here already.') ?></p></div></div>
    <?php if ($wrong !== ''): ?><p class="lk-fault" role="alert"><?= $e($wrong) ?></p><?php endif ?>
    <article class="kd-card"><form method="post" class="lk-compose" action="<?= $this->lookout->to('IssueController', 'save', $pid) ?>"><?= $this->lookout->token() ?><input type="hidden" name="kind" value="<?= $planned ? 'planned' : 'outage' ?>">
        <label><?= t('Title') ?><input type="text" name="title" required maxlength="120" value="<?= $e($v['title']) ?>" placeholder="<?= $planned ? t('Moving the shop to a new server') : t('Emails arrive late') ?>"></label>
        <?php if ($planned): ?><div class="lk-fields"><label><?= t('Starts') ?><input type="datetime-local" name="starts" required value="<?= $e($v['starts']) ?>"></label><label><?= t('Ends') ?><input type="datetime-local" name="ends" required value="<?= $e($v['ends']) ?>"></label></div><?php endif ?>
        <?= $this->render('Lookout:partial/pick', ['monitors' => $monitors, 'chosen' => $v['monitors']]) ?>
        <label><?= t('First update') ?><textarea name="text" rows="4" maxlength="2000" placeholder="<?= t('What do you know, and what should people do now?') ?>"><?= $e($v['text']) ?></textarea></label>
        <?php if (!$planned): ?><div class="lk-fields">
            <label><?= t('Where it stands') ?><select name="stage"><?php foreach (array_diff_key($this->lookout->stages('outage'), ['over' => 1]) as $key => $label): ?><option value="<?= $key ?>"<?= $key === $v['stage'] ? ' selected' : '' ?>><?= $label ?></option><?php endforeach ?></select></label>
            <label><?= t('Next update within') ?><select name="next"><option value=""><?= t('No promise') ?></option><?php foreach ($next as $minutes => $label): ?><option value="<?= $minutes ?>"<?= (string) $minutes === (string) $v['next'] ? ' selected' : '' ?>><?= $label ?></option><?php endforeach ?></select></label>
        </div><?php endif ?>
        <div class="lk-send"><?php if ($mayShow): ?><label class="lk-tick"><input type="checkbox" name="show" value="1"<?= $v['show'] ? ' checked' : '' ?>> <?= $public ? t('Show it to visitors') : t('Show it to visitors once the project has a public page') ?></label><?php endif ?><button class="kd-btn lk-primary"><?= $planned ? t('Plan it') : t('Save') ?></button></div>
    </form></article>
</div>
