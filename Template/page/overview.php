<?php $e = $this->lookout->e(...); $keep = array_filter(['q' => $search]) ?>
<div class="kd lk" id="lookout"<?= $selecting ? '' : ' data-live="' . $this->lookout->to('Controller', 'live', $pid, $keep + ($only ? ['only' => 'trouble'] : [])) . '"' ?>>
    <?= $this->render('Lookout:partial/head', $page) ?>
    <div class="kd-verdict lk-verdict">
        <div id="lk-say" aria-live="polite"><?= $this->render('Lookout:partial/say', ['verdict' => $verdict, 'work' => $work, 'pid' => $pid]) ?></div>
        <?php if ($manage): ?>
            <article class="kd-card lk-add">
                <header class="kd-ch"><h3><?= $this->lookout->icon('globe', 18) ?> <?= t('Add a site') ?></h3><small><?= t('Paste one or many') ?></small></header>
                <form method="post" id="lk-watch" action="<?= $this->lookout->to('ManageController', 'add', $pid) ?>" data-first="<?= $this->lookout->to('ManageController', 'first', $pid) ?>" data-wait="<?= t('Checking…') ?>" data-fail="<?= t('That did not work. Reload the page and try again.') ?>">
                    <?= $this->lookout->token() ?>
                    <textarea name="addresses" rows="1" required aria-label="<?= t('Site address') ?>" placeholder="example.com" autocapitalize="off" autocomplete="off" spellcheck="false"<?= $all === [] ? ' autofocus' : '' ?>></textarea>
                    <button class="lk-primary"><?= t('Check & watch') ?></button>
                </form>
                <p class="kd-foot"><a class="lk-link" href="<?= $this->lookout->to('ManageController', 'job', $pid) ?>"><?= t('Watch a backup or cron job instead') ?> <?= $this->lookout->icon('next', 13) ?></a></p>
            </article>
        <?php endif ?>
    </div>
    <div id="lk-receipts" class="lk-receipts" role="status"></div>
    <article class="kd-card kd-flush lk-roster" id="lk-card"<?= $all === [] ? ' hidden' : '' ?>>
        <header class="kd-ch">
            <h3><?= t('Monitors') ?></h3>
            <div class="kd-ctl">
                <nav class="kd-seg" aria-label="<?= t('Show monitors') ?>">
                    <a href="<?= $this->lookout->to('Controller', 'overview', $pid, $keep) ?>"<?= $only ? '' : ' aria-current="true"' ?>><?= t('All') ?></a>
                    <a href="<?= $this->lookout->to('Controller', 'overview', $pid, ['only' => 'trouble'] + $keep) ?>"<?= $only ? ' aria-current="true"' : '' ?>><?= t('Needs attention') ?></a>
                </nav>
                <form method="get" id="lk-search" role="search" action="<?= $this->url->dir() ?>">
                    <?php foreach (['controller' => 'LookoutController', 'action' => 'overview', 'plugin' => 'Lookout', 'project_id' => $pid] + ($only ? ['only' => 'trouble'] : []) as $name => $value): ?><input type="hidden" name="<?= $name ?>" value="<?= $e($value) ?>"><?php endforeach ?>
                    <?= $this->lookout->icon('search') ?><input type="search" name="q" value="<?= $e($search) ?>" placeholder="<?= t('Find a monitor') ?>" aria-label="<?= t('Find a monitor') ?>">
                </form>
                <?php if ($manage): ?><a class="kd-btn" href="<?= $this->lookout->to('Controller', 'overview', $pid, $selecting ? [] : ['select' => 1] + $keep) ?>"><?= $selecting ? t('Cancel') : t('Select') ?></a><?php endif ?>
            </div>
        </header>
        <?php if ($selecting && $manage): ?>
            <form method="post" id="lk-bulk" action="<?= $this->lookout->to('ManageController', 'apply', $pid) ?>">
                <?= $this->lookout->token() ?>
                <div class="lk-bulkbar">
                    <label><input type="checkbox" id="lk-every"> <?= t('All') ?></label>
                    <select name="do" aria-label="<?= t('What to do with the selected monitors') ?>">
                        <option value="pause"><?= t('Pause') ?></option><option value="resume"><?= t('Resume') ?></option>
                        <option value="mute:60"><?= t('Mute alerts for 1 hour') ?></option><option value="mute:1440"><?= t('Mute alerts for 1 day') ?></option><option value="mute:0"><?= t('Turn alerts back on') ?></option>
                        <option value="hold:60"><?= t('Maintenance for 1 hour') ?></option><option value="hold:240"><?= t('Maintenance for 4 hours') ?></option><option value="hold:0"><?= t('End maintenance') ?></option>
                        <?php foreach (\Kanboard\Plugin\Lookout\Model\Monitors::EVERY as $every): ?><option value="every:<?= $every ?>"><?= t('Check sites: %s', mb_strtolower($this->lookout->every($every))) ?></option><?php endforeach ?>
                    </select>
                    <button class="lk-primary"><?= t('Apply') ?></button>
                </div>
        <?php endif ?>
        <div id="lk-roster"<?= $selecting ? ' class="lk-picking"' : '' ?>><?= $this->render('Lookout:partial/roster', ['rows' => $rows, 'only' => $only, 'search' => $search, 'selecting' => $selecting && $manage, 'pid' => $pid]) ?></div>
        <?= $selecting && $manage ? '</form>' : '' ?>
    </article>
    <?php if ($manage): ?><p class="kd-foot lk-export" id="lk-export"<?= $all === [] ? ' hidden' : '' ?>><a href="<?= $this->lookout->to('ManageController', 'export', $pid, ['what' => 'monitors']) ?>"><?= t('Export monitors') ?></a></p><?php endif ?>
</div>
