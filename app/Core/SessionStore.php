<?php

declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;

/**
 * Sessões de conversa (persistidas no MySQL).
 */
final class SessionStore
{
    public const DEFAULT_TITLE = 'Nova sessão';

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        $sql = "SELECT s.id, s.title, s.workspace, s.created_at, s.updated_at,
                    (SELECT COUNT(*) FROM messages m WHERE m.session_id = s.id) AS message_count,
                    (SELECT r.id FROM runs r
                      WHERE r.session_id = s.id AND r.status IN ('queued','running')
                      ORDER BY r.created_at DESC LIMIT 1) AS active_run_id
                FROM sessions s
                ORDER BY s.updated_at DESC, s.created_at DESC";
        $rows = Database::pdo()->query($sql)->fetchAll();
        return array_map(static function (array $row): array {
            return [
                'id' => (string) $row['id'],
                'title' => (string) $row['title'],
                'workspace' => (string) $row['workspace'],
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
                'message_count' => (int) $row['message_count'],
                'active_run_id' => $row['active_run_id'] !== null ? (string) $row['active_run_id'] : null,
            ];
        }, $rows);
    }

    public static function find(string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM sessions WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        return [
            'id' => (string) $row['id'],
            'title' => (string) $row['title'],
            'workspace' => (string) $row['workspace'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * Valida e normaliza uma pasta de trabalho (precisa existir e ficar dentro da raiz permitida).
     */
    public static function validateWorkspace(string $path): string
    {
        $path = normalize_path($path);
        if ($path === '') {
            throw new InvalidArgumentException('Informe uma pasta de trabalho.');
        }
        $real = realpath($path);
        if ($real === false || !is_dir($real)) {
            throw new InvalidArgumentException('A pasta de trabalho não existe: ' . $path);
        }
        $root = (string) Settings::get('workspace_root');
        if (!Workspace::contains($root, $real)) {
            throw new InvalidArgumentException(
                'A pasta de trabalho precisa estar dentro da raiz permitida: ' . $root
            );
        }
        return normalize_path($real);
    }

    public static function create(string $workspace): array
    {
        $workspace = self::validateWorkspace($workspace);
        $id = random_id(8);
        $now = now_dt();
        $stmt = Database::pdo()->prepare(
            'INSERT INTO sessions (id, title, workspace, created_at, updated_at) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$id, self::DEFAULT_TITLE, $workspace, $now, $now]);
        return self::find($id) ?? [
            'id' => $id,
            'title' => self::DEFAULT_TITLE,
            'workspace' => $workspace,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    public static function rename(string $id, string $title): void
    {
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
        if ($title === '') {
            throw new InvalidArgumentException('O título não pode ficar vazio.');
        }
        $title = mb_substr($title, 0, 120, 'UTF-8');
        $stmt = Database::pdo()->prepare('UPDATE sessions SET title = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$title, now_dt(), $id]);
    }

    public static function updateWorkspace(string $id, string $workspace): string
    {
        $workspace = self::validateWorkspace($workspace);
        $stmt = Database::pdo()->prepare('UPDATE sessions SET workspace = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$workspace, now_dt(), $id]);
        return $workspace;
    }

    public static function touch(string $id, ?string $title = null): void
    {
        if ($title !== null) {
            $title = mb_substr(trim($title), 0, 200, 'UTF-8');
            $stmt = Database::pdo()->prepare('UPDATE sessions SET updated_at = ?, title = ? WHERE id = ?');
            $stmt->execute([now_dt(), $title, $id]);
            return;
        }
        $stmt = Database::pdo()->prepare('UPDATE sessions SET updated_at = ? WHERE id = ?');
        $stmt->execute([now_dt(), $id]);
    }

    public static function delete(string $id): bool
    {
        $stmt = Database::pdo()->prepare('SELECT id FROM runs WHERE session_id = ?');
        $stmt->execute([$id]);
        $runIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        $stmt = Database::pdo()->prepare('DELETE FROM sessions WHERE id = ?');
        $stmt->execute([$id]);
        foreach ($runIds as $runId) {
            @unlink(EventLog::path((string) $runId));
            @unlink(EventLog::cancelFile((string) $runId));
        }
        return $stmt->rowCount() > 0;
    }
}
