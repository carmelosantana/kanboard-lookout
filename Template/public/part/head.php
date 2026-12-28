<?php use Kanboard\Plugin\Lookout\Net\Html; $home = Html::h($base) . '/'; ?>
<a class="pp-skip" href="#main">Skip to content</a>
<header class="pp-head">
<a class="pp-name" href="<?= $copy ? '#main' : $home ?>"><?= Html::h($v['page']['title']) ?></a>
<?php if (!$copy): ?><nav aria-label="Page">
<a href="<?= $home ?>history">History</a>
<a href="<?= $home ?>follow"><?= Html::icon('feed') ?>Follow</a>
<?php if ($v['page']['takes_reports']): ?><a class="pp-button" href="<?= $home ?>report">Report a problem</a>
<?php endif ?>
</nav>
<?php endif ?>
</header>
