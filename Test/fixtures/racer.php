<?php
// One of several requests at once, for RaceTest. Reads {constants, at, call, with} and prints what came of it.
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\Lookout\Net\AddressGuard;
use Kanboard\ServiceProvider;
use Pimple\Container;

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
$container = new Container();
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

    public function headers(): array
    {
        return [];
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
$container['lookoutAccess'] = static fn (Container $c): object => new class ($c) {
    public function __construct(private Container $c)
    {
    }

    public function monitor(string $action, int $id): array
    {
        return $this->c['lookoutMonitors']->find($id);
    }

    public function need(string $action, int $project): int
    {
        return $project;
    }

    public function userId(): int
    {
        return 1;
    }

    public function isPage(): bool
    {
        return true;
    }

    public function isMcp(): bool
    {
        return false;
    }
};
$asked = 0;
$container['lookoutAsk'] = $container->protect(static function (array $specs) use (&$asked): array {
    $asked += count($specs);

    return []; // no answer yet
});
$container['lookoutIntake'] = static fn (): object => new class {
    public function hand(): array
    {
        usleep(20000);

        return ['status' => 202, 'task' => 0];
    }
};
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
    'first' => [$container['lookoutActions']->first([1]), $asked][1],
    'show' => $container['lookoutShown']->change(['id' => 1, 'project_id' => 1], static function (array $now) use ($container, $n): array {
        $kept = array_map(static fn (array $s): array => array_intersect_key($s, ['monitor_id' => 1, 'name' => 1, 'team' => 1, 'about' => 1, 'speed' => 1]), $now);
        $id = (int) array_column($container['lookoutMonitors']->forProject(1), 'id')[$n % 5];

        return array_values([$id => ['monitor_id' => $id, 'name' => "S$n", 'team' => '', 'about' => '', 'speed' => 1]] + array_column($kept, null, 'monitor_id'));
    }),
    'most' => Kanboard\Plugin\Lookout\Model\Reports::most(1, 'f', time()),
    'report' => $container['lookoutReports']->send(['id' => 1, 'project_id' => 1], ['service' => 'other', 'what' => 'x', 'once' => str_pad((string) $n, 22, 'a')], '203.0.113.9')['status'],
    'column' => $container['lookoutIssueActions']->setColumn(1, 1 + $n % 4, 'fixing'),
    'choice' => $container['lookoutSettings']->saveProject(1, [['task', 'email', 'footfall', 'stopped', 'left', 'refused'][$n % 6] => [false, true, false, 7, [7], [7 => 'dns']][$n % 6]]),
});
