<?php
// What a visitor came for: what is wrong, since when, who is on it, what to do, and when to look again.
use Kanboard\Plugin\Lookout\Model\PublicWords;
use Kanboard\Plugin\Lookout\Net\Html;

$n = PublicWords::lead($v);
$state = PublicWords::state($v);
$all = array_merge([], ...array_column($v['groups'], 'services'));
$last = $n === null || $n['updates'] === [] ? null : $n['updates'][array_key_last($n['updates'])];
$stopped = $v['checks']['stalled'];
$seen = $v['checks']['last_at'];
$still = PublicWords::still($v);
$fresh = !$stopped && array_unique(array_column($all, 'state')) === ['new'];
[$tag, $words] = match (true) {
    $n !== null => [$n['kind'] === 'planned' ? 'planned' : 'down', $n['kind'] === 'planned' ? 'Under way' : ($n['key'] === null ? 'Our checks see a problem' : PublicWords::stage($n['stage']))],
    $state === 'trouble' => ['down', 'Our checks see a problem'],
    $state === 'ok' => ['ok', 'All clear'],
    $fresh => ['unknown', 'New here'],
    default => ['unknown', $stopped ? 'Our checks stopped' : 'Not checked'],
};
$past = $n === null ? ($v['past'][0] ?? null) : null;
$record = PublicWords::record(PublicWords::kept($v));
?>
<section class="up-hero">
<div>
<p class="up-top"><?= Html::tag($tag, $words) ?><?php if ($n !== null && $n['someone_since'] !== null): ?><span>Somebody from our team has been on it since <?= Html::time($n['someone_since'], 'short', $v['now'], true) ?></span><?php elseif ($n !== null && $n['key'] === null): ?><span>Nobody from our team has taken it on yet</span><?php endif ?></p>
<h1><?= Html::h(rtrim(PublicWords::sentence($v), '.')) ?></h1>
<div class="up-lead">
<?php if ($last !== null && $last['text'] !== ''): ?>
<p><?= Html::text($last['text']) ?></p>
<?php elseif ($n !== null): ?>
<p><?= Html::h(PublicWords::list(PublicWords::names($v, $n['services']))) ?> <?= count($n['services']) > 1 ? 'have' : 'has' ?> not worked since <?= Html::time($n['started_at'], 'short', $v['now'], true) ?>. Our checks saw it. Nobody has written about it yet.</p>
<?php elseif ($state === 'ok' && $seen !== null): ?>
<p>We checked at <?= Html::time($seen, 'short', $v['now'], true) ?> and found no problem<?= in_array('unknown', array_column($all, 'state'), true) ? ' with what we could check' : '' ?>.</p>
<?php elseif ($fresh): ?>
<p>This page is new. It shows how reliable each service is as soon as we have watched it for a while.</p>
<?php elseif ($stopped): ?>
<p><?php if ($seen !== null): ?>Our last check was at <?= Html::time($seen, 'short', $v['now'], true) ?>. <?php endif ?>Until our checks run again we don't know what works.<?= $v['page']['takes_reports'] && !$copy ? ' If something does not work for you, please tell us.' : '' ?></p>
<?php endif ?>
<?php if ($still !== ''): ?><p><?= Html::h($still) ?></p><?php endif ?>
<?php if ($n !== null && $n['works_since'] !== null): ?><p>Our checks pass again since <?= Html::time($n['works_since'], 'short', $v['now'], true) ?>. We keep this open until we are sure.</p><?php endif ?>
<?php if ($n !== null && $stopped && $seen !== null): ?><p>Our checks stopped at <?= Html::time($seen, 'short', $v['now'], true) ?>, so this may have changed.</p><?php endif ?>
<?php if ($n !== null && $n['key'] !== null && !$copy): ?><p><a class="up-more" href="<?= Html::h($base) ?>/n/<?= Html::h($n['key']) ?>">Full story<?= Html::icon('next') ?></a></p><?php endif ?>
</div>
</div>
<?php if ($n !== null): ?>
<?= $this->render('Lookout:public/part/promise', ['n' => $n, 'v' => $v, 'copy' => $copy]) ?>
<?php elseif ($past !== null && !$copy): ?>
<div class="up-before"><p>The last problem</p>
<p class="up-clock"><?= Html::time($past['started_at'], 'date') ?></p>
<p><?= Html::h($past['title'] ?? PublicWords::list(PublicWords::names($v, $past['services'])) . ' did not work') ?>, for <?= PublicWords::span(strtotime($past['ended_at']) - strtotime($past['started_at'])) ?>.</p>
<?php if ($record !== ''): ?><p><?= $record ?></p><?php endif ?>
</div>
<?php endif ?>
</section>
