<?php
// The page in one file, without anything that needs this server: no script, no form, no link to another page of it.
use Kanboard\Plugin\Lookout\Model\PublicWords;
use Kanboard\Plugin\Lookout\Net\Html;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<meta name="color-scheme" content="light dark">
<title><?= Html::h($v['page']['title']) ?> (saved copy)</title>
<style><?= $css ?></style>
</head>
<body>
<?= $this->render('Lookout:public/part/head', ['v' => $v, 'base' => $base, 'copy' => true]) ?>
<main id="main">
<div class="pp-alert"><b>This is a saved copy from <?= Html::time($v['now'], 'full', null, true) ?></b><p>You see it because our own server does not answer. We can't show here what has changed since, and we can't take reports.</p></div>
<?= $this->render('Lookout:public/part/hero', ['v' => $v, 'base' => $base, 'copy' => true]) ?>
<?= $this->render('Lookout:public/part/news', ['v' => $v, 'base' => $base, 'copy' => true]) ?>
<?= $this->render('Lookout:public/part/services', ['v' => $v, 'copy' => true]) ?>
</main>
<?= $this->render('Lookout:public/part/tail', ['v' => $v]) ?>
</body>
</html>
