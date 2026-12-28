<?php
use Kanboard\Plugin\Lookout\Model\PublicWords;
use Kanboard\Plugin\Lookout\Net\Html;

$months = [];
foreach ($v['past'] as $n) {
    $months[gmdate('F Y', strtotime($n['started_at']))][] = $n;
}
$record = PublicWords::record(PublicWords::kept($v));
?>
<?= $this->render('Lookout:public/part/head', ['v' => $v, 'base' => $base, 'copy' => $copy]) ?>
<main id="main" class="pp-text">
<a class="up-back" href="<?= Html::h($base) ?>/"><?= Html::icon('back') ?>Status now</a>
<h1>What happened</h1>
<?php if ($months === []): ?><p>Nothing yet.</p><?php endif ?>
<?php if ($record !== ''): ?><p class="up-credit"><?= Html::icon('clock') ?><span><?= $record ?></span></p><?php endif ?>
<?php foreach ($months as $month => $all): ?>
<h2><?= $month ?></h2>
<?php foreach ($all as $n): $names = PublicWords::names($v, $n['services']); ?>
<section class="up-row">
<h3><?php if ($n['key'] !== null): ?><a href="<?= Html::h($base) ?>/n/<?= Html::h($n['key']) ?>"><?= Html::h($n['title']) ?></a><?php else: ?><?= Html::h(PublicWords::list($names)) ?> did not work<?php endif ?></h3>
<p><?= Html::range($n['started_at'], $n['ended_at']) ?>, <?= PublicWords::span(strtotime($n['ended_at']) - strtotime($n['started_at'])) ?></p>
<p><?= $n['kind'] === 'planned' ? 'Planned work. ' : '' ?><?= $n['key'] === null ? 'Our checks saw it. Nobody wrote about it.' : Html::h(implode(', ', $names)) ?></p>
</section>
<?php endforeach ?>
<?php endforeach ?>
</main>
<?= $this->render('Lookout:public/part/tail', ['v' => $v]) ?>
