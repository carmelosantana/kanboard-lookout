<?php

/** One run of the job, now, as if every site were due. */
require '/var/www/app/app/common.php';
$container['dispatcher']->dispatch(new Symfony\Contracts\EventDispatcher\Event(), 'app.bootstrap');
$container['db']->execute("UPDATE lookout_monitors SET next_at = ? WHERE kind = 'web'", [time()]);
echo json_encode($container['lookoutSweep']->run(time() + 55, 'cli')), "\n";
