<?php

use Kanboard\Plugin\Broadside\Plugin;
use KanboardTests\units\Base;

// mcp-tools.json against the plugin and the suite's description rules.
class McpManifestTest extends Base
{
    // Kills: a forgotten version bump, a tool naming a handler that is gone, a handler no action names, a lost dependency.
    public function testTheManifestMatchesThePlugin(): void
    {
        $manifest = $this->manifest();
        $plugin = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([$plugin['name'], $plugin['version']], [$manifest['plugin'], $manifest['version']]);
        $this->assertSame('0.7.0', array_column($plugin['recommends'], 'min_version', 'plugin')['McpServer']);
        $handlers = (new Plugin($this->container))->getMcpHandlers();
        $this->assertContainsOnlyInstancesOf(Closure::class, $handlers);
        $this->assertSame(array_keys($handlers), array_column($manifest['tools'][0]['actions'], 'handler'));
    }

    // Kills: a second tool, such as a copy of artifact's writes, and a name that hides McpServer's own artifact tool.
    public function testOneToolThatOnlyReads(): void
    {
        $tools = $this->manifest()['tools'];
        $this->assertSame(['broadside_artifacts'], array_column($tools, 'name'));
        $this->assertSame([['readOnlyHint' => true], true, ['full', 'admin']], [$tools[0]['annotations'], $tools[0]['readTokens'], $tools[0]['profiles']]);
        $used = array_unique(array_merge(...array_map(static fn (array $action): array => array_merge(...array_values($action['params'])), $tools[0]['actions'])));
        $this->assertEqualsCanonicalizing(array_keys($tools[0]['argumentSchemas']), $used);
    }

    // Kills: text over the suite's budget, which some clients cut or drop, and an action the description does not name.
    public function testTheDescriptionFitsTheBudget(): void
    {
        $tool = $this->manifest()['tools'][0];
        $this->assertMatchesRegularExpression('/^[A-Za-z ]{1,64}$/', $tool['title']);
        $text = $tool['description'];
        $this->assertGreaterThanOrEqual(200, strlen($text));
        $this->assertLessThanOrEqual(600, strlen($text));
        $sentences = preg_split('/\.\s+/', $text);
        $this->assertLessThanOrEqual(5, count($sentences));
        $this->assertLessThan(250, strlen($sentences[0]));
        $this->assertStringContainsString('Broadside', $sentences[0]);
        foreach (array_column($tool['actions'], 'name') as $action) {
            $this->assertMatchesRegularExpression('/\b'.$action.'\b/i', $text);
        }
        foreach ($tool['argumentSchemas'] as $argument => $schema) {
            $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), $argument);
        }
        $this->assertLessThan(5000, strlen(json_encode(self::published($tool), JSON_THROW_ON_ERROR)));
    }

    private function manifest(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** The input schema as McpServer publishes it. */
    private static function published(array $tool): array
    {
        $properties = ['action' => ['type' => 'string', 'enum' => array_column($tool['actions'], 'name'), 'description' => 'Action to run']];
        $usage = [];
        foreach ($tool['actions'] as $action) {
            foreach ($action['params'] as $kind => $arguments) {
                foreach ($arguments as $argument) {
                    $usage[$argument][] = "{$action['name']} ($kind)";
                }
            }
        }
        foreach ($usage as $argument => $actions) {
            $schema = $tool['argumentSchemas'][$argument];
            $properties[$argument] = ['description' => trim(($schema['description'] ?? '').' Used by '.implode(', ', $actions).'.')] + $schema;
        }
        return ['type' => 'object', 'properties' => $properties, 'required' => ['action']];
    }
}
