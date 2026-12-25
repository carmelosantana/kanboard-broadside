<?php

namespace Kanboard\Plugin\Broadside;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Broadside\Api\BroadsideProcedure;
use Kanboard\Plugin\Broadside\Model\Access;
use Kanboard\Plugin\Broadside\Model\AiConnectorRewriter;
use Kanboard\Plugin\Broadside\Model\ArtifactModel;
use Kanboard\Plugin\Broadside\Model\McpArtifacts;

class Plugin extends Base
{
    public function initialize(): void
    {
        $this->container['broadsideArtifactModel'] = static fn ($container) => new ArtifactModel($container);
        $this->route->addRoute('broadside/raw/:artifact_id/:version', 'RawController', 'show', 'Broadside');
        $this->route->addRoute('broadside/project/:project_id', 'ArtifactController', 'index', 'Broadside');
        $this->route->addRoute('broadside/artifact/:artifact_id', 'ArtifactController', 'show', 'Broadside');
        $this->route->addRoute('broadside/artifact/:artifact_id/submit', 'BridgeController', 'submit', 'Broadside');
        $this->route->addRoute('broadside/artifact/:artifact_id/results', 'BridgeController', 'results', 'Broadside');
        $this->route->addRoute('broadside/s/:token', 'ShareController', 'show', 'Broadside');
        $this->applicationAccessMap->add('ShareController', 'show', Role::APP_PUBLIC);

        $this->hook->on('aiconnector:features', static fn (): array => [
            ['id' => AiConnectorRewriter::FEATURE, 'label' => t('Rewrite imports'), 'plugin' => 'Broadside'],
        ]);

        // Tells Beige Code what it can show. Every artifact call checks the project itself.
        $this->hook->on('beige:addons', static fn (): array => [['id' => 'artifacts', 'api' => 1, 'scope' => 'project']]);

        $access = new Access($this->container);
        $canView = fn (int $projectId): bool => $access->can((int) $this->userSession->getId(), $projectId, 'view');
        foreach (['template:project:dropdown', 'template:project-header:view-switcher', 'template:project:sidebar'] as $hook) {
            $this->helper->hook->attachCallable($hook, 'Broadside:project/menu_item', fn (array $project): array => [
                'canViewArtifacts' => $canView((int) $project['id']),
                'showIcon' => $hook !== 'template:project:sidebar',
            ]);
        }

        $this->helper->hook->attachCallable('template:task:sidebar:information', 'Broadside:task/sidebar',
            function (array $task) use ($canView): array {
                $artifacts = $canView((int) $task['project_id'])
                    ? $this->db->table('broadside_artifacts')->eq('task_id', $task['id'])
                        ->eq('project_id', $task['project_id'])->eq('is_removed', 0)
                        ->orderBy('updated_at', 'DESC')->orderBy('id', 'DESC')->findAll()
                    : [];
                return ['linkedArtifacts' => $artifacts];
            }
        );

        if (isset($this->container['api'])) {
            $this->api->getProcedureHandler()->withObject(new BroadsideProcedure($this->container));
        }
    }

    /** Called by McpServer, which checks the caller's token first. See mcp-tools.json. */
    public function getMcpHandlers(): array
    {
        $artifacts = new McpArtifacts($this->container);

        return [
            'listArtifacts' => $artifacts->list(...),
            'readArtifact' => $artifacts->read(...),
            'listVersions' => $artifacts->versions(...),
            'listComments' => $artifacts->comments(...),
            'listSubmissions' => $artifacts->submissions(...),
            'readContract' => $artifacts->contract(...),
        ];
    }

    public function getPluginName(): string
    {
        return 'Broadside';
    }

    public function getPluginDescription(): string
    {
        return 'Publish project artifacts as sandboxed HTML or Markdown pages.';
    }

    public function getPluginVersion(): string
    {
        return '1.5.0';
    }

    public function getPluginAuthor(): string
    {
        return 'Carmelo Santana';
    }

    public function getPluginHomepage(): string
    {
        return 'https://github.com/carmelosantana/kanboard-broadside';
    }

    public function getPluginLicense(): string
    {
        return 'MIT';
    }

    public function getCompatibleVersion(): string
    {
        return '>=1.2.47';
    }
}
