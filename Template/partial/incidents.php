<?php use Kanboard\Plugin\Lookout\Model\Words; $e = $this->lookout->e(...) ?>
<?php if ($incidents === []): ?><p class="kd-none"><?= t('No outages so far.') ?></p><?php endif ?>
<?php foreach ($incidents as $i): $open = $i['ended_at'] === null; $name = $names === null ? $this->dt->datetime($i['started_at']) : ($names[$i['monitor_id']] ?? '#' . $i['monitor_id']) ?>
    <div class="lk-item">
        <div><a class="lk-strong" href="<?= $this->lookout->to('Controller', 'incident', $pid, ['id' => $i['id']]) ?>"><?= $e($name) ?></a>
            <p class="kd-fl"><?= $names === null ? '' : $e($this->dt->datetime($i['started_at'])) . ' · ' ?><?= $e(ucfirst(Words::error($i['error'], (int) $i['status']))) ?><?= (int) $i['spells'] > 1 ? ' · ' . t('went down %d times', (int) $i['spells']) : '' ?></p></div>
        <span><?php if (!$open): ?><?= t('Down for %s', $this->lookout->span((int) $i['ended_at'] - (int) $i['started_at'])) ?><?php else: ?><b class="lk-bad"><?= t('Down for %s', $this->lookout->span($now - (int) $i['started_at'])) ?></b><br><small><?= $i['taken_by'] === null ? t('Nobody is on it yet') : t('%s is on it', $this->lookout->name((int) $i['taken_by'])) ?></small><?php endif ?></span>
    </div>
<?php endforeach ?>
