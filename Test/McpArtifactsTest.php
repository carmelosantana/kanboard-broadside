<?php

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Broadside\Model\ArtifactModel;
use Kanboard\Plugin\Broadside\Model\CommentModel;
use Kanboard\Plugin\Broadside\Model\SubmissionModel;
use Kanboard\Plugin\Broadside\Plugin;
use KanboardTests\units\Base;

require_once __DIR__.'/BroadsideHarness.php';

// The MCP handlers. ProcedureTest, CommentApiTest and SubmissionTest cover the JSON-RPC procedures, which stay as they were.
class McpArtifactsTest extends Base
{
    use BroadsideHarness;

    private const TABLES = ['broadside_artifacts', 'broadside_versions', 'broadside_comments', 'broadside_submissions', 'settings'];
    private ArtifactModel $artifacts;
    private array $handlers;
    private int $artifact;
    private int $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBroadside();
        $this->handlers = (new Plugin($this->container))->getMcpHandlers();
        $this->artifacts = $this->container['broadsideArtifactModel'];
        $this->artifact = $this->publish('Report');
        $this->foreign = $this->publish('Hidden plan', $this->otherProject, 'outsider');
        $this->loginAs('viewer');
    }

    // Kills: an action without a user or project check.
    public function testEachActionChecksTheCallerOnEveryCall(): void
    {
        $this->users['disabled'] = (int) $this->container['userModel']->create(['username' => 'disabled']);
        $this->container['projectUserRoleModel']->addUser($this->project, $this->users['disabled'], Role::PROJECT_MANAGER);
        $this->container['userModel']->disable($this->users['disabled']);
        $this->users['admin'] = (int) $this->container['userModel']->create(['username' => 'boss', 'role' => Role::APP_ADMIN]);
        $project = ['project_id' => $this->project];
        $artifact = ['artifact_id' => $this->artifact];
        $calls = ['listArtifacts' => $project, 'readArtifact' => $artifact, 'listVersions' => $artifact,
            'listComments' => $project, 'listSubmissions' => $artifact, 'readContract' => []];
        $this->assertSame(array_keys($calls), array_keys($this->handlers));
        foreach (['viewer' => true, 'member' => true, 'manager' => true, 'admin' => true, 'outsider' => false, 'disabled' => false, '' => false] as $user => $allowed) {
            $user === '' ? $_SESSION = [] : $this->loginAs($user);
            foreach ($calls as $handler => $args) {
                $expected = $handler === 'readContract' ? $user !== '' : $allowed;
                $this->assertSame($expected, $this->allowed($handler, $args), "$user $handler");
            }
        }
    }

    // Kills: an artifact id trusted without its project, or a refusal that tells an existing id from a missing one.
    public function testMissingRemovedAndForeignArtifactsAreRefusedAlike(): void
    {
        $removed = $this->publish('Old');
        $this->artifacts->remove($removed);
        (new CommentModel($this->container))->create($this->foreign, $this->users['outsider'], 'Secret remark');
        foreach ([$this->foreign, $removed, 99999] as $id) {
            foreach (['readArtifact', 'listVersions', 'listSubmissions'] as $handler) {
                $this->assertFalse($this->allowed($handler, ['artifact_id' => $id]), "$handler $id");
            }
            $this->assertSame(['comments' => [], 'next_since_id' => null],
                $this->handlers['listComments'](['project_id' => $this->project, 'artifact_id' => $id]));
        }
        $task = (int) $this->container['taskCreationModel']->create(['title' => 'Hidden', 'project_id' => $this->otherProject]);
        $this->publish('Linked', $this->otherProject, 'outsider', ['task_id' => $task]);
        $this->assertSame([], $this->handlers['listArtifacts'](['project_id' => $this->project, 'task_id' => $task])['artifacts']);
    }

    // Kills: a changed or lost field, and the sharing state shown to anyone but a manager.
    public function testListAndReadDescribeTheArtifact(): void
    {
        $task = (int) $this->container['taskCreationModel']->create(['title' => 'Work', 'project_id' => $this->project]);
        $id = $this->publish('Linked', data: ['task_id' => $task, 'source_url' => 'https://example.org/source']);
        $url = $this->artifacts->setShare($id, $this->users['manager'], true);
        $token = $this->artifacts->find($id)['share_token'];
        $row = $this->artifacts->find($id);
        $expected = ['artifact_id' => $id, 'title' => 'Linked', 'type' => 'markdown', 'current_version' => 1, 'task_id' => $task,
            'publisher_username' => 'member', 'updated_at' => (int) $row['updated_at'],
            'url' => $this->container['helper']->url->to('ArtifactController', 'show', ['plugin' => 'Broadside', 'artifact_id' => $id], '', true)];
        foreach (['viewer', 'member', 'manager'] as $user) {
            $this->loginAs($user);
            $shared = $user === 'manager' ? ['shared' => true] : [];
            $list = $this->handlers['listArtifacts'](['project_id' => $this->project, 'task_id' => $task]);
            $this->assertSame(['artifacts' => [$expected + $shared], 'next_offset' => null], $list, $user);
            $read = $this->handlers['readArtifact'](['artifact_id' => $id]);
            $this->assertSame($expected + $shared + ['project_id' => $this->project, 'source_url' => 'https://example.org/source',
                'version' => 1, 'body' => 'Body of Linked', 'body_bytes' => 14, 'next_body_offset' => null], $read, $user);
            $this->assertStringNotContainsString($token, json_encode([$list, $read, $url === null]));
        }
        $this->assertFalse($this->handlers['readArtifact'](['artifact_id' => $this->artifact])['shared']);
    }

    // Kills: a missing default or ceiling, a wrong order, and a page that skips or repeats an artifact.
    public function testListIsBoundedAndPaged(): void
    {
        $ids = [$this->artifact];
        for ($i = 1; $i <= 100; $i++) {
            $ids[] = $this->publish(sprintf('Page %03d', $i));
        }
        $this->container['db']->getConnection()->exec('UPDATE broadside_artifacts SET updated_at = 1000');
        $ids = array_reverse($ids);
        foreach ([[[], 0, 25, 25], [['limit' => 1], 0, 1, 1], [['limit' => 100], 0, 100, 100], [['limit' => 101], 0, 100, 100],
            [['limit' => 100, 'offset' => 1], 1, 100, null], [['offset' => 101], 101, 0, null], [['search' => 'pAGe', 'limit' => 2, 'offset' => 98], 98, 2, null],
            [['search' => 'page', 'limit' => 2], 0, 2, 2]] as [$args, $from, $count, $next]) {
            $page = $this->handlers['listArtifacts'](['project_id' => $this->project] + $args);
            $this->assertSame([array_slice($ids, $from, $count), $next], [array_column($page['artifacts'], 'artifact_id'), $page['next_offset']], json_encode($args));
        }
    }

    // Kills: a search that reads % or _ as a wildcard, or ignores the case of accented letters.
    public function testSearchMatchesTheTitleLiterally(): void
    {
        $ids = [];
        foreach (['100% done', '1000 done', 'a_b', 'axb', 'ÉTÉ plan'] as $title) {
            $ids[$title] = $this->publish($title);
        }
        foreach (['100%' => ['100% done'], 'A_B' => ['a_b'], 'été' => ['ÉTÉ plan'], ' DONE ' => ['1000 done', '100% done'], '\\' => []] as $search => $titles) {
            $found = $this->handlers['listArtifacts'](['project_id' => $this->project, 'search' => (string) $search])['artifacts'];
            $this->assertEqualsCanonicalizing($titles, array_column($found, 'title'), (string) $search);
            $web = ArtifactModel::matching($this->artifacts->listByProject($this->project), trim((string) $search));
            $this->assertEqualsCanonicalizing($titles, array_column($web, 'title'), 'web '.$search);
        }
    }

    // Kills: a body cut inside a character, and parts that do not join to the original bytes.
    public function testALongPageIsReadInParts(): void
    {
        $exact = str_repeat('a', 65536);
        $large = 'x'.str_repeat('é😀<b>', 500000);
        foreach ([$exact => 1, 'x'.$exact => 2, $large => null] as $body => $parts) {
            $body = (string) $body;
            $id = $this->publish('Long', data: ['body' => $body]);
            $read = '';
            $calls = 0;
            for ($offset = 0; $offset !== null; $calls++) {
                $part = $this->handlers['readArtifact'](['artifact_id' => $id, 'body_offset' => $offset]);
                $this->assertLessThanOrEqual(65536, strlen($part['body']));
                $this->assertSame(strlen($body), $part['body_bytes']);
                $this->assertTrue(mb_check_encoding($part['body'], 'UTF-8'));
                $read .= $part['body'];
                $offset = $part['next_body_offset'];
            }
            $this->assertTrue($body === $read, 'The parts join to the page');
            $this->assertSame($parts ?? $calls, $calls);
        }
        $inside = $this->handlers['readArtifact'](['artifact_id' => $id, 'body_offset' => 2]);
        $this->assertStringStartsWith('é😀', $inside['body']);
        $this->assertSame(1 + strlen($inside['body']), $inside['next_body_offset']);
        $this->assertRefused('past the end', 'readArtifact', ['artifact_id' => $id, 'body_offset' => strlen($large) + 1]);
    }

    // Kills: versions in the wrong order or with the artifact's publisher as everyone's author.
    public function testVersionsNameTheirAuthors(): void
    {
        $this->publish('Report', data: ['artifact_id' => $this->artifact, 'body' => 'Second'], user: 'manager');
        $page = $this->handlers['listVersions'](['artifact_id' => $this->artifact]);
        $this->assertSame([[[2, 'manager'], [1, 'member']], null], [array_map(static fn (array $row): array => [$row['version'], $row['author']], $page['versions']), $page['next_offset']]);
        $this->assertSame(['version', 'author', 'created_at'], array_keys($page['versions'][0]));
        $page = $this->handlers['listVersions'](['artifact_id' => $this->artifact, 'limit' => 1]);
        $this->assertSame([[2], 1], [array_column($page['versions'], 'version'), $page['next_offset']]);
        $page = $this->handlers['listVersions'](['artifact_id' => $this->artifact, 'limit' => 1, 'offset' => 1]);
        $this->assertSame([[1], null], [array_column($page['versions'], 'version'), $page['next_offset']]);
        $this->assertSame('Body of Report', $this->handlers['readArtifact'](['artifact_id' => $this->artifact, 'version' => 1])['body']);
        $this->assertSame('Second', $this->handlers['readArtifact'](['artifact_id' => $this->artifact])['body']);
        $this->assertRefused('This artifact has no version 3.', 'readArtifact', ['artifact_id' => $this->artifact, 'version' => 3]);
    }

    // Kills: a changed comment row, and a page that loses its place.
    public function testCommentsKeepTheirRowsAndContinue(): void
    {
        $comments = new CommentModel($this->container);
        for ($i = 1; $i <= 30; $i++) {
            $ids[] = $comments->create($this->artifact, $this->users['viewer'], "Remark $i");
        }
        $project = ['project_id' => $this->project];
        $all = (new \Kanboard\Plugin\Broadside\Api\BroadsideProcedure($this->container))->artifactCommentList($this->project);
        $page = $this->handlers['listComments']($project);
        $this->assertSame([array_slice($all, 0, 25), $ids[24]], [$page['comments'], $page['next_since_id']]);
        $page = $this->handlers['listComments']($project + ['since_id' => $ids[24]]);
        $this->assertSame([array_slice($all, 25), null], [$page['comments'], $page['next_since_id']]);
        foreach ([1 => $ids[0], 10 => $ids[9], 30 => null, 100 => null] as $limit => $next) {
            $page = $this->handlers['listComments']($project + ['limit' => $limit, 'artifact_id' => $this->artifact]);
            $this->assertSame([min(30, $limit), $next], [count($page['comments']), $page['next_since_id']]);
        }
    }

    // Kills: a page of large answers over the result limit, an answer lost between pages, and a page with none.
    public function testLargeAnswersArriveInSeveralPages(): void
    {
        $answers = new SubmissionModel($this->container);
        for ($i = 0; $i < 10; $i++) {
            $ids[] = $answers->create($this->artifact, $this->users[['viewer', 'member'][$i % 2]], 1, $i < 9 ? 'poll' : 'other',
                json_encode(['n' => $i, 'text' => str_repeat('a', 65000)]), false);
        }
        $seen = [];
        $pages = 0;
        for ($since = 0; $since !== null; $pages++) {
            $page = $this->handlers['listSubmissions'](['artifact_id' => $this->artifact, 'since_id' => $since]);
            $this->assertNotSame([], $page['submissions']);
            $this->assertLessThanOrEqual(262144, strlen(json_encode($page['submissions'])));
            $seen = [...$seen, ...array_column($page['submissions'], 'id')];
            $since = $page['next_since_id'];
        }
        $this->assertSame([$ids, 3], [$seen, $pages]);
        $this->assertEquals($answers->listByArtifact($this->artifact, 'other'), $this->handlers['listSubmissions'](['artifact_id' => $this->artifact, 'form_key' => 'other'])['submissions']);
        $this->assertRefused('Form key', 'listSubmissions', ['artifact_id' => $this->artifact, 'form_key' => 'No Such']);
    }

    // Kills: a read that writes, which a read-only token could then reach.
    public function testTheReadsWriteNothing(): void
    {
        (new CommentModel($this->container))->create($this->artifact, $this->users['viewer'], 'Remark');
        (new SubmissionModel($this->container))->create($this->artifact, $this->users['viewer'], 1, 'poll', '{"a":1}', false);
        $before = $this->snapshot();
        foreach ($this->handlers as $handler) {
            $handler(['project_id' => $this->project, 'artifact_id' => $this->artifact]);
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(file_get_contents(__DIR__.'/../CONTRACT.md'), $this->handlers['readContract']([]));
    }

    private function publish(string $title, ?int $project = null, string $user = 'member', array $data = []): int
    {
        return $this->artifacts->publish($project ?? $this->project, $this->users[$user],
            $data + ['title' => $title, 'type' => 'markdown', 'body' => 'Body of '.$title])['artifact_id'];
    }

    private function loginAs(string $user): void
    {
        $_SESSION['user'] = $this->container['userModel']->getById($this->users[$user]);
    }

    private function allowed(string $handler, array $args): bool
    {
        try {
            $this->handlers[$handler]($args);
            return true;
        } catch (AccessDeniedException) {
            return false;
        }
    }

    private function assertRefused(string $message, string $handler, array $args): void
    {
        try {
            $this->handlers[$handler]($args);
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString($message, $error->getMessage());
            return;
        }
        $this->fail("$handler accepted ".json_encode($args));
    }

    private function snapshot(): array
    {
        return array_map(fn (string $table): array => $this->container['db']->table($table)->findAll(), self::TABLES);
    }
}
