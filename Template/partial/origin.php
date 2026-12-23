<?php if ($stopped !== null): ?>
    <?= t('Checks are stopped') ?>
<?php elseif ($engine['ran_at'] === 0): ?>
    <?= t('Waiting for the first run') ?>
<?php elseif ($engine['stale']): ?>
    <b class="lk-bad"><?= t('Last run %s ago', $this->lookout->span($now - $engine['ran_at'])) ?></b>
<?php else: ?>
    <i class="kd-pulse"></i> <?= t('Last run %s ago', $this->lookout->span($now - $engine['ran_at'])) ?>
<?php endif ?>
