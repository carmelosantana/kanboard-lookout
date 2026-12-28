<?php
// One visitor's own page. $link is its address and a secret.
use Kanboard\Plugin\Lookout\Net\Html;

$r = $receipt;
$says = [
    'received' => ['ok', 'Sent', 'We have your report', 'It is on our team\'s list. When we answer, you see it on this page.'],
    'linked' => ['down', 'We know what it is', 'Your report is part of a problem we know', $r['notice'] === null ? 'We have not written about it yet. When we do, you find it here.' : 'We write about it here:'],
    'fixed' => ['ok', 'Fixed', 'It is fixed', 'Thank you for telling us. If it still does not work for you, send us another report.'],
    'closed' => ['unknown', 'Closed', 'Your report is closed', $r['reply'] === null ? 'We are done with it. If it still does not work for you, send us another report.' : ''],
][$r['state']];
?>
<?= $this->render('Lookout:public/part/head', ['v' => $v, 'base' => $base, 'copy' => $copy]) ?>
<main id="main" class="pp-text">
<p class="up-top"><?= Html::tag($says[0], $says[1]) ?><span><?= Html::h($r['service']) ?>, <?= Html::time($r['at'], 'full', null, true) ?></span></p>
<h1><?= $says[2] ?></h1>
<?php if ($r['reply'] !== null): ?><div class="up-reply"><b>Our answer</b><p><?= Html::text($r['reply']) ?></p></div><?php endif ?>
<?php if ($says[3] !== ''): ?><p><?= $says[3] ?></p><?php endif ?>
<?php if ($r['notice'] !== null): ?><p><a class="up-more" href="<?= Html::h($base) ?>/n/<?= Html::h($r['notice']['key']) ?>"><?= Html::h($r['notice']['title']) ?><?= Html::icon('next') ?></a></p><?php endif ?>
<h2>Keep this address</h2>
<p>It is only yours. Nobody finds this page without it, and we can't send it to you again.</p>
<p class="up-address"><code><?= Html::address($link) ?></code><button type="button" class="pp-button quiet" data-copy hidden>Copy</button></p>
<p><a class="up-back" href="<?= Html::h($base) ?>/"><?= Html::icon('back') ?>Status now</a></p>
</main>
<?= $this->render('Lookout:public/part/tail', ['v' => $v]) ?>
