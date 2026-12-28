<?php

/** Prints an MCP token for each person who asks: token.php ana vera. Runs inside the container. */
require '/var/www/app/app/common.php';
$tokens = [];
foreach (array_slice($argv, 1) as $name) {
    $user = $container['userModel']->getByUsername($name);
    $tokens[$name] = $name . ':' . (new Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']))->issue((int) $user['id'], 'e2e', 'write', null)['token'];
}
echo json_encode($tokens), "\n";
