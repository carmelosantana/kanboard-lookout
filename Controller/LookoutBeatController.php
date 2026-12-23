<?php

namespace Kanboard\Plugin\Lookout\Controller;

use Kanboard\Controller\BaseController;

/** The address a job calls. It is public, so it answers with one word and nothing about the monitor. */
final class LookoutBeatController extends BaseController
{
    public function beat(): void
    {
        $token = $this->request->getStringParam('token');
        $taken = $this->lookoutBeats->take(is_string($token) ? $token : '', ($this->lookoutClock)());
        // A call too soon, or while the administrator has this off, must not fail the job that made it.
        $this->response->withoutCache();
        $this->response->text($taken === 'unknown' ? 'unknown' : 'ok', $taken === 'unknown' ? 404 : 200);
    }
}
