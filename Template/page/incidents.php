<div class="kd lk">
    <?= $this->render('Lookout:partial/head', $page) ?>
    <article class="kd-card">
        <header class="kd-ch"><h3><?= t('Incidents') ?></h3>
            <?php if ($manage && $incidents !== []): ?><a class="kd-btn" href="<?= $this->lookout->to('ManageController', 'export', $pid, ['what' => 'incidents']) ?>"><?= t('Export') ?></a><?php endif ?></header>
        <?= $this->render('Lookout:partial/incidents', ['incidents' => $incidents, 'names' => $names, 'pid' => $pid, 'now' => $now]) ?>
    </article>
</div>
