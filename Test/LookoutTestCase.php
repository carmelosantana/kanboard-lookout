<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lookout\Net\AddressGuard;
use Kanboard\Plugin\Lookout\Net\Resolver;
use Kanboard\Plugin\Lookout\Plugin;
use KanboardTests\units\Base;

require_once 'tests/units/Base.php';

/** A Kanboard with Lookout, a clock that stands still, and a network that answers what the test says. */
abstract class LookoutTestCase extends Base
{
    protected const NOW = 1_800_000_000; // a whole minute

    protected int $now = self::NOW;
    /** host => result fields, or null for a check that never started. Anything unlisted is up. */
    protected array $net = [];
    /** The hosts asked, in order. */
    protected array $asked = [];
    /** The headers that went out with them. */
    protected array $sentHeaders = [];
    /** Webhook calls: [address, body]. */
    protected array $posts = [];
    protected bool $hookWorks = true;
    protected array $mails = [];
    /** host => addresses */
    protected array $dns = [];
    /** Vault entries nobody here can open. */
    protected array $closed = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->initializePlugin();
        $this->container['lookoutClock'] = $this->container->protect(fn (): int => $this->now);
        $this->container['lookoutSleep'] = $this->container->protect(function (int $seconds): void {
            $this->now += $seconds;
        });
        $this->container['realGuard'] = $this->container->raw('lookoutGuard');
        $this->container['lookoutGuard'] = fn ($c): AddressGuard => new AddressGuard($c['lookoutSettings']->ranges(), fn (string $host): array => $this->dns[$host] ?? ['93.184.' . (crc32($host) >> 8 & 255) . '.' . (crc32($host) & 255)]);
        $this->container['lookoutAsk'] = $this->container->protect(function (array $specs): array {
            $results = [];
            foreach ($specs as $key => $spec) {
                $host = parse_url($spec['url'], PHP_URL_HOST);
                $this->asked[] = $host;
                array_push($this->sentHeaders, ...array_filter([$spec['headers']]));
                $answer = array_key_exists($host, $this->net) ? $this->net[$host] : [];
                $answer = $answer instanceof \Closure ? $answer() : $answer;
                if ($answer !== null) {
                    $results[$key] = $answer + ['ok' => !isset($answer['error']), 'error' => null, 'status' => 200, 'ms' => 120, 'cert_until' => null, 'hops' => [], 'ip' => $this->dns[$host][0] ?? $host];
                }
            }

            return $results;
        });
        $this->container['lookoutPost'] = $this->container->protect(function (string $url, string $body): bool {
            $this->posts[] = [$url, json_decode($body, true)];

            return $this->hookWorks;
        });
        $this->container['lookoutMail'] = $this->container->protect(function (array $user, string $subject, string $html): bool {
            $this->mails[] = [$user['username'], $subject, $html];

            return true;
        });
        $this->container['lookoutResolver'] = fn (): Resolver => new Resolver('', '');
        $this->container['lookoutVault'] = $this->container->protect(fn (int $user, int $entry): bool => !in_array($entry, $this->closed, true));
        $this->container['vaultSecrets'] = fn (): object => new class {
            public function describe(string $ref): object
            {
                return (object) ['ok' => !str_contains($ref, 'revoked'), 'reason' => str_contains($ref, 'revoked') ? 'not_shared' : null, 'entryId' => (int) explode('/', $ref)[2]];
            }

            public function read(string $consumer, string $ref, ?string $job = null): object
            {
                if ($consumer !== 'Lookout' || !str_starts_with($ref, 'vault://') || str_contains($ref, 'revoked')) {
                    throw new \RuntimeException('not_shared');
                }

                return new class ('https://hooks.example/' . substr($ref, 8)) {
                    public function __construct(private string $value)
                    {
                    }

                    public function reveal(): string
                    {
                        return $this->value;
                    }
                };
            }
        };
        (new SchemaHandler($this->container))->loadSchema('Lookout');
    }

    protected function initializePlugin(): void
    {
        (new Plugin($this->container))->initialize();
    }

    protected function project(string $name = 'Harvest'): int
    {
        return $this->container['projectModel']->create(['name' => $name]);
    }

    /** A monitor that has worked before, unless $new. */
    protected function site(int $project, string $address, array $with = [], bool $new = false): int
    {
        $added = $this->container['lookoutMonitors']->add($project, $address, $this->now, $with);
        $this->assertArrayHasKey('id', $added, json_encode($added));
        if (!$new) {
            $this->container['db']->table('lookout_monitors')->eq('id', $added['id'])->update(['state' => 'up', 'good_at' => $this->now, 'good_ms' => 120, 'checked_at' => $this->now]);
        }

        return $added['id'];
    }

    protected function monitor(int $id): array
    {
        return $this->container['lookoutMonitors']->find($id);
    }

    /** One run of the job, a minute after the last. */
    protected function sweep(string $trigger = 'cli', int $after = 60): array
    {
        $this->now += $after;
        $before = $this->now;
        $result = $this->container['lookoutSweep']->run($this->now + 55, $trigger);
        $this->now = max($before, intdiv($this->now, 60) * 60);

        return $result;
    }

    protected function rows(string $table): array
    {
        return $this->container['db']->table('lookout_' . $table)->asc('id')->findAll();
    }

    protected function login(string $name, string $role = Role::APP_USER): int
    {
        $id = $this->container['userModel']->create(['username' => $name, 'email' => $name . '@example.com', 'role' => $role]);
        $this->actAs($id);

        return $id;
    }

    protected function actAs(int $id): void
    {
        $this->container['memoryCache']->flush(); // core remembers a role by project, not by user
        $this->container['userSession']->initialize($this->container['userModel']->getById($id));
    }

    protected function member(int $project, int $user, string $role = Role::PROJECT_MEMBER): int
    {
        $this->assertTrue($this->container['projectUserRoleModel']->addUser($project, $user, $role));

        return $user;
    }
}
