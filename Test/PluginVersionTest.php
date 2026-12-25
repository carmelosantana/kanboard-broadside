<?php

use Kanboard\Plugin\Broadside\Plugin;
use KanboardTests\units\Base;

class PluginVersionTest extends Base
{
    public function testManifestVersionAndRecommendations(): void
    {
        $plugin = new Plugin($this->container);
        $manifest = json_decode(file_get_contents(__DIR__.'/../plugin.json'), false, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('1.5.0', $plugin->getPluginVersion());
        $this->assertSame($plugin->getPluginVersion(), $manifest->version);

        $this->assertIsArray($manifest->recommends);
        $versions = [];
        $reasons = [];
        foreach ($manifest->recommends as $recommendation) {
            $this->assertIsObject($recommendation);
            $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/D', $recommendation->min_version);
            $this->assertIsString($recommendation->reason);
            $this->assertNotSame('', trim($recommendation->reason));
            $this->assertArrayNotHasKey($recommendation->plugin, $versions);
            $versions[$recommendation->plugin] = $recommendation->min_version;
            $reasons[$recommendation->plugin] = $recommendation->reason;
        }
        $this->assertEquals(['Harbor' => '2.3.0', 'AiConnector' => '1.7.0', 'McpServer' => '0.7.0'], $versions);
        $this->assertStringEndsWith('and attributes its AI spend for Purser', $reasons['AiConnector']);
    }
}
