<?php
use Kanboard\Plugin\Lookout\Model\Settings;

$e = $this->lookout->e(...);
$switches = [
    'checks' => [t('Check sites'), t('Nothing is asked while this is off, and pages say the state is unknown.')],
    'beats' => [t('Take calls from jobs'), t('A job that calls while this is off still gets a good answer, so nothing on its side breaks.')],
    'alerts' => [t('Send alerts'), t('While this is off, outages are still recorded. What is still true is sent as one message afterwards.')],
    'adding' => [t('Add monitors'), t('Stops new ones from people, agents and Footfall. The existing ones go on.')],
    'writes' => [t('Let agents and scripts change things'), t('While this is off, the API and MCP only read.')],
];
$channels = ['task' => [t('Tasks on boards'), t('Alerts as tasks, in every project.')], 'email' => [t('Email'), $mail ? t('Alerts to project managers, in every project.') : t('Kanboard has no working email settings yet.')], 'hook' => [t('Webhooks'), t('Alerts to addresses kept in Vault, in every project.')]];
$limitWords = [
    'per_project' => [t('Monitors in a project'), t('Sites and jobs together.')], 'per_server' => [t('Monitors on this server'), t('Over all projects.')],
    'per_minute' => [t('Checks a minute'), t('When more are due, each project gets its turn and the rest wait for the next run.')], 'alerts_hour' => [t('Messages an hour'), t('For each project and channel. The rest go out together in one message.')],
    'keep_checks' => [t('Keep every check'), t('In days.')], 'keep_hours' => [t('Keep hourly figures'), t('In days.')], 'keep_days' => [t('Keep daily figures'), t('In days. Ended incidents are kept as long, and those of an issue somebody wrote about stay.')],
];
$toggle = function (string $name, array $words, bool $on, int $since = 0): void { ?>
    <div data-slot="setting" data-kind="toggle">
        <label for="lk-<?= $name ?>"><?= $words[0] ?></label>
        <p class="form-help" data-part="desc" id="lk-<?= $name ?>-desc"><?= $words[1] ?><?php if ($since > 0): ?> <strong><?= t('Stopped since %s.', $this->dt->datetime($since)) ?></strong><?php endif ?></p>
        <div data-part="control"><input type="checkbox" role="switch" data-slot="switch" id="lk-<?= $name ?>" name="<?= $name ?>" value="1" aria-describedby="lk-<?= $name ?>-desc"<?= $on ? ' checked' : '' ?>></div>
    </div>
<?php };
?>
<div class="page-header"><h2><?= t('Lookout') ?></h2></div>
<div data-slot="settings-page" data-layout="indexed">
    <div data-slot="settings-intro"><p><?= t('Switches and limits for the whole server. Each project chooses its own sites and alerts.') ?></p></div>
    <nav data-slot="settings-index" aria-label="<?= t('Settings sections') ?>"></nav>
    <form method="post" action="<?= $this->url->href('LookoutAdminController', 'save', ['plugin' => 'Lookout']) ?>" data-settings-form>
        <?= $this->lookout->token() ?>
        <section data-slot="settings-section" id="lk-running"><header><h3><?= t('What runs') ?></h3></header><div data-part="body">
            <?php foreach ($switches as $name => $words) { $toggle($name, $words, $stops[$name] === 0, $stops[$name]); } ?>
        </div></section>
        <section data-slot="settings-section" id="lk-channels"><header><h3><?= t('Where alerts may go') ?></h3></header><div data-part="body">
            <?php foreach ($channels as $name => $words) { $toggle($name, $words, $stops[$name] === 0, $stops[$name]); } ?>
        </div></section>
        <section data-slot="settings-section" id="lk-private-section"><header><h3><?= t('Private addresses') ?></h3></header><div data-part="body">
            <?php $toggle('private', [t('Allow the ranges below'), t('Turning this off closes all of them at once. The server\'s own addresses stay closed either way.')], $stops['private'] === 0, $stops['private']) ?>
            <div data-slot="setting" data-kind="list" data-width="full">
                <label for="lk-ranges"><?= t('Open ranges') ?></label>
                <p class="form-help" data-part="desc" id="lk-ranges-desc"><?= t('One in each line, like 10.1.0.0/16. Any project manager can then have this server ask addresses in them, so open as little as you need.') ?></p>
                <div data-part="control"><div data-slot="list-editor"><textarea id="lk-ranges" name="ranges" rows="3" spellcheck="false" aria-describedby="lk-ranges-desc lk-ranges-error"<?= isset($errors['ranges']) ? ' aria-invalid="true"' : '' ?>><?= $e($ranges) ?></textarea></div>
                    <p data-part="error" id="lk-ranges-error"<?= isset($errors['ranges']) ? '' : ' hidden' ?>><?= $e($errors['ranges'] ?? '') ?></p></div>
            </div>
        </div></section>
        <section data-slot="settings-section" id="lk-network"><header><h3><?= t('This server\'s network') ?></h3></header><div data-part="body">
            <div data-slot="setting" data-kind="list" data-width="full">
                <label for="lk-witnesses"><?= t('Sites that show whether the internet works') ?></label>
                <p class="form-help" data-part="desc" id="lk-witnesses-desc"><?= t('When a site goes silent, Lookout asks these as well. If none of them answers, it is this server\'s network and nothing is marked down. Name two or three big ones from different companies, one in each line. Without them only a project with three sites or more can tell.') ?></p>
                <div data-part="control"><div data-slot="list-editor"><textarea id="lk-witnesses" name="witnesses" rows="3" spellcheck="false" aria-describedby="lk-witnesses-desc lk-witnesses-error"<?= isset($errors['witnesses']) ? ' aria-invalid="true"' : '' ?>><?= $e($witnesses) ?></textarea></div>
                    <p data-part="error" id="lk-witnesses-error"<?= isset($errors['witnesses']) ? '' : ' hidden' ?>><?= $e($errors['witnesses'] ?? '') ?></p></div>
            </div>
            <div data-slot="setting" data-kind="list" data-width="full">
                <label for="lk-own"><?= t('More addresses of this server') ?></label>
                <p class="form-help" data-part="desc" id="lk-own-desc"><?= t('Lookout finds the addresses of this machine itself. Add the ones it can\'t see, one in each line: the public address of your router, or the Docker host. A private one is never asked, a public one only on ports 80 and 443.') ?></p>
                <div data-part="control"><div data-slot="list-editor"><textarea id="lk-own" name="own" rows="2" spellcheck="false" aria-describedby="lk-own-desc lk-own-error"<?= isset($errors['own']) ? ' aria-invalid="true"' : '' ?>><?= $e($own) ?></textarea></div>
                    <p data-part="error" id="lk-own-error"<?= isset($errors['own']) ? '' : ' hidden' ?>><?= $e($errors['own'] ?? '') ?></p></div>
            </div>
        </div></section>
        <section data-slot="settings-section" id="lk-agents-section"><header><h3><?= t('Agents') ?></h3></header><div data-part="body">
            <?php $toggle('agents', [t('Let agents pause and remove monitors'), t('Agents can always read, add sites, note what they find and set up to an hour of maintenance. They can never mute alerts or see where alerts go.')], $agents) ?>
        </div></section>
        <section data-slot="settings-section" id="lk-limits"><header><h3><?= t('Limits') ?></h3></header><div data-part="body">
            <?php foreach (Settings::LIMITS as $name => [$default, $low, $high]): ?>
                <div data-slot="setting" data-width="xs">
                    <label for="lk-<?= $name ?>"><?= $limitWords[$name][0] ?></label>
                    <p class="form-help" data-part="desc" id="lk-<?= $name ?>-desc"><?= $limitWords[$name][1] ?> <?= t('From %d to %d.', $low, $high) ?></p>
                    <div data-part="control"><input type="number" id="lk-<?= $name ?>" name="<?= $name ?>" min="<?= $low ?>" max="<?= $high ?>" required value="<?= $e($limits[$name]) ?>" aria-describedby="lk-<?= $name ?>-desc lk-<?= $name ?>-error"><p data-part="error" id="lk-<?= $name ?>-error" hidden></p></div>
                </div>
            <?php endforeach ?>
        </div></section>
        <div class="form-actions" data-slot="save-bar"><span data-part="state" role="status"><?= t('All changes saved') ?></span><button type="button" class="btn" data-action="discard"><?= t('Discard') ?></button><button type="submit" class="btn btn-blue"><?= t('Save') ?></button></div>
    </form>
    <section data-slot="settings-section" id="lk-status" data-own-actions><header><h3><?= t('Status') ?></h3></header><div data-part="body">
        <dl data-slot="fact-list">
            <dt><?= t('Last run') ?></dt><dd><?= $engine['ran_at'] === 0 ? t('Never. Checks run through Foreman, so look at its schedule.') : t('%s ago', $this->lookout->span($now - $engine['ran_at'])) . ($engine['stale'] ? ' ' . t('Runs should come every minute. Look at Foreman\'s schedule.') : '') ?></dd><dd></dd>
            <dt><?= t('Monitors') ?></dt><dd><?= (int) $counts['monitors'] ?></dd><dd></dd>
            <dt><?= t('Open incidents') ?></dt><dd><?= (int) $counts['open'] ?></dd><dd></dd>
            <dt><?= t('Messages waiting') ?></dt><dd><?= (int) $counts['waiting'] ?></dd><dd></dd>
        </dl>
    </div></section>
    <section data-slot="settings-section" id="lk-projects" data-own-actions><header><h3><?= t('Projects') ?></h3></header><div data-part="body">
        <?php if ($projects === []): ?><p><?= t('No project uses Lookout yet.') ?></p><?php endif ?>
        <div data-slot="record-list"><?php foreach ($projects as $p): ?>
            <div data-part="record">
                <div data-part="title"><a href="<?= $this->lookout->to('Controller', 'overview', $p['id']) ?>"><?= $e($p['name']) ?></a></div>
                <div data-part="meta"><?= $p['monitors'] === 1 ? t('1 monitor') : t('%d monitors', $p['monitors']) ?><?= $p['stopped'] > 0 ? ' · ' . t('Stopped since %s.', $this->dt->datetime($p['stopped'])) : '' ?></div>
                <div data-part="actions"><form method="post" action="<?= $this->url->href('LookoutAdminController', 'project', ['plugin' => 'Lookout']) ?>"><?= $this->lookout->token() ?><input type="hidden" name="project" value="<?= $p['id'] ?>"><input type="hidden" name="stop" value="<?= $p['stopped'] > 0 ? 0 : 1 ?>"><button type="submit" class="btn"><?= $p['stopped'] > 0 ? t('Resume checks') : t('Stop checks') ?></button></form></div>
            </div>
        <?php endforeach ?></div>
    </div></section>
</div>
