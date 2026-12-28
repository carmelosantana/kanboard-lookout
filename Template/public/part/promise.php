<?php
// The clock. $n: a notice that is open.
use Kanboard\Plugin\Lookout\Model\PublicWords;
use Kanboard\Plugin\Lookout\Net\Html;

$words = $n['kind'] === 'planned' ? ['Planned to end by', 'It was planned to end by', 'It takes longer than planned. We are still on it.'] : ['Next update by', 'You should have heard from us by', 'We are late. The update shows up here as soon as it is written.'];
$late = $n['overdue'];
$left = $n['promise_at'] === null ? 0 : strtotime($n['promise_at']) - strtotime($v['now']);
?>
<?php if ($n['promise_at'] !== null): ?>
<div class="up-due<?= $late ? ' late' : '' ?>" data-due="<?= Html::h($n['promise_at']) ?>" data-late="<?= Html::h($words[1]) ?>">
<p data-says><?= $late ? $words[1] : $words[0] ?></p>
<p class="up-clock"><?= Html::time($n['promise_at'], 'short', $v['now'], true) ?></p>
<?php if (!$copy): ?><p data-left><?= $late ? PublicWords::span(-$left) . ' late' : 'in ' . PublicWords::span($left) ?></p>
<p class="up-sorry"<?= $late ? '' : ' hidden' ?>><?= $words[2] ?></p><?php endif ?>
</div>
<?php elseif ($n['kind'] === 'outage'): ?>
<div class="up-due none"><p>We have not said yet when the next update comes.</p></div>
<?php endif ?>
