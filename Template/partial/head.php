<header class="kd-head lk-top">
    <h2><?= $this->lookout->icon('pulse', 25) ?> Lookout</h2>
    <div class="lk-origin" id="lk-origin"><?= $this->render('Lookout:partial/origin', ['stopped' => $stopped, 'engine' => $engine, 'now' => $now]) ?></div>
</header>
<nav class="kd-chapters" aria-label="Lookout">
    <a href="<?= $this->lookout->to('Controller', 'overview', $pid) ?>"<?= $tab === 'overview' ? ' aria-current="page"' : '' ?>><?= t('Overview') ?></a>
    <a href="<?= $this->lookout->to('Controller', 'incidents', $pid) ?>"<?= $tab === 'incidents' ? ' aria-current="page"' : '' ?>><?= t('Incidents') ?><?php if ($open > 0): ?> <span class="kd-d bad"><?= $open ?></span><?php endif ?></a>
    <a href="<?= $this->lookout->to('Controller', 'issues', $pid) ?>"<?= $tab === 'issues' ? ' aria-current="page"' : '' ?>><?= t('Issues') ?><?php if ($issues > 0): ?> <span class="kd-d bad"><?= $issues ?></span><?php endif ?></a>
    <?php if ($hasFootfall): ?>
        <a href="<?= $this->lookout->to('Controller', 'found', $pid) ?>"<?= $tab === 'found' ? ' aria-current="page"' : '' ?>><?= t('Found in Footfall') ?></a>
    <?php endif ?>
    <?php if ($manage): ?>
        <a href="<?= $this->lookout->to('ManageController', 'alerts', $pid) ?>"<?= $tab === 'alerts' ? ' aria-current="page"' : '' ?>><?= t('Alerts') ?></a>
    <?php endif ?>
</nav>
<?php if ($tab !== 'overview' || $title !== t('Lookout')): ?>
    <?php if ($stopped !== null): ?>
        <p class="lk-fault"><?= t('An administrator stopped the checks on %s. Nobody knows the current state.', $this->dt->datetime($stopped['at'])) ?></p>
    <?php elseif ($engine['stale'] && $engine['ran_at'] > 0): ?>
        <p class="lk-fault"><?= t('Checks stopped %s ago. Nobody knows the current state.', $this->lookout->span($now - $engine['ran_at'])) ?></p>
    <?php endif ?>
<?php endif ?>
<?php if ($quiet > 0): ?>
    <p class="lk-fault"><?= t('An administrator stopped all alerts on %s. Nobody is told about an outage until they are back.', $this->dt->datetime($quiet)) ?></p>
<?php elseif ($ours > 0): ?>
    <p class="lk-fault"><?= t('Most sites went silent at once on %s, so this server\'s own network is the likely cause. Until sites answer again, silence is not counted as an outage.', $this->dt->datetime($ours)) ?></p>
<?php endif ?>
