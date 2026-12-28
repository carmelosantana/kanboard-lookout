<?php
// $list: updates in the order to show them.
use Kanboard\Plugin\Lookout\Model\PublicWords;
use Kanboard\Plugin\Lookout\Net\Html;
?>
<ol class="up-updates">
<?php foreach ($list as $u): ?><li><?= Html::time($u['at'], $form ?? 'short', $v['now']) ?><div><b><?= PublicWords::stage($u['stage']) ?></b><?php if ($u['text'] !== ''): ?><p><?= Html::text($u['text']) ?></p><?php endif ?><?php if ($u['edited']): ?><small>Corrected later</small><?php endif ?></div></li>
<?php endforeach ?>
</ol>
