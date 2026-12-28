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
        $edit = fn (array $changes): ?string => $this->container['lookoutMonitors']->edit($this->monitor($id), $changes, 1);

        $this->assertNull($edit(['name' => 'Shop', 'every' => '300', 'expect' => '200, 301-302', 'timeout' => 99, 'text' => 'Basket', 'method' => 'HEAD', 'headers' => ['X-Key' => 'vault://7/password']]));
        $this->assertSame(['Shop', 300], [$this->monitor($id)['name'], (int) $this->monitor($id)['every_s']]);
        $this->assertSame(['method' => 'HEAD', 'expect' => '200,301-302', 'timeout' => 30, 'text' => 'Basket', 'headers' => ['X-Key' => 'vault://7/password'], 'lent' => ['to' => 'https://shop.example:443', 'by' => ['X-Key' => 1]]], Monitors::options($this->monitor($id)));

        foreach (['name' => ' ', 'every' => 61, 'expect' => '200-', 'text' => str_repeat('x', 257)] as $field => $value) {
            $this->assertSame($field, $edit([$field => $value]));
        }
        $this->assertSame('headers', $edit(['headers' => ['X-Key' => 'hunter2']]), 'a secret typed in the open is refused');
        $this->assertSame('headers', $edit(['headers' => ['Host' => 'vault://7/password']]));
        $this->assertStringNotContainsString('hunter2', json_encode($this->rows('monitors')));
    }

    public function testOnlyWhoCanOpenAnEntryMayLendIt(): void
    {
        $project = $this->project();
        $id = $this->site($project, 'shop.example');
        $edit = fn (array $headers, int $user): ?string => $this->container['lookoutMonitors']->edit($this->monitor($id), ['headers' => $headers], $user);
        $this->closed = [42];

        $this->assertSame('vault_entry', $edit(['X-Key' => 'vault://42/password'], 5));
        $this->assertSame('vault_entry', $edit(['X-Key' => 'vault://7/password'], 0), 'nobody is nobody');
        $this->assertSame([], Monitors::options($this->monitor($id))['headers']);
        $this->assertNull($edit(['X-Key' => 'vault://7/password'], 5));

        $this->closed = [42, 7]; // someone who can't open entry 7 saves the same form
        $this->assertNull($edit(['X-Key' => 'vault://7/password'], 6));
        $this->assertSame(['X-Key' => 5], Monitors::options($this->monitor($id))['lent']['by']);
        $this->assertSame('vault_entry', $edit(['X-Other' => 'vault://7/password'], 6), 'but not for another use');
        $this->assertSame('vault_entry', $edit(['X-Key' => 'vault://7/username'], 6));

        $plain = $this->site($project, 'http://plain.example');
        $this->assertSame('headers_http', $this->container['lookoutMonitors']->edit($this->monitor($plain), ['headers' => ['X-Key' => 'vault://1/password']], 5));

        unset($this->container['vaultSecrets']);
        $this->assertSame('vault_off', $edit(['X-New' => 'vault://1/password'], 5));
    }

    public function testAPageThatEchoesAHeaderDoesNotGiveItAwayToAnotherManager(): void
    {
        $id = $this->site($this->project(), 'shop.example');
        $edit = fn (array $changes, int $user): ?string => $this->container['lookoutMonitors']->edit($this->monitor($id), $changes, $user);
        $header = ['headers' => ['X-Key' => 'vault://7/password']];
        $this->assertNull($edit($header + ['text' => 'Welcome'], 5));

        $this->closed = [7];
        $this->assertSame('vault_text', $edit(['text' => 'Bearer a'], 6), 'a guess at the secret');
        $this->assertSame('vault_text', $edit($header + ['text' => 'Bearer a'], 6));
        $this->assertSame('Welcome', Monitors::options($this->monitor($id))['text']);
        $this->assertNull($edit($header + ['text' => 'Welcome', 'name' => 'Shop', 'timeout' => 5], 6), 'the rest of the form is theirs');
        $this->assertNull($edit(['text' => ''], 6), 'looking for nothing tells nothing');
        $this->assertSame('vault_text', $edit(['text' => 'Welcome'], 6));
        $this->assertNull($edit(['headers' => [], 'text' => 'Bearer a'], 6), 'without the header there is nothing to guess');

        $this->closed = [];
        $this->assertNull($edit($header + ['text' => 'Hello'], 5));
    }

    public function testTheWebhookIsLentToOneProject(): void
    {
        $secrets = $this->container['lookoutSecrets'];
        [$one, $two] = [$this->project(), $this->project('Second')];
        $this->assertNull($secrets->lendHook($one, 5, 'vault://9/url'));
        $this->assertSame('https://hooks.example/9/url', $secrets->hook($one));

        $this->closed = [9];
        $this->assertNull($secrets->lendHook($one, 6, 'vault://9/url'), 'saving the same form again changes nothing');
        $this->assertSame(5, $this->container['lookoutSettings']->project($one)['hook_by']);
        $this->assertSame('vault_entry', $secrets->lendHook($two, 6, 'vault://9/url'));
        $this->assertSame('', $this->container['lookoutSettings']->project($two)['hook']);
        $this->assertNull($secrets->lendHook($one, 6, ''));
        $this->expectException(\UnexpectedValueException::class);
        $secrets->hook($one);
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

        $this->assertSame(['footfall' => false, 'task' => true, 'email' => true, 'hook' => '', 'hook_by' => 0, 'stopped' => 0, 'silent' => 0, 'left' => [], 'refused' => [], 'retry' => 0, 'lane' => true, 'lane_id' => 0, 'stages' => []], $settings->project($project));
    }

    public function testOnlyPrivateRangesCanBeOpened(): void
    {
        $settings = $this->container['lookoutSettings'];
        $this->assertSame(['ranges'], array_keys($settings->saveLists(['ranges' => '10.1.0.0/16, 8.8.8.0/24'])));
        $this->assertNull($settings->saveLists(['ranges' => "10.1.0.0/16\n192.168.4.0/24"]));
        $this->container['memoryCache']->flush();
        $this->assertSame(['10.1.0.0/16', '192.168.4.0/24'], $settings->ranges());

        $settings->stop('private', true, $this->now);
        $this->assertSame([], $settings->ranges());
        $this->assertCount(2, $settings->savedRanges(), 'the list is kept for when the switch goes back');
    }
}
