<?php
use Kanboard\Plugin\Lookout\Model\PublicWords;
use Kanboard\Plugin\Lookout\Net\Html;

$all = array_merge([], ...array_column($v['groups'], 'services'));
$charts = array_filter($all, static fn (array $s): bool => $s['watched_days'] > 0);
$open = array_merge([], ...array_column(array_filter($v['open'], static fn (array $n): bool => $n['kind'] === 'outage'), 'services'));
$states = ['up' => ['ok', 'Works'], 'down' => ['down', 'Does not work'], 'planned' => ['planned', 'Planned work'], 'unknown' => ['unknown', 'Not known'], 'new' => ['unknown', 'Just added']];
$kinds = [];
foreach ($charts as $s) {
    $kinds += array_flip(array_map(PublicWords::day(...), $s['days']));
}
$legend = array_intersect_key(['up' => 'No problems', 'down' => 'Down', 'mixed' => 'Down and not checked', 'planned' => 'Planned work', 'unknown' => 'Not checked', 'empty' => 'Not watched yet'], $kinds);
?>
<section class="up-services">
<div class="up-line"><h2>Services</h2><?php if ($v['checks']['last_at'] !== null): ?><p data-checked>Last checked <?= Html::time($v['checks']['last_at'], 'short', $v['now'], true) ?></p><?php endif ?></div>
<?php if ($charts !== []): ?>
<p>One bar is one day, up to today. The percentage leaves out planned work and times nobody checked.</p>
<ul class="up-legend"><?php foreach ($legend as $kind => $words): ?><li><i class="<?= $kind ?>"></i><?= $words ?></li><?php endforeach ?></ul>
<?php endif ?>
<?php foreach ($v['groups'] as $group): ?>
<?php if ($group['name'] !== ''): ?><h3 class="up-group"><?= Html::h($group['name']) ?></h3><?php endif ?>
<?php foreach ($group['services'] as $s):
    // A person knows more than the checks do.
    [$mark, $words] = $s['state'] === 'up' && in_array($s['key'], $open, true) ? ['down', 'Trouble'] : $states[$s['state']];
    $speed = $s['speed'] === null || $s['state'] !== 'up' ? null : $s['speed'][array_key_last($s['speed'])];
    $bad = array_filter($s['days'], static fn (array $d): bool => !in_array(PublicWords::day($d), ['up', 'empty'], true));
    $h = $group['name'] === '' ? 'h3' : 'h4'; ?>
<article class="up-service">
<div class="up-line"><<?= $h ?>><?= Html::h($s['name']) ?></<?= $h ?>><?= Html::tag($mark, $copy && $s['state'] !== 'unknown' ? $words . ' when saved' : $words) ?><span class="up-numbers"><?php if ($s['uptime_90d'] !== null): ?><b><?= $s['uptime_90d'] ?>%</b><?= $s['watched_days'] < 90 ? ' in ' . $s['watched_days'] . ($s['watched_days'] === 1 ? ' day' : ' days') : ' in 90 days' ?><?php endif ?><?php if ($speed !== null): ?> · answers in <?= $speed ?> ms<?php endif ?></span></div>
<?php if ($s['about'] !== ''): ?><p><?= Html::h($s['about']) ?></p><?php endif ?>
<?php if ($s['watched_days'] > 0): ?>
<div class="up-chart"><div class="up-bars" role="img" aria-label="<?= Html::h($bad === [] ? 'No problems on the days we watched.' : implode('. ', array_map(PublicWords::dayText(...), $bad)) . '.') ?>"><?php foreach ($s['days'] as $d): ?><i class="<?= PublicWords::day($d) ?>" data-day="<?= Html::h(PublicWords::dayText($d)) ?>"></i><?php endforeach ?></div><?php if (!$copy): ?><input type="range" min="0" max="<?= count($s['days']) - 1 ?>" value="<?= count($s['days']) - 1 ?>" aria-label="Days of <?= Html::h($s['name']) ?>" hidden><output hidden></output><?php endif ?></div>
<?php endif ?>
</article>
<?php endforeach ?>
<?php endforeach ?>
</section>
