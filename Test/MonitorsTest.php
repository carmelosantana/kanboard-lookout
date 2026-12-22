<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Plugin\Lookout\Model\Monitors;

require_once __DIR__ . '/LookoutTestCase.php';

class MonitorsTest extends LookoutTestCase
{
    public function testAnAddressIsEnough(): void
    {
        $id = $this->site($this->project(), 'shop.example', [], true);
        $monitor = $this->monitor($id);

        $this->assertSame(['https://shop.example/', 'shop.example', 'shop.example'], [$monitor['url'], $monitor['host'], $monitor['name']]);
        $this->assertSame(['new', 60, self::NOW], [$monitor['state'], (int) $monitor['every_s'], (int) $monitor['next_at']]);
        $this->assertSame('added', $this->rows('events')[0]['kind']);
    }

    public function testANameCanFollowTheAddress(): void
    {
        $id = $this->site($this->project(), "http://shop.example:8080/cart | The \u{202E}shop");

        $this->assertSame(['http://shop.example:8080/cart', 'The shop'], [$this->monitor($id)['url'], $this->monitor($id)['name']]);
    }

    public function testSaysWhyAnAddressIsRefused(): void
    {
        $project = $this->project();
        $this->dns['inside.example'] = ['10.0.0.5'];
        $id = $this->site($project, 'shop.example');
        $add = fn (string $line): array => $this->container['lookoutMonitors']->add($project, $line, $this->now);

        $this->assertSame(['refused' => 'watched', 'id' => $id], $add('https://SHOP.example'));
        $this->assertSame(['refused' => 'private'], $add('inside.example'));
        $this->assertSame(['refused' => 'blocked'], $add('http://169.254.169.254/latest'));
        $this->assertSame(['refused' => 'port'], $add('shop.example:22'));
        $this->assertSame(['refused' => 'invalid'], $add('ftp://shop.example'));
        $this->assertSame(['refused' => 'invalid'], $add('two words'));
        $this->assertCount(1, $this->rows('monitors'));
    }

    public function testLimitsAndTheSwitchHold(): void
    {
        $project = $this->project();
        $settings = $this->container['lookoutSettings'];
        $add = fn (int $project, string $line): ?string => $this->container['lookoutMonitors']->add($project, $line, $this->now)['refused'] ?? null;
        $settings->saveLimits(['per_project' => 2, 'per_server' => 3]);
        $this->container['memoryCache']->flush();

        $this->assertSame([null, null, 'full'], [$add($project, 'a.example'), $add($project, 'b.example'), $add($project, 'c.example')]);
        $other = $this->project('Other');
        $this->assertSame([null, 'server_full'], [$add($other, 'a.example'), $add($other, 'b.example')]);

        $settings->stop('adding', true, $this->now);
        $this->assertSame('stopped', $add($other, 'b.example'));
        $this->assertSame('stopped', $this->container['lookoutMonitors']->addBeat($other, 'Backup', 3600, 600, $this->now)['refused']);
    }

    public function testAHeartbeatAddressIsKeptOnlyAsAHash(): void
    {
        $monitors = $this->container['lookoutMonitors'];
        $made = $monitors->addBeat($this->project(), 'Nightly backup', 86400, 600, $this->now);

        $this->assertStringNotContainsString($made['token'], json_encode([$this->rows('monitors'), $this->rows('events')]));
        $this->assertSame($made['id'], (int) $monitors->byToken($made['token'])['id']);
        $this->assertNull($monitors->byToken(''));

        $new = $monitors->newToken($this->monitor($made['id']));
        $this->assertNull($monitors->byToken($made['token']), 'the old address stops working');
        $this->assertSame($made['id'], (int) $monitors->byToken($new)['id']);
    }

    public function testEditsAreCheckedAndASecretIsNeverStored(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $edit = fn (array $changes): ?string => $this->container['lookoutMonitors']->edit($this->monitor($id), $changes);

        $this->assertNull($edit(['name' => 'Shop', 'every' => '300', 'expect' => '200, 301-302', 'timeout' => 99, 'text' => 'Basket', 'method' => 'HEAD', 'headers' => ['X-Key' => 'vault://7/password']]));
        $this->assertSame(['Shop', 300], [$this->monitor($id)['name'], (int) $this->monitor($id)['every_s']]);
        $this->assertSame(['method' => 'HEAD', 'expect' => '200,301-302', 'timeout' => 30, 'text' => 'Basket', 'headers' => ['X-Key' => 'vault://7/password']], array_replace(array_flip(['method', 'expect', 'timeout', 'text', 'headers']), Monitors::options($this->monitor($id))));

        foreach (['name' => ' ', 'every' => 61, 'expect' => '200-', 'text' => str_repeat('x', 257)] as $field => $value) {
            $this->assertSame($field, $edit([$field => $value]));
        }
        $this->assertSame('headers', $edit(['headers' => ['X-Key' => 'hunter2']]), 'a secret typed in the open is refused');
        $this->assertSame('headers', $edit(['headers' => ['Host' => 'vault://7/password']]));
        $this->assertStringNotContainsString('hunter2', json_encode($this->rows('monitors')));
    }

    public function testTheStatusNeverClaimsMoreThanWasChecked(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $status = fn (array $change = [], bool $stopped = false): string => Monitors::status($change + $this->monitor($id), $this->now, $stopped);

        $this->assertSame('up', $status());
        $this->assertSame('unchecked', $status([], true));
        $this->assertSame('unchecked', $status(['next_at' => $this->now - 121]));
        $this->assertSame('unchecked', $status(['error' => 'private']));
        $this->assertSame('maintenance', $status(['held_until' => $this->now + 1]));
        $this->assertSame('up', $status(['held_until' => $this->now]));
        $this->assertSame('paused', $status(['paused_at' => 1, 'state' => 'down'], true));
    }

    public function testRemovingLeavesARecordOfWhoDidIt(): void
    {
        $id = $this->site($this->project(), 'shop.example | Shop');
        $this->container['lookoutMonitors']->remove($this->monitor($id), 7, $this->now);

        $this->assertNull($this->container['lookoutMonitors']->find($id));
        $event = $this->rows('events')[1];
        $this->assertSame(['removed', 'Shop', 7], [$event['kind'], $event['body'], (int) $event['user_id']]);
    }

    public function testAProjectsChoicesKeepTheirTypes(): void
    {
        $project = $this->project();
        $settings = $this->container['lookoutSettings'];
        $this->assertSame([true, true, false, ''], array_values(array_slice($settings->project($project), 0, 4)));

        $settings->saveProject($project, ['email' => '1', 'unknown' => 'x']);
        $settings->saveProject($project, ['footfall' => '0']);

        $this->assertSame(['footfall' => false, 'task' => true, 'email' => true, 'hook' => '', 'stopped' => 0], array_replace(['footfall' => 0, 'task' => 0, 'email' => 0, 'hook' => 0, 'stopped' => 0], $settings->project($project)));
    }

    public function testOnlyPrivateRangesCanBeOpened(): void
    {
        $settings = $this->container['lookoutSettings'];
        $this->assertSame('8.8.8.0/24', $settings->saveRanges('10.1.0.0/16, 8.8.8.0/24'));
        $this->assertNull($settings->saveRanges("10.1.0.0/16\n192.168.4.0/24"));
        $this->container['memoryCache']->flush();
        $this->assertSame(['10.1.0.0/16', '192.168.4.0/24'], $settings->ranges());

        $settings->stop('private', true, $this->now);
        $this->assertSame([], $settings->ranges());
        $this->assertCount(2, $settings->savedRanges(), 'the list is kept for when the switch goes back');
    }
}
