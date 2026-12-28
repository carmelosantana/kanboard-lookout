<?php use Kanboard\Plugin\Lookout\Model\PublicWords; use Kanboard\Plugin\Lookout\Net\Html; ?>
<?= $this->render('Lookout:public/part/head', ['v' => $v, 'base' => $base, 'copy' => $copy]) ?>
<main id="main" data-now="<?= Html::h($v['now']) ?>" data-same="<?= PublicWords::print($v) ?>">
<p class="up-lost" hidden>We can't reach this page's server right now. What you see is from <?= Html::time($v['now'], 'short', $v['now'], true) ?>.</p>
<?php if ($v['page']['intro'] !== ''): ?><p class="up-intro"><?= Html::text($v['page']['intro']) ?></p><?php endif ?>
<?= $this->render('Lookout:public/part/hero', ['v' => $v, 'base' => $base, 'copy' => $copy]) ?>
<?= $this->render('Lookout:public/part/news', ['v' => $v, 'base' => $base, 'copy' => $copy]) ?>
<?= $this->render('Lookout:public/part/services', ['v' => $v, 'copy' => $copy]) ?>
</main>
<p class="pp-quiet" role="status" data-said></p>
<?= $this->render('Lookout:public/part/tail', ['v' => $v]) ?>
