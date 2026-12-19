<?php

namespace Kanboard\Plugin\Broadside\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/** The broadside_artifacts handlers. McpServer has already signed the caller in. All of them only read. */
final class McpArtifacts extends Base
{
    private const LIMIT = 25;
    private const MAX_LIMIT = 100;
    private const BODY_BYTES = 65536;
    private const PAGE_BYTES = 262144;
    private const BATCH = 10;

    public function list(array $args): array
    {
        $projectId = $args['project_id'];
        if (! $this->can($projectId, 'view')) {
            throw new AccessDeniedException();
        }
        [$limit, $offset] = self::page($args);
        $rows = $this->artifacts()->page($projectId, $args['search'] ?? '', $args['task_id'] ?? 0, $limit + 1, $offset);

        return [
            'artifacts' => array_map($this->summary(...), array_slice($rows, 0, $limit)),
            'next_offset' => count($rows) > $limit ? $offset + $limit : null,
        ];
    }

    public function read(array $args): array
    {
        $artifact = $this->artifact($args['artifact_id']);
        $version = $args['version'] ?? (int) $artifact['current_version'];
        $body = $this->artifacts()->getVersion((int) $artifact['id'], $version);
        if ($body === null) {
            throw new InvalidArgumentException("This artifact has no version $version.");
        }
        $bytes = strlen($body);
        $offset = $args['body_offset'] ?? 0;
        if ($offset > $bytes) {
            throw new InvalidArgumentException("body_offset is past the end of the page, which has $bytes bytes.");
        }
        // Step back to the start of a character, as mb_strcut does.
        while ($offset > 0 && $offset < $bytes && (ord($body[$offset]) & 0xC0) === 0x80) {
            $offset--;
        }
        $part = mb_strcut($body, $offset, self::BODY_BYTES, 'UTF-8');
        $next = $offset + strlen($part);

        return $this->summary($artifact) + [
            'project_id' => (int) $artifact['project_id'],
            'source_url' => $artifact['source_url'],
            'version' => $version,
            'body' => $part,
            'body_bytes' => $bytes,
            'next_body_offset' => $next < $bytes ? $next : null,
        ];
    }

    public function versions(array $args): array
    {
        $artifact = $this->artifact($args['artifact_id']);
        [$limit, $offset] = self::page($args);
        $rows = $this->artifacts()->versions((int) $artifact['id'], $limit + 1, $offset);

        return [
            'versions' => array_map(static fn (array $row): array => [
                'version' => (int) $row['number'],
                'author' => $row['username'],
                'created_at' => (int) $row['created_at'],
            ], array_slice($rows, 0, $limit)),
            'next_offset' => count($rows) > $limit ? $offset + $limit : null,
        ];
    }

    public function comments(array $args): array
    {
        return $this->rows('comments', $args, fn (int $since, int $limit): array =>
            $this->procedures()->listComments($args['project_id'], $since, $limit, $args['artifact_id'] ?? 0));
    }

    public function submissions(array $args): array
    {
        return $this->rows('submissions', $args, fn (int $since, int $limit): array =>
            $this->procedures()->listSubmissions($args['artifact_id'], $args['form_key'] ?? '', $since, $limit));
    }

    public function contract(array $args): string
    {
        return $this->procedures()->getContract();
    }

    /**
     * Rows after since_id, up to the limit and PAGE_BYTES. One answer may be 64 KiB, so they are read in small batches,
     * and one row more than the limit shows whether there is another page.
     */
    private function rows(string $key, array $args, callable $fetch): array
    {
        [$limit] = self::page($args);
        $since = $args['since_id'] ?? 0;
        $rows = [];
        $bytes = 0;
        do {
            $want = min(self::BATCH, $limit + 1 - count($rows));
            $batch = $fetch($since, $want);
            foreach ($batch as $row) {
                $bytes += strlen(json_encode($row, JSON_PARTIAL_OUTPUT_ON_ERROR)) + 1;
                if (count($rows) === $limit || ($rows !== [] && $bytes > self::PAGE_BYTES)) {
                    return [$key => $rows, 'next_since_id' => $since];
                }
                $rows[] = $row;
                $since = $row['id'];
            }
        } while (count($batch) === $want);

        return [$key => $rows, 'next_since_id' => null];
    }

    /** A live artifact the caller may view. Any other id gets the same refusal. */
    private function artifact(int $id): array
    {
        $artifact = $this->artifacts()->find($id);
        if (empty($artifact) || ! $this->can((int) $artifact['project_id'], 'view')) {
            throw new AccessDeniedException();
        }

        return $artifact + ['publisher_username' => $this->userModel->getById($artifact['creator_id'])['username'] ?? null];
    }

    private function summary(array $artifact): array
    {
        $id = (int) $artifact['id'];
        $summary = [
            'artifact_id' => $id,
            'title' => $artifact['title'],
            'type' => $artifact['type'],
            'current_version' => (int) $artifact['current_version'],
            'task_id' => $artifact['task_id'] === null ? null : (int) $artifact['task_id'],
            'publisher_username' => $artifact['publisher_username'],
            'updated_at' => (int) $artifact['updated_at'],
            'url' => $this->helper->url->to('ArtifactController', 'show', ['plugin' => 'Broadside', 'artifact_id' => $id], '', true),
        ];

        // The page shows the sharing state to managers only. The link itself stays there.
        return $summary + ($this->can((int) $artifact['project_id'], 'share') ? ['shared' => $artifact['share_token'] !== null] : []);
    }

    private function can(int $projectId, string $action): bool
    {
        return (new Access($this->container))->can((int) $this->userSession->getId(), $projectId, $action);
    }

    private function artifacts(): ArtifactModel
    {
        return $this->container['broadsideArtifactModel'];
    }

    private function procedures(): BroadsideProcedureModel
    {
        return new BroadsideProcedureModel($this->container);
    }

    /** @return array{int, int} limit and offset */
    private static function page(array $args): array
    {
        return [min(self::MAX_LIMIT, max(1, $args['limit'] ?? self::LIMIT)), max(0, $args['offset'] ?? 0)];
    }
}
