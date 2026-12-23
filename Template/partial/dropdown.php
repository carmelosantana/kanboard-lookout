<?php if ($this->user->hasProjectAccess('LookoutController', 'overview', $project['id'])): ?>
    <li><?= $this->url->icon('heartbeat', t('Lookout'), 'LookoutController', 'overview', ['plugin' => 'Lookout', 'project_id' => $project['id']]) ?></li>
<?php endif ?>
