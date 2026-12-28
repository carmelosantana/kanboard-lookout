<?php $e = $this->lookout->e(...) ?>
<?php foreach ($issues as $i): $over = $i['stage'] === 'over'; $from = strtotime($i['started_at']) ?>
    <div class="lk-item">
        <div><a class="lk-strong" href="<?= $this->lookout->to('Controller', 'issue', $pid, ['id' => $i['id']]) ?>"><?= $e($i['title']) ?></a>
            <p class="kd-fl"><?= $e($this->dt->datetime($from)) ?><?= $i['kind'] === 'planned' ? ' – ' . $e($this->dt->datetime(strtotime($i['ended_at']))) : ($over ? ' · ' . $e($this->lookout->span(strtotime($i['ended_at']) - $from)) : '') ?> · <?= $this->lookout->stages($i['kind'])[$i['stage']] ?><?= $i['reports'] > 0 ? ' · ' . ($i['reports'] === 1 ? t('1 report') : t('%d reports', $i['reports'])) : '' ?></p></div>
        <span><?= $this->lookout->shown($i['shown']) ?>
            <?php if ($i['overdue']): ?><br><small class="lk-bad"><?= $i['kind'] === 'planned' ? t('Should be over') : t('Update overdue') ?></small>
            <?php elseif ($i['works_since'] !== null): ?><br><small><?= t('Works again. Close it?') ?></small>
            <?php elseif (!$over && $i['kind'] === 'outage'): ?><br><small><?= $i['taken_by'] === null ? t('Nobody is on it yet') : t('Somebody is on it') ?></small><?php endif ?></span>
    </div>
<?php endforeach ?>
