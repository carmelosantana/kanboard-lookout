<?php $e = $this->lookout->e(...) ?>
<div class="lk-line lk-labels" aria-hidden="true">
    <?= $selecting ? '<span></span>' : '' ?>
    <span><?= t('Name') ?></span><span><?= t('State') ?></span><span><?= t('Last checks') ?></span><span><?= t('Uptime · 24 h') ?></span><span><?= t('Response') ?></span>
</div>
<?php foreach ($rows as $row): $m = $row['m']; $beat = $m['kind'] === 'beat'; $slow = $beat || $row['status'] === 'paused' || $m['ms'] === null || $m['error'] !== null ?>
    <?php if ($selecting): ?><label class="lk-line lk-monitor lk-pick"><input type="checkbox" name="ids[]" value="<?= (int) $m['id'] ?>"><?php else: ?><a class="lk-line lk-monitor" href="<?= $this->lookout->to('Controller', 'monitor', $pid, ['id' => $m['id']]) ?>"><?php endif ?>
        <span class="lk-identity"><b><?= $e($m['name']) ?></b><small><?= $e($row['reason']) ?></small></span>
        <?= $this->lookout->state($row['status']) ?>
        <?= $beat ? '<span class="lk-strip lk-job">' . $e($this->lookout->every((int) $m['every_s'])) . '</span>' : $this->lookout->strip($row['beats']) ?>
        <span class="lk-number"><small><?= t('24 h') ?> </small><?= $e($row['up'] ?? '–') ?></span>
        <span class="lk-number"><small><?= t('Response') ?> </small><?= $slow ? '–' : $e($this->lookout->speed($m['ms'])) ?></span>
        <?= $selecting ? '' : $this->lookout->icon('next') ?>
    <?= $selecting ? '</label>' : '</a>' ?>
<?php endforeach ?>
<?php if ($rows === []): ?>
    <p class="kd-none"><?= $only && $search === '' ? t('Nothing needs attention.') : t('No matches.') ?> <a class="lk-link" href="<?= $this->lookout->to('Controller', 'overview', $pid) ?>"><?= t('Show all') ?></a></p>
<?php endif ?>
<div class="lk-legend">
    <?php foreach ($this->lookout->beatNames() as $kind => $name): ?><span><i class="<?= $kind ?>"></i><?= $e($name) ?></span><?php endforeach ?>
    <span><?= t('Newest on the right') ?></span>
</div>
