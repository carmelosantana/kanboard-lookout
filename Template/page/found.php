<?php use Kanboard\Plugin\Lookout\Model\Words; $e = $this->lookout->e(...) ?>
<div class="kd lk">
    <?= $this->render('Lookout:partial/head', $page) ?>
    <article class="kd-card">
        <header class="kd-ch"><h3><?= t('Websites in Footfall') ?></h3>
            <?php if ($manage): ?><?= $this->lookout->button($on ? t('Stop watching new ones') : t('Watch new ones automatically'), 'ManageController', 'automatic', $pid, ['on' => $on ? 0 : 1]) ?><?php endif ?></header>
        <p class="kd-dim"><?= $on ? t('A website added to Footfall in this project is watched from its next run on.') : t('New Footfall websites are left alone. Add the ones you want here.') ?></p>
        <?php foreach ($sites as $site): $monitor = $site['monitor'] ?>
            <div class="lk-item">
                <div><b><?= $e($site['name']) ?></b><p class="kd-fl"><?= $e($site['domain']) ?><?= match ($site['state']) {
                    'moved' => ' · ' . t('Footfall has a new address. Lookout still asks %s.', $monitor['host']),
                    'removed' => ' · ' . t('Someone took it off Lookout\'s list.'),
                    'refused' => ' · ' . $e(Words::refused($site['why'])),
                    'ready' => ' · ' . ($on ? t('Will be added with the next run.') : t('Not watched.')),
                    default => '',
                } ?></p></div>
                <?php if ($monitor !== null): ?><a class="kd-btn" href="<?= $this->lookout->to('Controller', 'monitor', $pid, ['id' => $monitor['id']]) ?>"><?= t('Watched') ?></a>
                <?php elseif ($manage): ?><?= $this->lookout->button($site['state'] === 'refused' ? t('Try again') : t('Watch'), 'ManageController', 'watch', $pid, ['site' => $site['id']]) ?><?php endif ?>
            </div>
        <?php endforeach ?>
        <?php if ($sites === []): ?><p class="kd-none"><?= t('Footfall has no websites in this project yet.') ?></p><?php endif ?>
    </article>
</div>
