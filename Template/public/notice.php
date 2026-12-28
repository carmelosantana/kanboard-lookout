<?php
// One notice, from its first word to its last.
use Kanboard\Plugin\Lookout\Model\PublicWords;
use Kanboard\Plugin\Lookout\Net\Html;

$n = $notice;
$names = PublicWords::names($v, $n['services']);
$over = $n['stage'] === 'over';
$credit = PublicWords::credit($n);
$record = PublicWords::record($n['promises']);
$minutes = $n['ended_at'] === null ? 0 : strtotime($n['ended_at']) - strtotime($n['started_at']);
?>
<?= $this->render('Lookout:public/part/head', ['v' => $v, 'base' => $base, 'copy' => $copy]) ?>
<main id="main" class="pp-text" data-now="<?= Html::h($v['now']) ?>" data-same="<?= PublicWords::print($n) ?>">
<p class="up-lost" hidden>We can't reach this page's server right now. What you see is from <?= Html::time($v['now'], 'short', $v['now'], true) ?>.</p>
<a class="up-back" href="<?= Html::h($base) ?>/"><?= Html::icon('back') ?>Status now</a>
<p class="up-top"><?= Html::tag($over ? 'ok' : ($n['kind'] === 'planned' ? 'planned' : 'down'), PublicWords::stage($n['stage'])) ?><?php if ($names !== []): ?><span><?= Html::h(implode(', ', $names)) ?></span><?php endif ?></p>
<h1><?= Html::h($n['title']) ?></h1>
<p class="up-when"><?php if ($n['ended_at'] !== null): ?><?= Html::range($n['started_at'], $n['ended_at']) ?>, <?= PublicWords::span($minutes) ?><?php else: ?>Since <?= Html::time($n['started_at'], 'full', null, true) ?><?php endif ?></p>
<?php if ($n['someone_since'] !== null): ?><p>Somebody from our team has been on it since <?= Html::time($n['someone_since'], 'short', $v['now'], true) ?>.</p><?php endif ?>
<?php if ($n['works_since'] !== null): ?><p>Our checks pass again since <?= Html::time($n['works_since'], 'short', $v['now'], true) ?>. We keep this open until we are sure.</p><?php endif ?>
<?php if (!$over && $n['stage'] !== 'announced'): ?><?= $this->render('Lookout:public/part/promise', ['n' => $n, 'v' => $v, 'copy' => $copy]) ?><?php endif ?>
<?php if ($credit !== ''): ?><p class="up-credit"><?= Html::icon('people') ?><span><b><?= Html::h($credit) ?></b> Thank you.</span></p><?php endif ?>
<?php if ($record !== ''): ?><p class="up-credit"><?= Html::icon('clock') ?><span><?= $record ?></span></p><?php endif ?>
<h2>What happened</h2>
<?= $this->render('Lookout:public/part/updates', ['list' => $n['updates'], 'v' => $v]) ?>
</main>
<p class="pp-quiet" role="status" data-said></p>
<?= $this->render('Lookout:public/part/tail', ['v' => $v]) ?>
