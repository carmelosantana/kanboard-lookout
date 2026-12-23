<?php

namespace Kanboard\Plugin\Lookout\Test;

/** The sentence at the top, which must never say more than is known. */
final class OverviewTest extends LookoutTestCase
{
    private function say(int $project): string
    {
        $rows = $this->container['lookoutOverview']->rows($project, $this->now);
        $v = $this->container['lookoutOverview']->verdict($project, $rows, $this->now);

        return trim($v['lead'] . ' ' . $v['strong'] . ' ' . $v['detail']);
    }

    private function statuses(int $project): array
    {
        return array_column($this->container['lookoutOverview']->rows($project, $this->now), 'status');
    }

    public function testEachStateHasItsOwnSentence(): void
    {
        $p = $this->project();
        $this->assertStringContainsString('Add your first site.', $this->say($p));
        $this->site($p, 'a.example', new: true);
        $this->assertStringContainsString('The first run has not come yet.', $this->say($p));

        $this->net['a.example'] = ['error' => 'dns', 'status' => null];
        $this->sweep();
        $this->assertStringContainsString('a.example has never worked.', $this->say($p));
        $this->net['a.example'] = [];
        $this->sweep();
        $this->assertStringContainsString('a.example is up.', $this->say($p));

        $b = $this->site($p, 'b.example');
        $this->sweep();
        $this->assertStringContainsString('All 2 are up.', $this->say($p));
        $this->container['lookoutMonitors']->update($this->monitor($b), ['paused_at' => $this->now]);
        $this->assertStringContainsString('1 of 2 are up. The others are paused or in maintenance.', $this->say($p));
        $this->container['lookoutMonitors']->update($this->monitor($b), ['paused_at' => null]);

        $this->net['a.example'] = $this->net['b.example'] = ['error' => 'timeout', 'status' => null];
        $this->sweep();
        $this->sweep();
        $this->assertStringContainsString('2 monitors are down.', $this->say($p));
        $this->assertStringContainsString('a.example, b.example', $this->say($p));
    }

    public function testACertificateThatEndsSoonNeedsAttention(): void
    {
        $p = $this->project();
        $this->site($p, 'a.example');
        $this->site($p, 'b.example');
        $this->net['b.example'] = ['cert_until' => $this->now + 6 * 86400];
        $this->sweep();

        $rows = $this->container['lookoutOverview']->rows($p, $this->now);
        $this->assertSame(['b.example', 'a.example'], array_map(static fn (array $r): string => $r['m']['name'], $rows));
        $this->assertSame([false, true], array_column($rows, 'calm'));
        $this->assertStringContainsString('a certificate ends soon. b.example.', $this->say($p));
    }

    /** The strip has a place for every turn, so a stop of the checker is a visible hole. */
    public function testTheStripShowsTimeNobodyChecked(): void
    {
        $p = $this->project();
        $id = $this->site($p, 'a.example');
        $this->sweep();
        $this->sweep();
        $this->sweep(after: 600);
        $this->net['a.example'] = ['error' => 'timeout', 'status' => null];
        $this->sweep();

        $beats = $this->container['lookoutOverview']->beats($this->monitor($id), $this->now);
        $this->assertCount(60, $beats);
        $this->assertSame(['up', 'up', ...array_fill(0, 9, 'none'), 'up', 'down'], array_column(array_slice($beats, -13), 'kind'));
        $this->assertGreaterThan(0, $beats[58]['height']);
        $this->assertSame(0, $beats[59]['height']);
    }

    public function testAStoppedProjectIsUnknownWhileOthersGoOn(): void
    {
        $p = $this->project();
        $q = $this->project('Other');
        $this->site($p, 'a.example');
        $this->site($q, 'b.example');
        $this->sweep();
        $this->container['lookoutSettings']->saveProject($p, ['stopped' => $this->now]);

        $this->assertSame(['unchecked'], $this->statuses($p));
        $this->assertSame(['up'], $this->statuses($q));
        $this->assertStringContainsString('Nothing is being checked.', $this->say($p));
    }
}
