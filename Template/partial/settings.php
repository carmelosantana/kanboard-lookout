<?php
use Kanboard\Plugin\Lookout\Model\Monitors;

$e = $this->lookout->e(...);
$choice = function (string $name, array $values, int $now) use ($e): string {
    $values = in_array($now, $values, true) ? $values : [...$values, $now];
    sort($values);

    return '<select id="lk-' . $name . '" name="' . $name . '">' . implode('', array_map(fn (int $v): string => '<option value="' . $v . '"' . ($v === $now ? ' selected' : '') . '>' . $e($name === 'grace' ? $this->lookout->span($v) : $this->lookout->every($v)) . '</option>', $values)) . '</select>';
};
?>
<article class="kd-card" id="lk-settings">
    <header class="kd-ch"><h3><?= t('Settings') ?></h3><a class="kd-btn" href="<?= $this->lookout->to('Controller', 'monitor', $pid, ['id' => $id]) ?>"><?= t('Cancel') ?></a></header>
    <form method="post" class="lk-form" action="<?= $this->lookout->to('ManageController', 'update', $pid) ?>">
        <?= $this->lookout->token() ?><input type="hidden" name="id" value="<?= $id ?>">
        <p><label for="lk-name"><?= t('Name') ?></label><input type="text" id="lk-name" name="name" required maxlength="<?= Monitors::NAME ?>" value="<?= $e($m['name']) ?>"></p>
        <?php if ($web): ?>
            <p><label for="lk-every"><?= t('Check') ?></label><?= $choice('every', Monitors::EVERY, (int) $m['every_s']) ?></p>
            <p><label for="lk-expect"><?= t('Working answers') ?></label><input type="text" id="lk-expect" name="expect" required value="<?= $e($options['expect']) ?>" aria-describedby="lk-expect-help"><small id="lk-expect-help"><?= t('Statuses and ranges, like 200-399,403.') ?></small></p>
            <p><label for="lk-text"><?= t('The page contains') ?></label><input type="text" id="lk-text" name="text" maxlength="256" value="<?= $e($options['text']) ?>" aria-describedby="lk-text-help"><small id="lk-text-help"><?= t('Optional. Catches a page that answers but is empty or broken.') ?></small></p>
            <p><label for="lk-timeout"><?= t('Seconds to answer') ?></label><input id="lk-timeout" name="timeout" type="number" min="1" max="30" value="<?= (int) $options['timeout'] ?>"></p>
            <p><label for="lk-method"><?= t('Ask for') ?></label><select id="lk-method" name="method"><option value="GET"><?= t('The page (GET)') ?></option><option value="HEAD"<?= $options['method'] === 'HEAD' ? ' selected' : '' ?>><?= t('Only its headers (HEAD)') ?></option></select></p>
            <?php if (($vault && str_starts_with($m['url'], 'https://')) || $options['headers'] !== []): ?>
                <fieldset><legend><?= t('Request headers') ?></legend>
                    <small><?= t('For a site that needs a key. The value stays in Vault: share the entry with Lookout there and paste its reference. You can use entries that you can open yourself.') ?></small>
                    <?php foreach ([...array_map(null, array_keys($options['headers']), $options['headers']), ['', '']] as [$name, $ref]): ?>
                        <div class="lk-pair"><input type="text" name="header_name[]" value="<?= $e($name) ?>" placeholder="Authorization" aria-label="<?= t('Header name') ?>"><input type="text" name="header_ref[]" value="<?= $e($ref) ?>" placeholder="vault://12/password" aria-label="<?= t('Vault reference') ?>"></div>
                    <?php endforeach ?>
                </fieldset>
            <?php endif ?>
        <?php else: ?>
            <p><label for="lk-every"><?= t('It calls') ?></label><?= $choice('every', [300, 900, 3600, 21600, 43200, 86400, 604800, 2592000], (int) $m['every_s']) ?></p>
            <p><label for="lk-grace"><?= t('It may be late by') ?></label><?= $choice('grace', [60, 300, 600, 1800, 3600, 10800, 43200, 86400], (int) $m['grace_s']) ?></p>
        <?php endif ?>
        <div class="kd-ctl"><button class="lk-primary"><?= t('Save') ?></button></div>
    </form>
    <div class="lk-own">
        <?php if (!$web): ?>
            <div><p><b><?= t('A new address') ?></b><br><small><?= t('The old one stops working at once.') ?></small></p><?= $this->lookout->button(t('Make a new address'), 'ManageController', 'newAddress', $pid, ['id' => $id]) ?></div>
        <?php endif ?>
        <div><p><b><?= t('Stop watching') ?></b><br><small><?= t('Its history and incidents are deleted.') ?></small></p>
            <a class="kd-btn lk-danger js-modal-confirm" href="<?= $this->lookout->to('ManageController', 'confirm', $pid, ['id' => $id]) ?>"><?= t('Remove…') ?></a></div>
    </div>
</article>
