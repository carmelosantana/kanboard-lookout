<?php
// One of several requests at once, for RaceTest. Reads {constants, at, call, with} and prints what came of it.
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\Lookout\Net\AddressGuard;
use Kanboard\ServiceProvider;

$task = json_decode($argv[1], true);
foreach ($task['constants'] as $name => $value) {
    define($name, $value);
}
require 'vendor/autoload.php';
require 'app/constants.php';
$loader = new Composer\Autoload\ClassLoader();
$loader->addPsr4('Kanboard\Plugin\\', PLUGINS_DIR);
$loader->register();
$_SESSION = [];
$container = new Pimple\Container();
foreach (['Cache', 'Helper', 'Authentication', 'Database', 'Class', 'Notification', 'Route', 'Avatar', 'Filter', 'Formatter', 'Job', 'Queue', 'Logging', 'ExternalTask', 'Action', 'EventDispatcher'] as $name) {
    $class = "Kanboard\\ServiceProvider\\{$name}Provider";
    $container->register(new $class());
}
(new Kanboard\Plugin\Lookout\Plugin($container))->initialize();
$container['lookoutGuard'] = static fn (): AddressGuard => new AddressGuard([], static fn (): array => ['93.184.215.14'], own: []);
$container['lookoutPost'] = $container->protect(static fn (): bool => true);
$container['lookoutSecrets'] = static fn (): object => new class {
    public function hook(): string
    {
        return 'https://hooks.example/';
    }
};
if ($task['call'] === 'prepare') {
    $container['db'];
    (new SchemaHandler($container))->loadSchema('Lookout');
    $container['projectModel']->create(['name' => 'Harvest']);
    $container['configModel']->save(['lookout_per_project' => 5, 'lookout_per_server' => 5]);
    $made = $container['lookoutMonitors']->add(1, 'first.example', time());
    $container['lookoutSettings']->saveProject(1, ['hook' => 'vault://1/url', 'hook_by' => 1]);
    $container['lookoutIncidents']->open($container['lookoutMonitors']->find($made['id']), time(), time(), 'timeout', null);
    exit('ready');
}
$n = $task['with'];
$now = $task['now'];
$container['db']->table('settings')->count();
while (microtime(true) < $task['at']) {
    usleep(200);
}
echo json_encode(match ($task['call']) {
    'add' => $container['lookoutMonitors']->add(1, "s$n.example", $now),
    'same' => $container['lookoutMonitors']->add(1, 'same.example', $now),
    'test' => $container['lookoutAlerts']->test(1, 'hook', 1, $now),
    'note' => $container['lookoutIncidents']->note($container['lookoutIncidents']->find(1), "Note $n", 1, $now),
    'choice' => $container['lookoutSettings']->saveProject(1, [['task', 'email', 'footfall', 'stopped', 'left', 'refused'][$n % 6] => [false, true, false, 7, [7], [7 => 'dns']][$n % 6]]),
});
