<?php $e = $this->lookout->e(...); $stages = array_diff_key($this->lookout->stages('outage'), ['over' => 1]) ?>
<div class="kd lk"><?= $this->render('Lookout:partial/head', $page) ?></div>
<div data-slot="settings-page" data-layout="split" data-scope="project">
    <div data-slot="settings-intro"><p><?= t('Issues can have cards on the board, so the work is planned where the rest of it is.') ?></p></div>
    <form method="post" action="<?= $this->lookout->to('IssueController', 'saveBoard', $pid) ?>" data-settings-form><?= $this->lookout->token() ?>
        <section data-slot="settings-section" id="lk-lane-section"><header><h3><?= t('Cards') ?></h3></header><div data-part="body">
            <div data-slot="setting" data-kind="toggle"><label for="lk-lane"><?= t('Keep an Issues lane') ?></label>
                <p class="form-help" data-part="desc" id="lk-lane-desc"><?= t('Outages, trouble you report, planned work and what visitors report get a card in the swimlane "%s". It is made with the first card. You can rename it.', $laneName) ?></p>
                <div data-part="control"><input type="checkbox" role="switch" data-slot="switch" id="lk-lane" name="lane" value="1" aria-describedby="lk-lane-desc"<?= $b['lane'] ? ' checked' : '' ?>></div></div>
        </div></section>
        <section data-slot="settings-section" id="lk-stages"><header><h3><?= t('Moving a card') ?></h3></header><div data-part="body">
            <p class="form-help"><?= t('Moving the card of an outage into a column can say how far it is. If visitors can read the issue, that counts only when a project manager moves the card. No column can say that it is over: that takes an update from a person.') ?></p>
            <?php foreach ($b['columns'] as $c): $id = 'lk-stage-' . $c['column_id'] ?>
                <div data-slot="setting" data-width="sm"><label for="<?= $id ?>"><?= $e($c['title']) ?></label>
                    <div data-part="control"><select id="<?= $id ?>" name="stage[<?= $c['column_id'] ?>]"><option value=""><?= t('Changes nothing') ?></option><?php foreach ($stages as $key => $label): ?><option value="<?= $key ?>"<?= $key === $c['stage'] ? ' selected' : '' ?>><?= $label ?></option><?php endforeach ?></select></div></div>
            <?php endforeach ?>
        </div></section>
        <div class="form-actions" data-slot="save-bar"><span data-part="state" role="status"><?= t('All changes saved') ?></span><button type="button" class="btn" data-action="discard"><?= t('Discard') ?></button><button type="submit" class="btn btn-blue"><?= t('Save') ?></button></div>
    </form>
</div>
