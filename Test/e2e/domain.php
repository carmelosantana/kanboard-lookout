<?php

/** Gives the first public page a domain of its own, with a name server that says what its owner entered. Runs inside the container. */
require '/var/www/app/app/common.php';
$container['dispatcher']->dispatch(new Symfony\Contracts\EventDispatcher\Event(), 'app.bootstrap');
$container['userSession']->initialize($container['userModel']->getByUsername('ana'));
$txt = '';
$container['porchDns'] = $container->protect(static function (string $name, string $type) use (&$txt): array {
    return $type === 'TXT' ? [$txt] : ['198.51.100.7'];
});
// Nothing outside leads to this stack, so the door is asked directly.
$container['porchProbe'] = $container->protect(static fn (string $url): ?string => $container['porchDoor']->answer(['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => parse_url($url, PHP_URL_HOST), 'REQUEST_URI' => parse_url($url, PHP_URL_PATH), 'SCRIPT_NAME' => '/index.php'], [], static fn (): string => '')['body'] ?? null);
$page = $container['porchPages']->ofProject(1)[0];
$made = $container['porchActions']->addDomain((int) $page['id'], 'status.harvest.example');
$txt = $made['domain']['proof']['value'];
echo json_encode($container['porchActions']->checkDomain($made['domain']['id'])), "\n";
