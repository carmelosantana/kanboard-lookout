<?php
$e = $this->lookout->e(...);
$options = fn (array $values, int $now, bool $every): string => implode('', array_map(fn (int $v): string => '<option value="' . $v . '"' . ($v === $now ? ' selected' : '') . '>' . $e($every ? $this->lookout->every($v) : $this->lookout->span($v)) . '</option>', $values));
?>
<div class="kd lk">
    <?= $this->render('Lookout:partial/head', $page) ?>
    <div class="lk-pagehead"><div><a class="lk-link" href="<?= $this->lookout->to('Controller', 'overview', $pid) ?>">← <?= t('Monitors') ?></a>
        <h2><?= $address === null ? t('Watch a job') : t('%s has an address', $m['name']) ?></h2></div></div>
    <article class="kd-card lk-narrow">
        <?php if ($address !== null): ?>
            <p><?= t('Call this at the end of the job. Copy it now, because it is not shown again.') ?></p>
            <div class="lk-copy"><input type="text" id="lk-address" readonly value="<?= $e($address) ?>" aria-label="<?= t('Address to call') ?>"><button type="button" class="lk-primary" data-copy="lk-address" data-done="<?= t('Copied') ?>"><?= t('Copy') ?></button></div>
            <p class="kd-foot"><?= t('In a script or a crontab, after the command:') ?></p>
            <pre class="lk-code">your-job && curl -fsS -m 10 --retry 3 -o /dev/null "<?= $e($address) ?>"</pre>
            <p class="kd-foot"><?= t('Anyone with the address can report this job as done, so keep it like a password. Alerts start after the first call.') ?></p>
            <p><a class="kd-btn" href="<?= $this->lookout->to('Controller', 'monitor', $pid, ['id' => $m['id']]) ?>"><?= t('Done') ?></a></p>
        <?php else: ?>
            <p class="kd-dim"><?= t('For backups, imports and cron jobs. The job calls Lookout when it finishes, and you hear about it when the call does not come.') ?></p>
            <?php if ($error !== null): ?><p class="lk-fault" role="alert"><?= $e($error) ?></p><?php endif ?>
            <form method="post" class="lk-form" action="<?= $this->lookout->to('ManageController', 'saveJob', $pid) ?>">
                <?= $this->lookout->token() ?>
                <p><label for="lk-name"><?= t('Name') ?></label><input type="text" id="lk-name" name="name" required maxlength="80" autofocus placeholder="<?= t('Nightly backup') ?>" value="<?= $e($values['name']) ?>"></p>
                <p><label for="lk-every"><?= t('It runs') ?></label><select id="lk-every" name="every"><?= $options([300, 900, 3600, 21600, 43200, 86400, 604800, 2592000], (int) $values['every'], true) ?></select></p>
                <p><label for="lk-grace"><?= t('It may be late by') ?></label><select id="lk-grace" name="grace"><?= $options([60, 300, 600, 1800, 3600, 10800, 43200, 86400], (int) $values['grace'], false) ?></select></p>
                <div class="kd-ctl"><button class="lk-primary"><?= t('Get the address') ?></button></div>
            </form>
        <?php endif ?>
    </article>
</div>
