<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Plugin\Lookout\Model\Actions;
use Kanboard\Plugin\Lookout\Model\Issues;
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

    /** McpServer 0.8.0 leaves out a tool whose schemas use anything else, or hold lists or objects inside others. */
    public function testEverySchemaIsOneMcpServerTakes(): void
    {
        $known = [
            'string' => ['enum', 'maxLength'], 'integer' => ['enum', 'minimum', 'maximum'], 'number' => ['enum', 'minimum', 'maximum'], 'boolean' => ['enum'],
            'array' => ['items', 'minItems', 'maxItems'], 'object' => ['properties', 'required', 'additionalProperties', 'propertyNames', 'maxProperties'],
        ];
        foreach (self::manifest()['tools'] as $tool) {
            foreach ($tool['argumentSchemas'] ?? [] as $argument => $schema) {
                $inner = [$schema['items'] ?? null, ...array_values($schema['properties'] ?? []), is_array($schema['additionalProperties'] ?? null) ? $schema['additionalProperties'] : null];
                foreach ([$schema, ...array_filter($inner)] as $depth => $one) {
                    $this->assertSame([], array_values(array_diff(array_keys($one), ['type', 'description', ...$known[$one['type']]])), "{$tool['name']} $argument");
                    $this->assertFalse($depth > 0 && in_array($one['type'], ['array', 'object'], true), "{$tool['name']} $argument");
                }
            }
        }
    }

    /** McpServer 0.8.0 refuses the whole plugin when something that removes has no confirmation. */
    public function testWhatRemovesIsBehindAConfirmation(): void
    {
        foreach (self::manifest()['tools'] as $tool) {
            foreach (isset($tool['confirm']) ? [] : $tool['actions'] as $action) {
                $this->assertDoesNotMatchRegularExpression('/(?:^|_)(?:delete|remove|purge|clear|destroy|drop)(?:$|_)/i', $action['name'], $tool['name']);
                $this->assertDoesNotMatchRegularExpression('/^(?:delete|remove)/i', $action['handler'], $tool['name']);
            }
            foreach (isset($tool['confirm']) ? $tool['actions'] : [] as $action) {
                $this->assertContains($tool['confirm'], $action['params']['required'], $tool['name'] . ' ' . $action['name']);
            }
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
        $this->assertEqualsCanonicalizing(array_values(array_unique(array_merge(...array_values(Issues::STAGES)))), $enums['stage']);
        $this->assertSame(array_keys(Issues::STAGES), $enums['kind']);
        $this->assertSame([...array_values(array_diff(Issues::STAGES['outage'], ['over'])), 'nothing'], $enums['card_stage']);
    }

    public function testOnlyTheReadToolIsForReadTokensAndNothingMutes(): void
    {
        $tools = array_column(self::manifest()['tools'], null, 'name');
        $this->assertSame(['lookout_read', 'lookout_monitors', 'lookout_incidents', 'lookout_pause', 'lookout_removal', 'lookout_issue_read', 'lookout_issues', 'lookout_publish', 'lookout_page', 'lookout_issue_removal'], array_keys($tools));
        foreach ($tools as $name => $tool) {
            $read = in_array($name, ['lookout_read', 'lookout_issue_read'], true);
            $this->assertSame([$read, $read], [$tool['annotations']['readOnlyHint'], $tool['readTokens'] ?? false], $name);
            $this->assertSame(['lookout_removal' => 'monitor_id', 'lookout_publish' => 'issue_id', 'lookout_issue_removal' => 'issue_id'][$name] ?? null, $tool['confirm'] ?? null, $name);
            $this->assertSame(isset($tool['confirm']), $tool['annotations']['destructiveHint'] ?? false, "$name: McpServer hides every tool of a plugin that asks for a confirmation without this hint");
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
