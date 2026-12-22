<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Plugin\Lookout\Model\Actions;
use Kanboard\Plugin\Lookout\Model\Monitors;
use Kanboard\Plugin\Lookout\Plugin;
use KanboardTests\units\Base;

require_once 'tests/units/Base.php';

/** Checks mcp-tools.json against the suite's MCP description rules. */
final class McpManifestTest extends Base
{
    public function testVersionAndHandlersMatchThePlugin(): void
    {
        $manifest = self::manifest();
        $plugin = json_decode((string) file_get_contents(__DIR__.'/../plugin.json'), true);
        $this->assertSame('Lookout', $manifest['plugin']);
        $this->assertSame($plugin['version'], $manifest['version']);
        $this->assertSame([], $manifest['errors']);

        $declared = array_merge(...array_map(
            static fn (array $tool): array => array_column($tool['actions'], 'handler'),
            $manifest['tools']
        ));
        $handlers = (new Plugin($this->container))->getMcpHandlers();
        $this->assertEqualsCanonicalizing($declared, array_keys($handlers));
        $this->assertContainsOnlyInstancesOf(\Closure::class, $handlers);
    }

    public function testToolTextFollowsTheDescriptionRules(): void
    {
        foreach (self::manifest()['tools'] as $tool) {
            $name = $tool['name'];
            $this->assertMatchesRegularExpression('/\Alookout_[a-z_]+\z/', $name);
            $this->assertLessThanOrEqual(32, strlen($name), $name);
            $this->assertMatchesRegularExpression('/\ALookout [a-z ]+\z/', $tool['title'], $name);
            $this->assertLessThanOrEqual(64, strlen($tool['title']), $name);

            $description = $tool['description'];
            $this->assertGreaterThanOrEqual(200, strlen($description), $name);
            $this->assertLessThanOrEqual(600, strlen($description), $name);
            $this->assertStringContainsString('Lookout', $description, $name);
            $this->assertStringNotContainsString('—', $description, $name);
            $sentences = preg_split('/(?<=\.) /', $description);
            $this->assertGreaterThanOrEqual(2, count($sentences), $name);
            $this->assertLessThanOrEqual(5, count($sentences), $name);
            $this->assertLessThan(250, strlen($sentences[0]), $name);
            $this->assertLessThanOrEqual(8, count($tool['actions']), $name);
            foreach ($tool['actions'] as $action) {
                $this->assertMatchesRegularExpression('/\b'.$action['name'].'/i', $description, $name.' '.$action['name']);
            }
            foreach ($tool['argumentSchemas'] ?? [] as $argument => $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), $name.' '.$argument);
            }
            $this->assertLessThan(5000, strlen(json_encode(self::publishedSchema($tool))), $name);
        }
    }

    public function testEveryArgumentHasASchemaAndEveryEnumMatchesTheCode(): void
    {
        $enums = [];
        foreach (self::manifest()['tools'] as $tool) {
            $schemas = $tool['argumentSchemas'] ?? [];
            $used = [];
            foreach ($tool['actions'] as $action) {
                $used = [...$used, ...$action['params']['required'], ...$action['params']['optional']];
            }
            $this->assertEqualsCanonicalizing(array_values(array_unique($used)), array_keys($schemas), $tool['name']);
            foreach ($schemas as $argument => $schema) {
                if (isset($schema['enum'])) {
                    $enums[$argument] = $schema['enum'];
                }
            }
        }
        $this->assertSame(array_keys(Actions::RANGES), $enums['range']);
        $this->assertSame(Monitors::EVERY, $enums['every']);
    }

    public function testOnlyTheReadToolIsForReadTokensAndNothingMutes(): void
    {
        $tools = array_column(self::manifest()['tools'], null, 'name');
        $this->assertSame(['lookout_read', 'lookout_monitors', 'lookout_incidents', 'lookout_pause', 'lookout_removal'], array_keys($tools));
        foreach ($tools as $name => $tool) {
            $read = $name === 'lookout_read';
            $this->assertSame([$read, $read], [$tool['annotations']['readOnlyHint'], $tool['readTokens'] ?? false], $name);
            $this->assertSame($name === 'lookout_removal' ? 'monitor_id' : null, $tool['confirm'] ?? null, $name);
        }
        $this->assertDoesNotMatchRegularExpression('/"(mute|header|token|webhook)/i', (string) file_get_contents(__DIR__ . '/../mcp-tools.json'));
    }

    /** The schema with the text McpServer adds to it. */
    private static function publishedSchema(array $tool): array
    {
        $properties = ['action' => ['type' => 'string', 'enum' => array_column($tool['actions'], 'name'), 'description' => 'Action to run']];
        foreach ($tool['argumentSchemas'] ?? [] as $argument => $schema) {
            $uses = [];
            foreach ($tool['actions'] as $action) {
                foreach (['required', 'optional'] as $kind) {
                    if (in_array($argument, $action['params'][$kind], true)) {
                        $uses[] = $action['name'].' ('.$kind.')';
                    }
                }
            }
            $schema['description'] = trim(($schema['description'] ?? '').' Used by '.implode(', ', $uses).'.');
            $properties[$argument] = $schema;
        }
        if (isset($tool['confirm'])) {
            $properties['confirm'] = ['type' => 'string', 'description' => 'Repeat the value of '.$tool['confirm'].' to confirm.'];
        }
        return ['type' => 'object', 'properties' => $properties, 'required' => ['action'], 'additionalProperties' => false];
    }

    private static function manifest(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
