<?php
$e = $this->lookout->e(...);
$off = fn (string $channel): string => isset($stops[$channel]) ? ' <strong class="lk-bad">' . t('An administrator stopped this on %s.', $this->dt->datetime($stops[$channel])) . '</strong>' : '';
$test = fn (string $channel, bool $saved): string => $saved ? '<div data-slot="test-action"><button type="button" class="btn" data-test-url="' . $this->lookout->to('ManageController', 'test', $pid, ['channel' => $channel]) . '">' . t('Send a test') . '</button><output role="status"></output></div>' : '';
$hookSays = match ($hook) {
    null, 'ok' => '',
    'server_off' => t('Vault\'s sharing with this server is off, so the webhook can\'t be used.'),
    default => t('Vault won\'t hand this entry out. Open it there and share it with Lookout.'),
};
?>
<div class="kd lk">
    <?= $this->render('Lookout:partial/head', $page) ?>
</div>
<div data-slot="settings-page" data-layout="split" data-scope="project">
    <div data-slot="settings-intro"><p><?= t('Sent when a site or job goes down, when it is back, and when a certificate ends within 14 days. Each piece of news is sent once.') ?></p></div>
    <form method="post" action="<?= $this->lookout->to('ManageController', 'saveAlerts', $pid) ?>" data-settings-form>
        <?= $this->lookout->token() ?>
        <section data-slot="settings-section" id="lk-where"><header><h3><?= t('Where alerts go') ?></h3></header><div data-part="body">
            <div data-slot="setting" data-kind="toggle">
                <label for="lk-task"><?= t('A task on the board') ?></label>
                <p class="form-help" data-part="desc" id="lk-task-desc"><?= t('Every outage opens a task, and the recovery is a comment on it. Members hear about it the way they set in their profile.') ?><?= $off('task') ?></p>
                <div data-part="control"><input type="checkbox" role="switch" data-slot="switch" id="lk-task" name="task" value="1" aria-describedby="lk-task-desc"<?= $s['task'] ? ' checked' : '' ?>></div>
            </div>
            <div data-slot="setting" data-kind="toggle">
                <label for="lk-email"><?= t('Email the managers') ?></label>
                <p class="form-help" data-part="desc" id="lk-email-desc"><?= !$mail ? t('Kanboard has no working email settings yet.') : ($reach === 0 ? t('No manager of this project has an email address in their profile.') : ($reach === 1 ? t('Reaches one manager of this project.') : t('Reaches %d managers of this project.', $reach))) ?><?= $off('email') ?></p>
                <div data-part="control"><input type="checkbox" role="switch" data-slot="switch" id="lk-email" name="email" value="1" aria-describedby="lk-email-desc"<?= $s['email'] ? ' checked' : '' ?>><?= $test('email', $s['email']) ?></div>
            </div>
            <div data-slot="setting" data-width="lg">
                <label for="lk-hook"><?= t('Webhook') ?></label>
                <p class="form-help" data-part="desc" id="lk-hook-desc"><?= $vault || $s['hook'] !== '' ? t('For Slack, Discord or your own service. Put its address into Vault, share that entry with Lookout and paste the reference here. You can use entries that you can open yourself.') : t('Needs the Vault plugin, because a webhook\'s address works like a password.') ?><?= $off('hook') ?></p>
                <div data-part="control"><input type="text" id="lk-hook" name="hook" value="<?= $e($s['hook']) ?>" <?= $vault ? 'placeholder="vault://12/password" ' : '' ?>pattern="vault://[1-9][0-9]*/[^\/@?#\s]+" spellcheck="false" autocomplete="off" aria-describedby="lk-hook-desc lk-hook-error"<?= $hookSays === '' ? '' : ' aria-invalid="true"' ?><?= $vault || $s['hook'] !== '' ? '' : ' readonly' ?>>
                    <?= $test('hook', $s['hook'] !== '' && $hookSays === '') ?>
                    <p data-part="error" id="lk-hook-error"<?= $hookSays === '' ? ' hidden' : '' ?>><?= $hookSays ?></p></div>
            </div>
        </div></section>
        <div class="form-actions" data-slot="save-bar"><span data-part="state" role="status"><?= t('All changes saved') ?></span><button type="button" class="btn" data-action="discard"><?= t('Discard') ?></button><button type="submit" class="btn btn-blue"><?= t('Save') ?></button></div>
    </form>
    <section data-slot="settings-section" id="lk-sent" data-own-actions><header><h3><?= t('Sent in the last 7 days') ?></h3></header><div data-part="body">
        <?php if ($sent === []): ?><p><?= t('Nothing yet.') ?></p><?php else: ?>
            <div data-slot="record-list"><?php foreach ($sent as $row): ?>
                <div data-part="record">
                    <div data-part="title"><?= $e($names[$row['monitor_id']] ?? '#' . $row['monitor_id']) ?> · <?= match ($row['kind']) { 'down' => t('Down'), 'up' => t('Back up'), default => t('Certificate') } ?></div>
                    <div data-part="meta"><?= $e($this->dt->datetime($row['created_at'])) ?> · <?= match ($row['channel']) { 'task' => t('Task'), 'email' => t('Email'), default => t('Webhook') } ?> ·
                        <?= match ($row['outcome']) { 'sent' => t('Sent'), 'digest' => t('Sent with others in one message'), 'failed' => t('Could not be sent, given up'), 'late' => t('Skipped, no longer true'), 'retry' => t('Failed, will be tried again'), default => t('Waiting') } ?></div>
                    <div data-part="actions"></div>
                </div>
            <?php endforeach ?></div>
        <?php endif ?>
    </div></section>
</div>
