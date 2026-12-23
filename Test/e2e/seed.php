<?php

/** Fills the throwaway Kanboard with made-up projects and 90 days of history. Runs inside the container. */
require '/var/www/app/app/common.php';
$container['dispatcher']->dispatch(new Symfony\Contracts\EventDispatcher\Event(), 'app.bootstrap');
$db = $container['db'];
$now = intdiv(time(), 60) * 60;
mt_srand(7);

$container['configModel']->save(['application_url' => 'http://localhost:18122/', 'lookout_ranges' => '10.213.7.0/24', 'mail_sender_address' => 'kanboard@example.com']);
$container['memoryCache']->flush(); // the ranges count from here
$users = [];
foreach (['ana' => 'Ana Flores', 'luis' => 'Luis Ortega', 'vera' => 'Vera Lind'] as $login => $name) {
    $users[$login] = $container['userModel']->create(['username' => $login, 'name' => $name, 'password' => 'lookout', 'email' => $login . '@example.com', 'role' => 'app-user']);
}
$project = $container['projectModel']->create(['name' => 'Harvest Market'], 1, true);
$empty = $container['projectModel']->create(['name' => 'Sunroom Studio'], 1, true);
foreach ([$project, $empty] as $p) {
    $container['projectUserRoleModel']->addUser($p, $users['ana'], 'project-manager');
    $container['projectUserRoleModel']->addUser($p, $users['luis'], 'project-member');
    $container['projectUserRoleModel']->addUser($p, $users['vera'], 'project-viewer');
}
$container['footfallSites']->create($project, 'Harvest Market', 'shop.sites.example', $now);
$container['footfallSites']->create($project, 'Recipes', 'docs.sites.example', $now);
$container['lookoutSettings']->saveProject($project, ['footfall' => false]);

$add = static function (string $line) use ($container, $project, $now): int {
    $added = $container['lookoutMonitors']->add($project, $line, $now - 90 * 86400);

    return $added['id'] ?? exit($line . ': ' . $added['refused'] . "\n");
};
$sites = [
    'shop' => [$add('http://shop.sites.example | Harvest Market'), 180],
    'signup' => [$add('http://signup.sites.example/join | Vendor sign-up'), 95],
    'api' => [$add('http://api.sites.example/v1 | Stall API'), 64],
    'blog' => [$add('http://blog.sites.example | Harvest blog'), 330],
];
$day = 86400;
$pdo = $db->getConnection();
$pdo->beginTransaction();
$check = $pdo->prepare('INSERT INTO lookout_checks (monitor_id, at, ok, held, ms, status, error) VALUES (?, ?, ?, 0, ?, ?, ?)');
$hour = $pdo->prepare('INSERT INTO lookout_hours (monitor_id, hour, up_s, down_s, held_s, checks, ms_mid, ms_high) VALUES (?, ?, ?, ?, 0, 60, ?, ?)');
$days = $pdo->prepare('INSERT INTO lookout_days (monitor_id, day, up_s, down_s, held_s, checks, ms_mid, ms_high) VALUES (?, ?, ?, ?, 0, 1440, ?, ?)');
$today = intdiv($now, $day) * $day;
$thisHour = intdiv($now, 3600) * 3600;
foreach ($sites as $name => [$id, $usual]) {
    $speed = static fn (int $at): int => (int) ($usual * (1 + .22 * sin($at / 86400 * 2 * M_PI) + mt_rand(-9, 12) / 100));
    for ($at = $now - $day; $at < $now - 60; $at += 60) {
        // A quarter of an hour that nobody checked, and a short outage of the shop.
        $gap = $at >= $now - 9 * 3600 && $at < $now - 9 * 3600 + 900;
        $down = $name === 'shop' && $at >= $now - 5 * 3600 && $at < $now - 5 * 3600 + 1320;
        $gap || $check->execute([$id, $at, (int) !$down, $down ? 41 : $speed($at), $down ? 502 : 200, $down ? 'status' : null]);
    }
    for ($at = $now - 89 * $day; $at < $thisHour; $at += 3600) {
        $h = intdiv($at, 3600) * 3600;
        $down = $name === 'shop' && $h === intdiv($now - 5 * 3600, 3600) * 3600 ? 1320 : 0;
        $unseen = $h === intdiv($now - 9 * 3600, 3600) * 3600 ? 900 : 0;
        $hour->execute([$id, $h, 3600 - $down - $unseen, $down, $speed($h), $speed($h) + 60]);
    }
    for ($d = $today - 89 * $day; $d < $today; $d += $day) {
        $ago = ($today - $d) / $day;
        $down = ($name === 'shop' && $ago === 9) ? 2400 : ($name === 'signup' && $ago === 41 ? 7200 : 0);
        $ago !== 60 && $days->execute([$id, $d, $day - $down, $down, $usual, $usual + 80]);
    }
}
$pdo->commit();
$db->table('lookout_monitors')->update(['state' => 'up', 'state_since' => $now - 90 * $day, 'good_at' => $now - 60, 'good_ms' => 120, 'checked_at' => $now - 60, 'ms' => 120, 'status' => 200, 'next_at' => $now]);
$db->table('lookout_monitors')->eq('id', $sites['blog'][0])->update(['cert_until' => $now + 6 * $day + 3600]);
$db->table('lookout_incidents')->insert(['project_id' => $project, 'monitor_id' => $sites['shop'][0], 'started_at' => $now - 5 * 3600, 'confirmed_at' => $now - 5 * 3600 + 20, 'ended_at' => $now - 5 * 3600 + 1320, 'error' => 'status', 'status' => 502, 'good_at' => $now - 5 * 3600 - 60, 'good_ms' => 176, 'taken_by' => $users['luis'], 'taken_at' => $now - 5 * 3600 + 200]);
$incident = (int) $db->getLastId();
$began = $now - 5 * 3600;
foreach ([[0, 'failed', 'status 502', 0], [20, 'opened', 'status 502', 0], [200, 'taken', '', $users['luis']], [900, 'note', 'The disk was full. Clearing old logs.', $users['luis']], [1320, 'ended', '', 0]] as [$after, $kind, $body, $user]) {
    $container['lookoutEvents']->add(['id' => $sites['shop'][0], 'project_id' => $project], $kind, $body, $began + $after, $user, $incident);
}
$beat = $container['lookoutMonitors']->addBeat($project, 'Nightly stock import', 86400, 1800, $now);
$db->table('lookout_monitors')->eq('id', $beat['id'])->update(['state' => 'up', 'good_at' => $now - 40000, 'beat_at' => $now - 40000, 'checked_at' => $now - 40000, 'next_at' => $now + 46400]);
$container['lookoutSettings']->keep('rolled_hour', $thisHour - 3600);
$container['lookoutSettings']->keep('ran_at', $now);
echo json_encode(['project' => $project, 'empty' => $empty, 'sites' => array_map(static fn (array $s): int => $s[0], $sites), 'beat' => $beat['id']]), "\n";
