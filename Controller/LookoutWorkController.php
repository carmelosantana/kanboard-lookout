<?php

namespace Kanboard\Plugin\Lookout\Controller;

use Kanboard\Controller\BaseController;

/** What a member does while something is wrong. */
final class LookoutWorkController extends BaseController
{
    use Pages;

    public function check(): void
    {
        $project = $this->posted();
        $id = (int) $this->theMonitor($project)['id'];
        $this->attempt(fn () => $this->lookoutActions->checkNow($id), t('Checked just now.'));
        $this->go('LookoutController', 'monitor', $project, ['id' => $id]);
    }

    public function take(): void
    {
        $project = $this->posted();
        $id = (int) $this->theIncident($project)['id'];
        $this->attempt(fn () => $this->lookoutActions->take($id), t('Everyone in the project can see that you are on it.'));
        $this->go('LookoutController', 'incident', $project, ['id' => $id]);
    }

    public function note(): void
    {
        $project = $this->posted();
        $id = (int) $this->theIncident($project)['id'];
        $this->attempt(fn () => $this->lookoutActions->note($id, $this->text('text')));
        $this->go('LookoutController', 'incident', $project, ['id' => $id]);
    }
}
