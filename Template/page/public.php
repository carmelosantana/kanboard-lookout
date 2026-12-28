<?php $e = $this->lookout->e(...); $porchPage = $this->url->href('PorchManageController', 'index', ['plugin' => 'Porch', 'project_id' => $pid, 'page_id' => $p['id']]) ?>
<div class="kd lk"><?= $this->render('Lookout:partial/head', $page) ?></div>
<div data-slot="settings-page" data-layout="split" data-scope="project">
    <div class="lk" data-slot="settings-intro"><p><?= $now_['published'] ? e('This is on %s. Changes are there at once.', '<a href="' . $e($now_['address']) . '" class="lk-link" target="_blank" rel="noopener">' . $e(preg_replace('~^https?://|/$~', '', $now_['address'])) . '</a>') : t('Choose what people outside see on "%s". Nothing is public before you publish it.', $e($p['title'])) ?>
        <a class="lk-link" href="<?= $porchPage ?>"><?= $now_['published'] || !$publishable ? t('Name, address and domain') : t('Go on to name, address and publishing') ?></a></p></div>
    <?php if ($wrong !== ''): ?><p class="lk-fault" role="alert"><?= $e($wrong) ?></p><?php endif ?>
    <form method="post" action="<?= $this->lookout->to('PageController', 'save', $pid) ?>" data-settings-form><?= $this->lookout->token() ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
        <section data-slot="settings-section" id="lk-shown"><header><h3><?= t('Sites and jobs') ?></h3></header><div data-part="body">
            <?php if ($rows === []): ?><p><?= t('Add a site to watch first.') ?></p><?php else: ?>
                <p class="form-help"><?= t('Visitors never see the address that is checked or your own name for it. Same group, same heading.') ?></p>
                <div class="kd lk lk-table"><table class="lk-shown"><thead><tr><th><?= t('Show') ?></th><th><?= t('Public name') ?></th><th><?= t('Group') ?></th><th><?= t('What it is for') ?></th><th><?= t('Response time') ?></th><th><?= t('Order') ?></th></tr></thead><tbody>
                    <?php foreach ($rows as $n => $r): $id = (int) $r['m']['id']; $own = $e($r['m']['name']) ?>
                        <tr><td><input type="checkbox" name="shown[<?= $id ?>]" value="1" aria-label="<?= t('Show %s', $own) ?>"<?= $r['shown'] ? ' checked' : '' ?>></td>
                            <td data-label="<?= t('Public name') ?>"><input type="text" name="name[<?= $id ?>]" maxlength="80" value="<?= $e($r['name']) ?>" aria-label="<?= t('Public name of %s', $own) ?>"><small class="kd-dim"><?= $own ?></small></td>
                            <td data-label="<?= t('Group') ?>"><input type="text" name="group[<?= $id ?>]" maxlength="60" value="<?= $e($r['group']) ?>" list="lk-groups" aria-label="<?= t('Group of %s', $own) ?>"></td>
                            <td data-label="<?= t('What it is for') ?>"><input type="text" name="about[<?= $id ?>]" maxlength="160" value="<?= $e($r['about']) ?>" aria-label="<?= t('What %s is for', $own) ?>"></td>
                            <td data-label="<?= t('Response time') ?>"><?php if ($r['m']['kind'] === 'web'): ?><input type="checkbox" name="speed[<?= $id ?>]" value="1" aria-label="<?= t('Show the response time of %s', $own) ?>"<?= $r['speed'] ? ' checked' : '' ?>><?php else: ?>–<?php endif ?></td>
                            <td data-label="<?= t('Order') ?>"><input type="number" name="position[<?= $id ?>]" min="1" max="999" value="<?= $n + 1 ?>" aria-label="<?= t('Order of %s', $own) ?>"></td></tr>
                    <?php endforeach ?>
                </tbody></table><datalist id="lk-groups"><?php foreach (array_unique(array_filter(array_column($rows, 'group'))) as $group): ?><option value="<?= $e($group) ?>"><?php endforeach ?></datalist></div>
            <?php endif ?>
        </div></section>
        <section data-slot="settings-section" id="lk-reports"><header><h3><?= t('Reports') ?></h3></header><div data-part="body">
            <div data-slot="setting" data-kind="toggle"><label for="lk-take"><?= t('Visitors can report a problem') ?></label>
                <p class="form-help" data-part="desc" id="lk-take-desc"><?= $refusal !== null ? $e($refusal) : t('Each report is a card in the Issues lane, which every member of this project can read. It never changes what the page says. The person gets a private link that shows what came of it.') ?></p>
                <div data-part="control"><input type="checkbox" role="switch" data-slot="switch" id="lk-take" name="reports" value="1" aria-describedby="lk-take-desc"<?= $reports ? ' checked' : '' ?><?= $refusal !== null && !$reports ? ' disabled' : '' ?>></div></div>
        </div></section>
        <div class="form-actions" data-slot="save-bar"><span data-part="state" role="status"><?= t('All changes saved') ?></span><button type="button" class="btn" data-action="discard"><?= t('Discard') ?></button><button type="submit" class="btn btn-blue"><?= t('Save') ?></button></div>
    </form>
</div>
