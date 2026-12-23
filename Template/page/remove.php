<div class="page-header"><h2><?= t('Stop watching %s?', $m['name']) ?></h2></div>
<form method="post" action="<?= $this->lookout->to('ManageController', 'remove', $pid) ?>">
    <?= $this->lookout->token() ?><input type="hidden" name="id" value="<?= (int) $m['id'] ?>">
    <p><?= t('Its history and incidents are deleted. Tasks on the board stay.') ?><?= $m['source'] === 'footfall' ? ' ' . t('Footfall keeps the site, and Lookout won\'t add it again by itself.') : '' ?></p>
    <div class="form-actions"><button type="submit" class="btn btn-red"><?= t('Remove') ?></button> <?= t('or') ?> <a href="#" class="js-modal-close"><?= t('cancel') ?></a></div>
</form>
