<?php $e = $this->lookout->e(...) ?>
<article class="kd-card">
    <header class="kd-ch"><h3><?= t('What counts as working') ?></h3>
        <?php if ($manage): ?><a class="kd-btn" href="<?= $this->lookout->to('Controller', 'monitor', $pid, ['id' => $id, 'settings' => 1]) ?>#lk-settings"><?= t('Settings') ?></a><?php endif ?></header>
    <dl class="kd-dl">
        <?php if ($web): ?>
            <dt><?= t('Answer') ?></dt><dd><?= t('Status %s', str_replace(',', ', ', $options['expect'])) ?><?= $options['text'] === '' ? '' : ' · ' . t('contains "%s"', $options['text']) ?></dd>
            <dt><?= t('Asked') ?></dt><dd><?= $e($this->lookout->every((int) $m['every_s'])) ?> · <?= t('%d s to answer', (int) $options['timeout']) ?></dd>
            <dt><?= t('An outage') ?></dt><dd><?= t('Two failures 20 seconds apart') ?></dd>
            <?php if ($m['cert_until'] !== null): ?><dt><?= t('Certificate') ?></dt><dd<?= (int) $m['cert_until'] - $now < 14 * 86400 ? ' class="lk-bad"' : '' ?>><?= t('Until %s', $this->dt->date($m['cert_until'])) ?> (<?= $e($this->lookout->span(max(0, (int) $m['cert_until'] - $now))) ?>)</dd><?php endif ?>
        <?php else: ?>
            <dt><?= t('It calls') ?></dt><dd><?= $e($this->lookout->every((int) $m['every_s'])) ?></dd>
            <dt><?= t('Late after') ?></dt><dd><?= t('another %s', $this->lookout->span((int) $m['grace_s'])) ?></dd>
            <dt><?= t('Last call') ?></dt><dd><?= $m['beat_at'] === null ? t('None yet') : $e($this->dt->datetime($m['beat_at'])) ?></dd>
        <?php endif ?>
        <dt><?= t('Alerts') ?></dt><dd><?= $m['good_at'] === null ? t('Start after the first success') : ($muted ? t('Muted until %s', $this->dt->datetime($m['muted_until'])) : ($paused ? t('Off while paused') : t('On'))) ?></dd>
        <?php if ($m['source'] === 'footfall'): ?><dt><?= t('Added by') ?></dt><dd><?= t('Footfall') ?></dd><?php endif ?>
    </dl>
</article>
