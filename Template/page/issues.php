<?php $e = $this->lookout->e(...); $live = array_filter($pages, static fn (array $p): bool => $p['published_at'] !== null) ?>
<div class="kd lk">
    <?= $this->render('Lookout:partial/head', $page) ?>
    <div class="lk-pagehead">
        <div><h2><?= $running === [] ? t('Nothing is wrong.') : (count($running) === 1 ? t('One thing is open.') : t('%d things are open.', count($running))) ?></h2>
            <p class="kd-dim"><?= $live === [] ? t('Visitors can\'t read any of this, because no page is published.') : t('An outage starts here by itself. Visitors read what a manager writes.') ?></p></div>
        <?php if ($manage): ?><div class="kd-ctl">
            <a class="kd-btn" href="<?= $this->lookout->to('IssueController', 'create', $pid, ['kind' => 'planned']) ?>"><?= t('Plan work') ?></a>
            <a class="kd-btn lk-primary" href="<?= $this->lookout->to('IssueController', 'create', $pid) ?>"><?= t('Report trouble') ?></a>
        </div><?php endif ?>
    </div>
    <div class="kd-grid kd-g2">
        <div class="lk-stack">
            <?php if ($running !== []): ?><article class="kd-card"><header class="kd-ch"><h3><?= t('Open') ?></h3></header><?= $this->render('Lookout:partial/issues', ['issues' => $running, 'pid' => $pid]) ?>
                <?php if (array_any($running, static fn (array $i): bool => !$i['written'])): ?><p class="kd-foot"><?= t('Nobody wrote to visitors yet about what is only your team\'s.') ?></p><?php endif ?></article><?php endif ?>
            <?php if ($ahead !== []): ?><article class="kd-card"><header class="kd-ch"><h3><?= t('Planned') ?></h3></header><?= $this->render('Lookout:partial/issues', ['issues' => $ahead, 'pid' => $pid]) ?></article><?php endif ?>
            <article class="kd-card"><header class="kd-ch"><h3><?= t('Over') ?></h3></header><?php if ($past === []): ?><p class="kd-none"><?= t('Nothing yet.') ?></p><?php endif ?><?= $this->render('Lookout:partial/issues', ['issues' => $past, 'pid' => $pid]) ?></article>
        </div>
        <div class="lk-stack">
            <article class="kd-card"><header class="kd-ch"><h3><?= t('Public pages') ?></h3></header>
                <?php if (!$porch): ?><p class="kd-none"><?= t('Install the Porch plugin to show visitors whether your sites work, on this address or on your own domain.') ?></p>
                <?php elseif ($pages === []): ?><p class="kd-none"><?= t('None yet.') ?></p><?php endif ?>
                <?php foreach ($pages as $p): $isLive = $p['published_at'] !== null ?>
                    <div class="lk-item"><div><?php if ($manage): ?><a class="lk-strong" href="<?= $this->lookout->to('PageController', 'page', $pid, ['id' => $p['id']]) ?>"><?= $e($p['title']) ?></a><?php else: ?><b><?= $e($p['title']) ?></b><?php endif ?>
                        <p class="kd-fl"><?php if ($isLive): ?><a href="<?= $e($p['address']) ?>" target="_blank" rel="noopener"><?= $e(preg_replace('~^https?://|/$~', '', $p['address'])) ?></a><?php else: ?><?= t('Draft, nobody outside can open it') ?><?php endif ?></p></div></div>
                <?php endforeach ?>
                <?php if ($porch && $manage): ?><p class="kd-foot"><a class="lk-link" href="<?= $this->url->href('PorchController', 'index', ['plugin' => 'Porch', 'project_id' => $pid]) ?>"><?= $pages === [] ? t('Make a page') : t('Addresses, domains and new pages') ?></a></p><?php endif ?>
            </article>
            <?php if ($reported): ?><article class="kd-card"><header class="kd-ch"><h3><?= t('Reports from visitors') ?></h3></header>
                <p><?= $waiting === 0 ? t('All of them are taken care of.') : ($waiting === 1 ? t('One is waiting.') : t('%d are waiting.', $waiting)) ?></p>
                <p class="kd-foot"><a class="lk-link" href="<?= $this->lookout->to('Controller', 'reports', $pid) ?>"><?= t('Open the reports') ?></a></p></article><?php endif ?>
            <?php if ($manage): ?><article class="kd-card"><header class="kd-ch"><h3><?= t('On the board') ?></h3></header><p><?= t('Every issue can have a card, and moving the card can say how far it is.') ?></p>
                <p class="kd-foot"><a class="lk-link" href="<?= $this->lookout->to('IssueController', 'board', $pid) ?>"><?= t('Set up the board') ?></a></p></article><?php endif ?>
        </div>
    </div>
</div>
