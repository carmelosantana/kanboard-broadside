<?php

use Kanboard\Plugin\Broadside\Model\AiConnectorRewriter;
use Kanboard\Plugin\Broadside\Plugin;
use KanboardTests\units\Base;

class AiRoutingTest extends Base
{
    private function registry(string $profile): object
    {
        return new class ($profile) {
            public array $resolved = [];
            public array $structured = [];

            public function __construct(private string $profile)
            {
            }

            public function resolve(string $feature, ?int $projectId = null, ?string $pick = null): string
            {
                $this->resolved[] = [$feature, $projectId, $pick];

                return $this->profile;
            }

            public function structured(array $messages, string $schema, ?string $profileId = null): array
            {
                $this->structured[] = $profileId;

                return ['html' => '<p>ok</p>'];
            }
        };
    }

    public function testRewriteFeatureIsRegistered(): void
    {
        (new Plugin($this->container))->initialize();
        $features = [];
        foreach ($this->container['hook']->getListeners('aiconnector:features') as $listener) {
            $features = array_merge($features, $listener());
        }
        $this->assertSame([['id' => 'broadside.rewrite', 'label' => 'Rewrite imports', 'plugin' => 'Broadside']], $features);
    }

    public function testStructuredPassesTheResolvedProfileForTheProject(): void
    {
        $registry = $this->registry('profile-a');
        $result = (new AiConnectorRewriter($registry))->structured([], '{}', 7);

        $this->assertSame(['html' => '<p>ok</p>'], $result);
        $this->assertSame([['broadside.rewrite', 7, null]], $registry->resolved);
        $this->assertSame(['profile-a'], $registry->structured);
    }

    public function testRewriterAttributesTheImport(): void
    {
        // AiConnector 1.7+: withAttribution() records the array and returns the same stub.
        $registry = new class {
            public ?array $attribution = null;
            public array $structured = [];

            public function resolve(string $feature, ?int $projectId = null, ?string $pick = null): string
            {
                return 'profile-a';
            }

            public function withAttribution(array $a): static
            {
                $this->attribution = $a;

                return $this;
            }

            public function structured(array $messages, string $schema, ?string $profileId = null): array
            {
                $this->structured[] = $profileId;

                return ['html' => '<p>ok</p>'];
            }
        };

        $result = (new AiConnectorRewriter($registry))->structured([], '{}', 7);

        $this->assertSame(['html' => '<p>ok</p>'], $result);
        $this->assertSame(['feature' => 'broadside.rewrite', 'project_id' => 7], $registry->attribution);
        $this->assertSame(['profile-a'], $registry->structured, 'structured() ran on the attributed registry');
    }

    public function testARegistryWithoutAttributionStillRewrites(): void
    {
        // AiConnector 1.4–1.6: no withAttribution(), structured() is called as before.
        $registry = $this->registry('profile-a');
        $this->assertFalse(method_exists($registry, 'withAttribution'));

        $this->assertSame(['html' => '<p>ok</p>'], (new AiConnectorRewriter($registry))->structured([], '{}', 7));
        $this->assertSame(['profile-a'], $registry->structured);
    }

    public function testEmptyResolutionIsUnavailableAndMakesNoCall(): void
    {
        $registry = $this->registry('');
        $rewriter = new AiConnectorRewriter($registry);

        $this->assertFalse($rewriter->isReady(7));
        $this->assertTrue((new AiConnectorRewriter($this->registry('p')))->isReady(7));
        try {
            $rewriter->structured([], '{}', 7);
            $this->fail('expected an exception');
        } catch (RuntimeException) {
        }
        $this->assertSame([], $registry->structured);
    }
}
