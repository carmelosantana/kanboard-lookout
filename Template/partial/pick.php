<?php if ($monitors !== []): $chosen = array_map(intval(...), $chosen) ?>
    <fieldset class="lk-pick"><legend><?= t('What is affected') ?></legend><?php foreach ($monitors as $m): ?><label class="lk-tick"><input type="checkbox" name="monitors[]" value="<?= (int) $m['id'] ?>"<?= in_array((int) $m['id'], $chosen, true) ? ' checked' : '' ?>> <?= $this->lookout->e($m['name']) ?></label><?php endforeach ?></fieldset>
<?php endif ?>
