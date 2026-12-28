<?php
use Kanboard\Plugin\Lookout\Net\Html;

$ways = [
    ['/feed.atom', 'Feed', 'Put this address into a feed reader. Slack and many other programs read it too. It gets every update.'],
    ['/status.json', 'For programs', 'The same as this page, as JSON. Any website may read it.'],
    ['/badge', 'Badge', 'A small picture for your own site. It always shows the state right now.'],
];
?>
<?= $this->render('Lookout:public/part/head', ['v' => $v, 'base' => $base, 'copy' => $copy]) ?>
<main id="main" class="pp-text">
<a class="up-back" href="<?= Html::h($base) ?>/"><?= Html::icon('back') ?>Status now</a>
<h1>Follow this page</h1>
<?php foreach ($ways as [$path, $name, $about]): ?>
<section class="up-row"><h2><?= $name ?></h2><?php if ($path === '/badge'): ?><p><img src="<?= Html::h($base) ?>/badge" alt="The badge as it looks now" height="24"></p><?php endif ?><p><?= $about ?></p><p class="up-address"><code><?= Html::address($address . $path) ?></code><button type="button" class="pp-button quiet" data-copy hidden>Copy</button></p></section>
<?php endforeach ?>
</main>
<?= $this->render('Lookout:public/part/tail', ['v' => $v]) ?>
