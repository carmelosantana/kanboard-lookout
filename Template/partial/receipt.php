<?php
/** What became of one pasted line. A refused one says why, a new one says what the first check found. */
use Kanboard\Plugin\Lookout\Model\Monitors;
use Kanboard\Plugin\Lookout\Model\Words;

$e = $this->lookout->e(...);
$worked = $refused === null && $m['good_at'] !== null;
$looked = $refused === null && $m['checked_at'] !== null;
?>
<?php if ($refused !== null): ?>
    <div class="lk-receipt">
        <p><b><?= $e(mb_strimwidth($line, 0, 120, '…')) ?></b> · <?= $e(Words::refused($refused)) ?></p>
        <?php if ($m !== null): ?><a class="kd-btn" href="<?= $this->lookout->to('Controller', 'monitor', $pid, ['id' => $m['id']]) ?>"><?= t('Open') ?></a><?php endif ?>
    </div>
<?php elseif (!$done): ?>
    <div class="lk-receipt"><p><?= t('Checking %s from this server…', Words::shown($m['url'])) ?></p></div>
<?php else: ?>
    <div class="lk-receipt" data-state="<?= $worked ? 'up' : 'new' ?>">
        <div>
            <p><?= $this->lookout->state(Monitors::status($m, $now)) ?> <b><?= t('Watching %s', $m['name']) ?></b>
                <?= $looked ? '· ' . ($worked ? t('Answered %d', (int) $m['status']) . ' · ' . $e($this->lookout->speed($m['ms'])) : $e(Words::error($m['error'], (int) $m['status']))) : '' ?></p>
            <p class="kd-fl"><?= $e(Words::shown($m['url'])) ?> ·
                <?= $worked ? t('Alerts are on') : ($looked ? t('Alerts start after the first success') : t('The first check runs within a minute')) ?><?php if ($m['cert_until'] !== null): ?> ·
                <?= t('Certificate for another %s', $this->lookout->span((int) $m['cert_until'] - $now)) ?><?php endif ?></p>
        </div>
        <div class="kd-ctl">
            <?php if ($m['error'] === 'status' && in_array((int) $m['status'], [401, 403, 429], true)): ?>
                <?= $this->lookout->button(t('Count %d as working', (int) $m['status']), 'ManageController', 'update', $pid, ['id' => $m['id'], 'expect' => '200-399,' . (int) $m['status']]) ?>
            <?php endif ?>
            <a class="kd-btn" href="<?= $this->lookout->to('Controller', 'monitor', $pid, ['id' => $m['id'], 'settings' => 1]) ?>"><?= t('Settings') ?></a>
            <?= $this->lookout->button(t('Undo'), 'ManageController', 'remove', $pid, ['id' => $m['id'], 'undo' => 1], 'kd-btn', ' data-undo') ?>
        </div>
    </div>
<?php endif ?>
