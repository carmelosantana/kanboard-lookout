<div class="page-header"><h2><?= t('Remove this issue?') ?></h2></div>
<form method="post" action="<?= $this->lookout->to('IssueController', 'remove', $pid) ?>">
    <?= $this->lookout->token() ?><input type="hidden" name="id" value="<?= (int) $i['id'] ?>">
    <p><?= t('Its updates and notes are deleted, from the public page and its history too. The card on the board stays.') ?></p>
    <div class="form-actions"><button type="submit" class="btn btn-red"><?= t('Remove') ?></button> <?= t('or') ?> <a href="#" class="js-modal-close"><?= t('cancel') ?></a></div>
</form>
