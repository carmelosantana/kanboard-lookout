<?php
// $sent: what was typed. $wrong: field => why not. $status: 200, 422, 429 or 503.
use Kanboard\Plugin\Lookout\Model\PublicWords;
use Kanboard\Plugin\Lookout\Model\Reports;
use Kanboard\Plugin\Lookout\Net\Html;

$trouble = match ($status) {
    422 => ['Your report is not sent yet', 'Please look at ' . (count($wrong) === 1 ? 'the marked field' : 'the marked fields') . '.'],
    429 => ['Too many reports right now', 'Your report is not sent. What you wrote is still here. Please try again in a few minutes.'],
    503 => ['Your report did not get through', 'That is our fault, not yours. What you wrote is still here. Please try again in a minute.'],
    default => null,
};
$first = array_key_first($wrong);
$mark = static fn (string $field, string $hint = ''): string => (isset($wrong[$field]) ? ' aria-invalid="true"' : '') . (isset($wrong[$field]) || $hint !== '' ? ' aria-describedby="' . trim((isset($wrong[$field]) ? $field . '-wrong ' : '') . $hint) . '"' : '') . ($first === $field ? ' autofocus' : '');
$why = static fn (string $field): string => isset($wrong[$field]) ? '<p class="pp-wrong" id="' . $field . '-wrong">' . Html::h($wrong[$field]) . '</p>' : '';
?>
<?= $this->render('Lookout:public/part/head', ['v' => $v, 'base' => $base, 'copy' => $copy]) ?>
<main id="main" class="pp-text">
<a class="up-back" href="<?= Html::h($base) ?>/"><?= Html::icon('back') ?>Status now</a>
<h1>Report a problem</h1>
<?php if ($trouble !== null): ?><div class="pp-alert" role="alert" tabindex="-1"<?= $first === null ? ' autofocus' : '' ?>><b><?= $trouble[0] ?></b><p><?= $trouble[1] ?></p></div><?php endif ?>
<?php foreach ($v['open'] as $n): $names = PublicWords::list(PublicWords::names($v, $n['services'])); ?>
<div class="up-known"><b><?= $n['kind'] === 'planned' ? 'This is planned work' : ($n['key'] === null ? 'Our checks see this already' : 'We know about this') ?></b>
<p><?php if ($n['key'] !== null): ?><a href="<?= Html::h($base) ?>/n/<?= Html::h($n['key']) ?>"><?= Html::h($n['title']) ?></a><?php else: ?><?= Html::h($names) ?> <?= count($n['services']) > 1 ? 'do' : 'does' ?> not work<?php endif ?>. Write to us if yours is something else, or if you can add to it.</p></div>
<?php endforeach ?>
<form method="post" action="<?= Html::h($base) ?>/report" class="pp-form" novalidate>
<label for="service">What is it about?</label>
<select id="service" name="service" required<?= $mark('service') ?>><option value="">Choose one</option>
<?php foreach ($v['groups'] as $group): foreach ($group['services'] as $s): ?><option value="<?= Html::h($s['key']) ?>"<?= $sent['service'] === $s['key'] ? ' selected' : '' ?>><?= Html::h($s['name']) ?></option>
<?php endforeach; endforeach ?><option value="other"<?= $sent['service'] === 'other' ? ' selected' : '' ?>>Something else</option></select>
<?= $why('service') ?>
<label for="what">What happened?</label>
<p id="what-hint">What did you try, and what did you see? Please don't write passwords or card numbers.</p>
<textarea id="what" name="what" rows="5" maxlength="<?= Reports::TEXT ?>" required<?= $mark('what', 'what-hint') ?>><?= "\n" . Html::h($sent['what']) ?></textarea>
<?= $why('what') ?>
<label for="email">Your email address <span>(optional)</span></label>
<p id="email-hint">Only our team sees it, in case we have a question.</p>
<input id="email" name="email" type="email" autocomplete="email" maxlength="254" value="<?= Html::h($sent['email']) ?>"<?= $mark('email', 'email-hint') ?>>
<?= $why('email') ?>
<input type="hidden" name="once" value="<?= Html::h($sent['once']) ?>">
<button class="pp-button" data-busy="Sending…">Send report</button>
<p>You get a private link that shows what came of it.</p>
</form>
</main>
<?= $this->render('Lookout:public/part/tail', ['v' => $v]) ?>
