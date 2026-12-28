<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\Lookout\Net\Intake;

require_once __DIR__ . '/LookoutTestCase.php';

/** The bridge to the real Packet. It runs where Packet lies beside Lookout, as it does in the suite's checkout. */
class IntakeTest extends LookoutTestCase
{
    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = $this->project();
        $this->container['configModel']->save(['application_url' => 'https://kb.example/']);
        $this->container['memoryCache']->flush();
    }

    private function withPacket(): Intake
    {
        if (!is_file(PLUGINS_DIR . '/Packet/Plugin.php') && !is_dir(__DIR__ . '/../../Packet')) {
            $this->markTestSkipped('Packet is not here.');
        }
        $dir = is_dir(PLUGINS_DIR . '/Packet') ? PLUGINS_DIR . '/Packet' : __DIR__ . '/../../Packet';
        spl_autoload_register(static function (string $class) use ($dir): void {
            $file = $dir . '/' . str_replace('\\', '/', substr($class, strlen('Kanboard\\Plugin\\Packet\\'))) . '.php';
            if (str_starts_with($class, 'Kanboard\\Plugin\\Packet\\') && is_file($file)) {
                require_once $file;
            }
        });
        require_once $dir . '/Schema/' . ucfirst(DB_DRIVER) . '.php';
        $version = constant('Kanboard\\Plugin\\Packet\\Schema\\VERSION');
        for ($i = 1; $i <= $version; ++$i) {
            ('Kanboard\\Plugin\\Packet\\Schema\\version_' . $i)($this->container['db']->getConnection());
        }
        $this->container['pluginLoader'] = static fn (): object => new class {
            public function getPlugins(): array
            {
                return ['Packet' => new \stdClass()];
            }
        };

        return new Intake($this->container);
    }

    public function testAReportGoesThroughPacketsFormIntoTheLane(): void
    {
        $intake = $this->withPacket();
        $this->assertNull($intake->refusal());
        $place = $this->container['lookoutLane']->place($this->project);
        $form = $intake->open($this->project, 'Sunroom “status”', $place, '');
        $answer = $intake->hand($form, ['service' => 'Checkout', 'what' => "It fails.\nTwice & <b>more</b>.", 'email' => 'lena@example.org'], '203.0.113.9');
        $this->assertSame(202, $answer['status']);
        $task = $this->container['taskFinderModel']->getById($answer['task']);
        $this->assertSame([$this->project, $place['swimlane_id']], [(int) $task['project_id'], (int) $task['swimlane_id']]);
        foreach (['Checkout', 'It fails.', 'lena@example.org'] as $text) {
            $this->assertStringContainsString($text, $task['description']);
        }

        $this->assertSame($form, $intake->open($this->project, 'Renamed', $place, $form), 'the same form, turned on again');
        $this->assertSame(202, $intake->hand($form, ['service' => 'Something else', 'what' => 'x', 'email' => ''], '203.0.113.9')['status']);
        $intake->close($form);
        $this->assertNotSame(202, $intake->hand($form, ['service' => 'x', 'what' => 'x', 'email' => ''], '203.0.113.9')['status'], 'turned off');
    }

    public function testAnyTitleAndADevelopersOwnMachineWork(): void
    {
        $intake = $this->withPacket();
        $place = $this->container['lookoutLane']->place($this->project);
        foreach (['http://localhost:8080/', 'http://127.0.0.1/', 'https://kb.example:8443/kanboard/', 'https://KB.example'] as $url) {
            $this->container['configModel']->save(['application_url' => $url]);
            $this->container['memoryCache']->flush();
            $this->assertNull($intake->refusal(), $url);
            foreach (["\u{1F469}\u{200D}\u{1F33E} Farm\u{200B} status", str_repeat('ü', 80)] as $title) {
                $form = $intake->open($this->project, $title, $place, '');
                $this->assertSame(202, $intake->hand($form, ['service' => 'x', 'what' => 'x', 'email' => ''], '203.0.113.9')['status'], $url . ' ' . $title);
            }
        }
    }

    public function testOnePersonCantFloodTheBoard(): void
    {
        $intake = $this->withPacket();
        $form = $intake->open($this->project, 'Sunroom', $this->container['lookoutLane']->place($this->project), '');
        $statuses = [];
        for ($i = 0; $i < 12; ++$i) {
            $statuses[] = $intake->hand($form, ['service' => 'x', 'what' => 'x', 'email' => ''], '203.0.113.9')['status'];
        }
        $this->assertSame([202, 429], [$statuses[0], $statuses[11]]);
        $this->assertSame(202, $intake->hand($form, ['service' => 'x', 'what' => 'x', 'email' => ''], '203.0.113.10')['status'], 'somebody else is not held up');
    }

    public function testWithoutPacketOrHttpsItSaysWhy(): void
    {
        $this->assertStringContainsString('Packet', (new Intake($this->container))->refusal());
        $intake = $this->withPacket();
        $this->container['configModel']->save(['application_url' => 'http://kb.example/']);
        $this->container['memoryCache']->flush();
        $this->assertStringContainsString('https', $intake->refusal());
    }
}
