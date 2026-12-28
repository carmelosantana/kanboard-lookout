<?php
// The rest of the story, everything else that is open, and what is planned.
use Kanboard\Plugin\Lookout\Model\PublicWords;
use Kanboard\Plugin\Lookout\Net\Html;

$lead = PublicWords::lead($v);
$others = PublicWords::others($v);
$link = static fn (array $n, string $words): string => $copy ? '' : '<a class="up-more" href="' . Html::h($base) . '/n/' . Html::h($n['key']) . '">' . $words . Html::icon('next') . '</a>';
$earlier = $lead === null ? [] : array_reverse(array_slice($lead['updates'], 0, -1));
$credit = $lead === null ? '' : PublicWords::credit($lead);
$record = PublicWords::record($lead['promises'] ?? null);
$shows = $earlier !== [] || $credit !== '' || $record !== '';
?>
<?php if ($shows || $others !== [] || $v['upcoming'] !== []): ?>
<div class="up-news">
<?php if ($shows): ?>
<section>
<h2><?= $earlier === [] ? 'About this' : 'Earlier updates' ?></h2>
<?php if ($credit !== ''): ?><p class="up-credit"><?= Html::icon('people') ?><span><b><?= Html::h($credit) ?></b> Thank you.</span></p><?php endif ?>
<?php if ($earlier !== []): ?><?= $this->render('Lookout:public/part/updates', ['list' => $earlier, 'v' => $v]) ?><?php endif ?>
<?php if ($record !== ''): ?><p class="up-credit"><?= Html::icon('clock') ?><span><?= $record ?></span></p><?php endif ?>
</section>
<?php endif ?>
<?php foreach ($others as $n): $u = $n['updates'][array_key_last($n['updates']) ?? 0] ?? null; ?>
<section>
<p><?= Html::tag($n['kind'] === 'planned' ? 'planned' : 'down', $n['kind'] === 'planned' ? 'Planned work, under way' : ($n['key'] === null ? 'Our checks see a problem' : PublicWords::stage($n['stage']))) ?></p>
<h2><?= Html::h($n['title'] ?? PublicWords::list(PublicWords::names($v, $n['services'])) . (count($n['services']) > 1 ? ' do not work' : ' does not work')) ?></h2>
<p><?= $u !== null && $u['text'] !== '' ? Html::text($u['text']) : 'Since ' . Html::time($n['started_at'], 'short', $v['now'], true) . '. Nobody has written about it yet.' ?></p>
<?php if ($n['works_since'] !== null): ?><p>Our checks pass again since <?= Html::time($n['works_since'], 'short', $v['now'], true) ?>.</p><?php endif ?>
<?= $this->render('Lookout:public/part/promise', ['n' => $n, 'v' => $v, 'copy' => $copy]) ?>
<?= $n['key'] === null ? '' : $link($n, 'Full story') ?>
</section>
<?php endforeach ?>
<?php foreach ($v['upcoming'] as $n): $u = $n['updates'][array_key_last($n['updates']) ?? 0] ?? null; ?>
<section>
<p><?= Html::tag('planned', 'Planned work') ?></p>
<h2><?= Html::h($n['title']) ?></h2>
<p class="up-when"><?= Html::range($n['started_at'], $n['ended_at']) ?></p>
<?php if ($u !== null && $u['text'] !== ''): ?><p><?= Html::text($u['text']) ?></p><?php endif ?>
<?= $link($n, 'Details') ?>
</section>
<?php endforeach ?>
</div>
<?php endif ?>
