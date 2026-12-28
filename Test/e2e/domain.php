<?php

/** Gives the first public page a domain of its own, with a name server that says what its owner entered. Runs inside the container. */
require '/var/www/app/app/common.php';
$container['dispatcher']->dispatch(new Symfony\Contracts\EventDispatcher\Event(), 'app.bootstrap');
$container['userSession']->initialize($container['userModel']->getByUsername('ana'));
$txt = '';
$container['porchDns'] = $container->protect(static function (string $name, string $type) use (&$txt): array {
    return $type === 'TXT' ? [$txt] : ['198.51.100.7'];
});
// The name leads nowhere outside, so the real question goes to this container's own web server.
$container['porchProbe'] = $container->protect(static fn (string $url): ?string => Kanboard\Plugin\Porch\Net\Probe::ask($url, ['127.0.0.1']));
$page = $container['porchPages']->ofProject(1)[0];
$made = $container['porchActions']->addDomain((int) $page['id'], 'status.harvest.example');
$txt = $made['domain']['proof']['value'];
echo json_encode($container['porchActions']->checkDomain($made['domain']['id'])), "\n";
