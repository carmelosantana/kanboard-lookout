<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Security\Role;

final class AdminTest extends PagesTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs(1);
    }

    /** What the page sends when every switch is on and nothing else was touched. */
    private function form(array $changes = []): array
    {
        $on = array_fill_keys(['checks', 'alerts', 'beats', 'adding', 'writes', 'private', 'task', 'email', 'hook'], '1');

        return array_filter($changes + $on + ['ranges' => ''], static fn (mixed $v): bool => $v !== null);
    }

    public function testASwitchTurnedOffSaysSinceWhen(): void
    {
        $this->post('LookoutAdminController', 'save', $this->form(['checks' => null, 'agents' => '1', 'per_project' => '7', 'keep_days' => '9999']));

        $settings = $this->container['lookoutSettings'];
        $this->assertSame($this->now, $settings->stoppedAt('checks'));
        $this->assertSame(0, $settings->stoppedAt('alerts'));
        $this->assertTrue($settings->agentsMayPause());
        $this->assertSame([7, 1500], [$settings->limit('per_project'), $settings->limit('keep_days')]);
        $this->assertStringContainsString('Stopped since', $this->get('LookoutAdminController', 'index'));

        $this->now += 100;
        $this->post('LookoutAdminController', 'save', $this->form(['checks' => null]));
        $this->assertSame($this->now - 100, $settings->stoppedAt('checks'), 'saving again keeps the time');
        $this->assertFalse($settings->agentsMayPause());
        $this->post('LookoutAdminController', 'save', $this->form());
        $this->assertSame(0, $settings->stoppedAt('checks'));
    }

    public function testOnlyPrivateRangesCanBeOpenedAndNothingIsSavedOtherwise(): void
    {
        $html = $this->post('LookoutAdminController', 'save', $this->form(['checks' => null, 'ranges' => "10.1.0.0/16\n0.0.0.0/0", 'per_project' => '9']));

        $this->assertStringContainsString('0.0.0.0/0 is not a private range.', $html);
        $this->assertStringContainsString('aria-invalid="true"', $html);
        $this->assertStringContainsString("10.1.0.0/16\n0.0.0.0/0</textarea>", $html, 'what was typed is still there');
        $this->assertSame([], $this->container['lookoutSettings']->savedRanges());
        $this->assertSame(0, $this->container['lookoutSettings']->stoppedAt('checks'));
        $this->assertSame(50, $this->container['lookoutSettings']->limit('per_project'));

        $this->post('LookoutAdminController', 'save', $this->form(['ranges' => "10.1.0.0/16\n192.168.4.0/24"]));
        $this->assertSame(['10.1.0.0/16', '192.168.4.0/24'], $this->container['lookoutSettings']->savedRanges());
    }

    public function testTheAdministratorCanNameAddressesTheServerCanNotSee(): void
    {
        $html = $this->post('LookoutAdminController', 'save', $this->form(['own' => "203.0.114.7\nshop.example", 'per_project' => '9']));
        $this->assertStringContainsString('shop.example is not an IP address.', $html);
        $this->assertSame([50, []], [$this->container['lookoutSettings']->limit('per_project'), $this->container['lookoutSettings']->ownAddresses()]);

        $this->post('LookoutAdminController', 'save', $this->form(['own' => "203.0.114.7\n10.1.0.1", 'ranges' => '10.1.0.0/16']));
        $this->assertSame(['203.0.114.7', '10.1.0.1'], $this->container['lookoutSettings']->ownAddresses());
        $guard = $this->container['realGuard'];
        $why = static fn (string $url): string => $guard->check($url)['why'] ?? 'ok';
        $this->assertSame(['ok', 'blocked', 'blocked', 'ok'], array_map($why, ['https://203.0.114.7/', 'https://203.0.114.7:8443/', 'http://10.1.0.1/', 'http://10.1.0.2/']));
    }

    public function testWitnessesAreFullPublicAddresses(): void
    {
        $settings = $this->container['lookoutSettings'];
        foreach (['ftp://one.test' => 'ftp://one.test is not a web address.', 'http://10.1.0.1/' => 'http://10.1.0.1/ is not a web address.', "a.test\nb.test\nc.test\nd.test\ne.test\nf.test" => 'Five are enough.'] as $typed => $said) {
            $html = $this->post('LookoutAdminController', 'save', $this->form(['witnesses' => $typed]));
            $this->assertStringContainsString($said, $html);
            $this->assertStringContainsString($typed . '</textarea>', $html);
            $this->assertSame([], $settings->witnesses());
        }
        $this->post('LookoutAdminController', 'save', $this->form(['witnesses' => "one.test\nhttp://two.test/ok"]));
        $this->assertSame(['https://one.test', 'http://two.test/ok'], $settings->witnesses());
    }

    public function testOneProjectCanBeStopped(): void
    {
        $this->site($this->project, 'shop.example');
        $id = (string) $this->project;
        $this->post('LookoutAdminController', 'project', ['project' => $id, 'stop' => '1']);
        $this->assertSame($this->now, $this->container['lookoutSettings']->project($this->project)['stopped']);
        $this->sweep();
        $this->assertSame([], $this->asked);
        $this->post('LookoutAdminController', 'project', ['project' => $id, 'stop' => '0']);
        $this->sweep();
        $this->assertSame(['shop.example'], $this->asked);
    }

    public function testChangesNeedTheToken(): void
    {
        foreach (['save', 'project'] as $action) {
            foreach (['GET', 'POST'] as $verb) {
                try {
                    $this->ask($verb, 'LookoutAdminController', $action, [], ['project' => (string) $this->project, 'stop' => '1', 'csrf_token' => 'wrong'], false);
                    $this->fail("$verb $action went through");
                } catch (AccessForbiddenException) {
                    $this->assertSame(0, $this->container['lookoutSettings']->stoppedAt('checks'));
                }
            }
        }
        $map = $this->container['applicationAccessMap'];
        $this->assertSame([Role::APP_ADMIN], $map->getRoles('LookoutAdminController', 'save'));
        $this->assertContains(Role::APP_PUBLIC, $map->getRoles('LookoutBeatController', 'beat'));
    }

    public function testBothSettingsPagesKeepHarborsContract(): void
    {
        $this->site($this->project, 'shop.example');
        $this->assertSettingsContract($this->get('LookoutAdminController', 'index'), 'indexed', '#config-section .sidebar-content');
        $this->container['lookoutSettings']->saveProject($this->project, ['email' => true, 'hook' => 'vault://1/revoked']);
        $html = $this->get('LookoutManageController', 'alerts');
        $this->assertSettingsContract($html, 'split', '.sidebar-content', 'project');
        $this->assertStringContainsString('share it with Lookout', $html);
    }

    /** From Harbor's docs/settings-kit.md. */
    private function assertSettingsContract(string $html, string $layout, string $contentSelector, ?string $scope = null): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertSame($layout, $page->getAttribute('data-layout'));
        $this->assertSame($scope, $page->getAttribute('data-scope'));
        $forms = $content->querySelectorAll('form[data-settings-form]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertTrue($page->contains($form));
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        $this->assertCount(1, $bars);
        $bar = $bars->item(0);
        $this->assertTrue($form->contains($bar));
        $this->assertTrue($bar->classList->contains('form-actions'));
        $this->assertSame('Save', trim($bar->querySelector('button[type="submit"]')->textContent));

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            if (!in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true) || $setting->hasAttribute('data-width')) {
                $this->assertContains($setting->getAttribute('data-width'), ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }
        foreach ($content->querySelectorAll('label[for]') as $label) {
            $this->assertNotNull($document->getElementById($label->getAttribute('for')), $label->getAttribute('for'));
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }
}
