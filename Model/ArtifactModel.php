<?php

namespace Kanboard\Plugin\Broadside\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use PDO;
use PDOStatement;
use Throwable;

/** Artifact storage and share link management. */
class ArtifactModel extends Base
{
    private const MAX_BODY_BYTES = 5 * 1024 * 1024;

    public function publish(int $projectId, int $userId, array $data): array
    {
        $type = $data['type'] ?? null;
        $body = $data['body'] ?? null;
        $title = $data['title'] ?? null;
        $artifactId = (int) ($data['artifact_id'] ?? 0);
        $taskId = (int) ($data['task_id'] ?? 0);
        $sourceUrl = $data['source_url'] ?? null;

        if (! in_array($type, ['html', 'markdown'], true)) {
            throw new InvalidArgumentException('Artifact type must be html or markdown.');
        }
        if (! is_string($body) || strlen($body) > self::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('Artifact body must be a string of at most 5 MiB.');
        }
        if (! is_string($title)) {
            throw new InvalidArgumentException('Artifact title must be a string.');
        }
        $title = trim($title);
        if ($title === '' || mb_strlen($title, 'UTF-8') > 255) {
            throw new InvalidArgumentException('Artifact title must contain 1 to 255 characters.');
        }
        if ($taskId !== 0 && $this->taskFinderModel->getProjectId($taskId) !== $projectId) {
            throw new InvalidArgumentException('Artifact task must belong to the project.');
        }

        $taskId = $taskId ?: null;
        $sourceUrl = $sourceUrl === '' ? null : $sourceUrl;
        $now = time();
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();

        try {
            if ($artifactId === 0) {
                $pdo->prepare('INSERT INTO broadside_artifacts
                    (project_id, task_id, title, type, current_version, source_url, creator_id, created_at, updated_at)
                    VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?)')
                    ->execute([$projectId, $taskId, $title, $type, $sourceUrl, $userId, $now, $now]);
                $artifactId = $this->db->getLastId();
                $version = 1;
            } else {
                // Increment under the write lock so concurrent publishes get different version numbers.
                $update = $pdo->prepare('UPDATE broadside_artifacts
                    SET current_version = current_version + 1, updated_at = ?, title = ?,
                        task_id = COALESCE(?, task_id), source_url = COALESCE(?, source_url)
                    WHERE id = ? AND project_id = ? AND is_removed = 0 AND type = ?');
                $update->execute([$now, $title, $taskId, $sourceUrl, $artifactId, $projectId, $type]);
                if ($update->rowCount() !== 1) {
                    $storedType = $this->db->table('broadside_artifacts')->eq('id', $artifactId)
                        ->eq('project_id', $projectId)->eq('is_removed', 0)->findOneColumn('type');
                    if ($storedType !== false && $storedType !== $type) {
                        throw new InvalidArgumentException('type cannot change; publish a new artifact');
                    }
                    throw new InvalidArgumentException('Artifact is unavailable in this project.');
                }

                $version = (int) $this->db->table('broadside_artifacts')->eq('id', $artifactId)
                    ->findOneColumn('current_version');
            }

            $pdo->prepare('INSERT INTO broadside_versions (artifact_id, number, body, creator_id, created_at)
                VALUES (?, ?, ?, ?, ?)')->execute([$artifactId, $version, $body, $userId, $now]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return ['artifact_id' => $artifactId, 'version' => $version];
    }

    public function find(int $id): ?array
    {
        return $this->live('a.id = ?', [$id])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function findByShareToken(string $token): ?array
    {
        return $this->live('a.share_token = ?', [$token])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Artifacts that were not removed. A task can move to a project the reader may not see, so `task_id` is
     * the linked task only while it is in the artifact's project. The later column of that name wins.
     */
    private function live(string $where, array $params): PDOStatement
    {
        return $this->db->execute('SELECT a.*, u.username AS publisher_username, t.id AS task_id
            FROM broadside_artifacts a LEFT JOIN users u ON u.id = a.creator_id
            LEFT JOIN tasks t ON t.id = a.task_id AND t.project_id = a.project_id
            WHERE a.is_removed = 0 AND '.$where, $params);
    }

    public function getVersion(int $id, int $number): ?string
    {
        $body = $this->db->table('broadside_versions')->eq('artifact_id', $id)->eq('number', $number)
            ->findOneColumn('body');

        return $body === false ? null : $body;
    }

    public function listByProject(int $projectId): array
    {
        return $this->live('a.project_id = ? ORDER BY a.updated_at DESC, a.id DESC', [$projectId])->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * A short text that differs whenever the project's list does. The version stands for the title: only
     * a publish changes either, and two publishes can share one second.
     */
    public function listState(int $projectId): string
    {
        $rows = $this->db->execute('SELECT a.id, a.current_version, a.updated_at, t.id, u.username
            FROM broadside_artifacts a LEFT JOIN users u ON u.id = a.creator_id
            LEFT JOIN tasks t ON t.id = a.task_id AND t.project_id = a.project_id
            WHERE a.project_id = ? AND a.is_removed = 0 ORDER BY a.id', [$projectId])->fetchAll(PDO::FETCH_NUM);

        return substr(hash('sha256', serialize($rows)), 0, 16);
    }

    /** One page of the project's artifacts in the order of the Artifacts tab, with the publisher's username. */
    public function page(int $projectId, string $search, int $taskId, int $limit, int $offset): array
    {
        $where = 'a.project_id = ?'.($taskId === 0 ? '' : ' AND t.id = ?').' ORDER BY a.updated_at DESC, a.id DESC';
        $params = $taskId === 0 ? [$projectId] : [$projectId, $taskId];
        $search = trim($search);
        if ($search === '') {
            return $this->live($where." LIMIT $limit OFFSET $offset", $params)->fetchAll(PDO::FETCH_ASSOC);
        }

        return array_slice(self::matching($this->live($where, $params)->fetchAll(PDO::FETCH_ASSOC), $search), $offset, $limit);
    }

    /** Artifacts with the text in their title. Done here because the databases fold case differently. */
    public static function matching(array $artifacts, string $search): array
    {
        return array_filter($artifacts, static fn (array $artifact): bool => mb_stripos($artifact['title'], $search) !== false);
    }

    /** Version number, author and time, newest first. */
    public function versions(int $id, ?int $limit = null, int $offset = 0): array
    {
        return $this->db->execute('SELECT v.number, v.created_at, u.username
            FROM broadside_versions v LEFT JOIN users u ON u.id = v.creator_id
            WHERE v.artifact_id = ? ORDER BY v.number DESC'.($limit === null ? '' : " LIMIT $limit OFFSET $offset"), [$id])
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function remove(int $id): bool
    {
        $result = $this->db->execute('UPDATE broadside_artifacts SET is_removed = 1 WHERE id = ? AND is_removed = 0', [$id]);

        return $result !== false && $result->rowCount() === 1;
    }

    public function setShare(int $id, int $userId, bool $enabled): ?string
    {
        $artifact = $this->find($id);
        if (empty($artifact) || ! (new Access($this->container))->can($userId, (int) $artifact['project_id'], 'share')) {
            throw new AccessForbiddenException();
        }

        if (! $enabled) {
            $this->db->execute('UPDATE broadside_artifacts SET share_token = NULL WHERE id = ? AND is_removed = 0', [$id]);
            return null;
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE broadside_artifacts SET share_token = COALESCE(share_token, ?)
                WHERE id = ? AND is_removed = 0')->execute([$token, $id]);
            $stored = $this->find($id);
            if (empty($stored)) {
                throw new AccessForbiddenException();
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->shareUrl($stored['share_token']);
    }

    public function shareUrl(string $token): string
    {
        return $this->helper->url->to('ShareController', 'show', [
            'plugin' => 'Broadside', 'token' => $token,
        ], '', true);
    }
}
