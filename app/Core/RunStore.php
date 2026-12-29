<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Execuções do agente (uma por mensagem enviada). A execução roda em um
 * processo PHP CLI separado e grava eventos em storage/runs/{id}.jsonl.
 */
final class RunStore
{
    public const ACTIVE_STATUSES = ['queued', 'running'];

    public static function create(string $sessionId): array
    {
        $id = random_id(8);
        $now = now_dt();
        $stmt = Database::pdo()->prepare(
            'INSERT INTO runs (id, session_id, status, created_at) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$id, $sessionId, 'queued', $now]);
        EventLog::cleanup();
        return [
            'id' => $id,
            'session_id' => $sessionId,
            'status' => 'queued',
            'error' => null,
            'created_at' => $now,
            'started_at' => null,
            'finished_at' => null,
        ];
    }

    public static function find(string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM runs WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? self::format($row) : null;
    }

    public static function activeForSession(string $sessionId): ?array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT * FROM runs WHERE session_id = ? AND status IN ('queued','running') ORDER BY created_at DESC LIMIT 1"
        );
        $stmt->execute([$sessionId]);
        $row = $stmt->fetch();
        return $row ? self::format($row) : null;
    }

    /** Marca como running apenas se ainda estiver queued (respeita cancelamento antecipado). */
    public static function markRunning(string $id): bool
    {
        $stmt = Database::pdo()->prepare(
            "UPDATE runs SET status = 'running', started_at = ? WHERE id = ? AND status = 'queued'"
        );
        $stmt->execute([now_dt(), $id]);
        if ($stmt->rowCount() > 0) {
            EventLog::heartbeat($id, true);
            return true;
        }
        return false;
    }

    public static function finish(string $id, string $status, ?string $error = null): void
    {
        $stmt = Database::pdo()->prepare(
            "UPDATE runs SET status = ?, error = ?, finished_at = ?
             WHERE id = ? AND status IN ('queued','running')"
        );
        $stmt->execute([$status, $error, now_dt(), $id]);
    }

    /** Cancela uma execução. Se ainda estiver na fila, cancela direto; se rodando, sinaliza via arquivo. */
    public static function cancel(string $id): ?array
    {
        $run = self::find($id);
        if (!$run) {
            return null;
        }
        if (in_array($run['status'], self::ACTIVE_STATUSES, true)) {
            @file_put_contents(EventLog::cancelFile($id), (string) time());
            $stmt = Database::pdo()->prepare(
                "UPDATE runs SET status = 'cancelled', error = ?, finished_at = ? WHERE id = ? AND status = 'queued'"
            );
            $stmt->execute(['Cancelado pelo usuário.', now_dt(), $id]);

            // Se o status é "running" mas o processo do agente não dá sinal de vida
            // (ex.: foi encerrado à força), finaliza a execução órfã aqui mesmo.
            if ($run['status'] === 'running' && self::isStaleRunning($id)) {
                $stmt = Database::pdo()->prepare(
                    "UPDATE runs SET status = 'cancelled', error = ?, finished_at = ? WHERE id = ? AND status = 'running'"
                );
                $stmt->execute(['Cancelado pelo usuário (o processo do agente não estava mais em execução).', now_dt(), $id]);
            }
        }
        return self::find($id);
    }

    /** true se uma execução "running" ficou tempo demais sem batimento de vida. */
    public static function isStaleRunning(string $id): bool
    {
        $latest = 0;
        foreach ([EventLog::heartbeatFile($id), EventLog::path($id), EventLog::logFile($id)] as $file) {
            clearstatcache(true, $file);
            if (is_file($file)) {
                $mtime = @filemtime($file);
                if ($mtime !== false) {
                    $latest = max($latest, (int) $mtime);
                }
            }
        }
        // O agente só emite eventos (e atualiza o batimento) entre passos; durante um
        // comando longo pode ficar até 300 s sem atualizar arquivos. Por isso só
        // consideramos órfã uma execução "running" sem nenhum sinal por mais de 320 s
        // (ou, se o agente ainda nem foi lançado e não há arquivo algum, após 20 s).
        $limit = $latest > 0 ? 320 : 20;
        return (time() - $latest) > $limit;
    }

    public static function isCancelRequested(string $id): bool
    {
        clearstatcache(true, EventLog::cancelFile($id));
        if (is_file(EventLog::cancelFile($id))) {
            return true;
        }
        $stmt = Database::pdo()->prepare('SELECT status FROM runs WHERE id = ?');
        $stmt->execute([$id]);
        $status = $stmt->fetchColumn();
        return $status === 'cancelled';
    }

    /** @return array<string,mixed> */
    private static function format(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'session_id' => (string) $row['session_id'],
            'status' => (string) $row['status'],
            'error' => $row['error'] !== null ? (string) $row['error'] : null,
            'created_at' => (string) $row['created_at'],
            'started_at' => $row['started_at'] !== null ? (string) $row['started_at'] : null,
            'finished_at' => $row['finished_at'] !== null ? (string) $row['finished_at'] : null,
        ];
    }
}
