<?php $e = $this->lookout->e(...); $i = $verdict['incident'] ?>
<div class="kd-say">
    <p class="kd-lede"><?= $verdict['lead'] === '' ? '' : $e($verdict['lead']) . ' ' ?><?= $verdict['bad'] ? '<em class="bad">' . $e($verdict['strong']) . '</em>' : '<strong>' . $e($verdict['strong']) . '</strong>' ?></p>
    <p class="kd-lede2"><?= $e($verdict['detail']) ?></p>
    <?php if ($i !== null): ?>
        <div class="lk-actions">
            <a class="lk-primary" href="<?= $this->lookout->to('Controller', 'incident', $pid, ['id' => $i['id']]) ?>"><?= t('View incident') ?> <?= $this->lookout->icon('arrow') ?></a>
            <?php if ($i['taken_by'] !== null): ?>
                <b><?= t('%s is on it', $this->lookout->name((int) $i['taken_by'])) ?></b>
            <?php else: ?>
                <?= $work ? $this->lookout->button($this->lookout->icon('person') . ' ' . t('I\'m on it'), 'WorkController', 'take', $pid, ['id' => $i['id']]) : '' ?>
                <span class="kd-dim"><?= t('Nobody is on it yet') ?></span>
            <?php endif ?>
        </div>
    <?php endif ?>
</div>
