<?php if ($this->user->isAdmin()): ?>
    <li <?= $this->app->checkMenuSelection('LookoutAdminController', '', 'Lookout') ?>><?= $this->url->link(t('Lookout'), 'LookoutAdminController', 'index', ['plugin' => 'Lookout']) ?></li>
<?php endif ?>
