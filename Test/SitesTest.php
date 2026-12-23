<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Lookout\Model\Monitors;
use Kanboard\Plugin\Lookout\Net\AddressGuard;

require_once __DIR__ . '/LookoutTestCase.php';

/** Footfall's sites are watched without being typed again. */
class SitesTest extends LookoutTestCase
{
    private array $footfall = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['footfallSites'] = fn (): object => new class ($this->footfall) {
            public function __construct(private array &$sites)
            {
            }

            public function forProject(int $id): array
            {
                return array_values(array_filter($this->sites, static fn (array $s): bool => $s['project_id'] === $id));
            }
        };
    }

    public function testASiteIsWatchedEveryFiveMinutesFromTheNextRun(): void
    {
        $project = $this->project();
        $this->found($project, 1, 'shop.example', 'Shop');
        $this->sweep();

        $monitor = $this->rows('monitors')[0];
        $this->assertSame(['footfall', 1, 'Shop', 300, 'https://shop.example/', 'up'], [$monitor['source'], (int) $monitor['source_id'], $monitor['name'], (int) $monitor['every_s'], $monitor['url'], $monitor['state']]);
        $this->sweep();
        $this->assertCount(1, $this->rows('monitors'));
    }

    public function testWhatIsWatchedAlreadyOrRemovedIsNotAddedAgain(): void
    {
        $project = $this->project();
        $this->site($project, 'https://shop.example/health');
        $this->found($project, 1, 'shop.example');
        $this->found($project, 2, 'blog.example');
        $this->sweep();
        $this->assertCount(2, $this->rows('monitors'));

        $this->member($project, $this->login('mia'), Role::PROJECT_MANAGER);
        $this->container['lookoutActions']->remove([(int) $this->rows('monitors')[1]['id']]);
        $this->sweep();
        $this->assertCount(1, $this->rows('monitors'));
        $this->assertSame(['watched', 'removed'], array_column($this->container['lookoutSites']->found($project), 'state'));

        $this->container['lookoutSites']->watch($project, 2, $this->now);
        $this->assertCount(2, $this->rows('monitors'), 'a person can take it back');
    }

    public function testSkippedSitesSayWhy(): void
    {
        $project = $this->project();
        $this->dns['intern.example'] = ['10.0.0.5'];
        $this->found($project, 1, 'intern.example');
        $this->found($project, 2, 'app.example', 'App', 'app');
        $this->found($project, 3, '');
        $this->sweep();

        $this->assertSame([], $this->rows('monitors'));
        $this->assertSame([['refused', 'private']], array_map(static fn (array $s): array => [$s['state'], $s['why']], $this->container['lookoutSites']->found($project)));
    }

    public function testAMovedSiteIsFollowed(): void
    {
        $project = $this->project();
        $this->found($project, 1, 'old.example');
        $this->sweep();
        $this->footfall[0]['domain'] = 'new.example';
        $this->sweep();

        $this->assertCount(1, $this->rows('monitors'));
        $this->assertSame('https://new.example/', $this->rows('monitors')[0]['url']);
    }

    public function testAHeaderStaysBehindWhenTheSiteMoves(): void
    {
        $project = $this->project();
        $this->found($project, 1, 'old.example');
        $this->sweep();
        $id = (int) $this->rows('monitors')[0]['id'];
        $this->container['lookoutMonitors']->edit($this->monitor($id), ['text' => 'Welcome', 'headers' => ['X-Key' => 'vault://7/password']], 1);
        $this->sweep(after: 300);
        $this->assertCount(1, $this->sentHeaders);

        $this->footfall[0]['domain'] = 'new.example';
        $this->sweep();
        $this->assertCount(1, $this->sentHeaders, 'nothing from Vault reaches the new address');
        $options = Monitors::options($this->monitor($id));
        $this->assertSame([[], [], 'Welcome'], [$options['headers'], $options['lent'], $options['text']]);
        $this->assertSame('up', $this->monitor($id)['state']);
    }

    public function testTheProjectAndTheServerCanSwitchItOff(): void
    {
        $project = $this->project();
        $this->found($project, 1, 'shop.example');
        $this->container['lookoutSettings']->saveProject($project, ['footfall' => false]);
        $this->sweep();
        $this->assertSame([], $this->rows('monitors'));

        $this->container['lookoutSettings']->saveProject($project, ['footfall' => true]);
        $this->container['lookoutSettings']->stop('adding', true, $this->now);
        $this->sweep();
        $this->assertSame([], $this->rows('monitors'));
    }

    public function testSlowNamesTakeNoTimeFromTheSitesThatAreWatched(): void
    {
        $asked = [];
        $this->slowNames($asked);
        foreach (range(1, 9) as $i) {
            $this->found($this->project("A$i"), $i, "slow$i.example");
        }
        $last = $this->project('Z');
        $id = $this->site($last, 'shop.example');
        $this->sweep();
        $first = (int) $this->monitor($id)['checked_at'];
        $this->assertGreaterThan(self::NOW, $first);
        $this->found($last, 10, 'blog.example');
        for ($run = 1; $run < 10; ++$run) {
            $this->sweep(after: 60);
            $this->assertGreaterThan($first, $first = (int) $this->monitor($id)['checked_at']);
        }
        $this->assertCount(2, $this->rows('monitors'), 'every project gets its turn');
        $this->assertCount(18, $asked, 'each name once, and once with www');

        $this->sweep(after: 900);
        $this->assertGreaterThan(18, count($asked), 'and again later');
    }

    public function testNewProjectsDoNotGoAheadOfOldOnes(): void
    {
        $asked = [];
        $this->slowNames($asked);
        $old = $this->project('Old');
        $made = 0;
        $new = function () use (&$made): void {
            $project = $this->project('New ' . ++$made);
            $this->found($project, 2 * $made, "slow$made.example");
            $this->found($project, 2 * $made + 1, "slower$made.example");
            $this->sweep();
        };
        $new();
        $this->found($old, 100, 'shop.example');
        foreach (range(1, 6) as $run) {
            $new();
        }
        $this->assertCount(1, $this->rows('monitors'));
    }

    /** Names that begin with slow take five seconds and are never found. */
    private function slowNames(array &$asked): void
    {
        $slow = function (string $host) use (&$asked): array {
            if (!str_starts_with($host, 'slow') && !str_starts_with($host, 'www.slow')) {
                return ['93.184.215.14'];
            }
            $asked[] = $host;
            $this->now += 5;

            return [];
        };
        $this->container['lookoutGuard'] = static fn (): AddressGuard => new AddressGuard([], $slow, own: []);
    }

    public function testWithoutFootfallNothingHappens(): void
    {
        unset($this->container['footfallSites']);
        $project = $this->project();
        $this->sweep();
        $this->assertSame([], $this->container['lookoutSites']->found($project));
    }

    private function found(int $project, int $id, string $domain, string $name = 'Site', string $kind = 'web'): void
    {
        $this->footfall[] = ['id' => $id, 'project_id' => $project, 'name' => $name, 'domain' => $domain, 'enabled' => 1, 'kind' => $kind];
    }
}
