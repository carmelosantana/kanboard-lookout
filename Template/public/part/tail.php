<?php use Kanboard\Plugin\Lookout\Net\Html; ?>
<p class="pp-end"><?php if ($v['page']['home'] !== null): ?><a href="<?= Html::h($v['page']['home']['url']) ?>"><?= Html::h($v['page']['home']['label']) ?></a><?php endif ?><span data-zones>Times are in UTC</span></p>
