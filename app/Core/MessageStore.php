<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Mensagens das sessões (histórico no padrão OpenAI: user / assistant / tool).
 */
final class MessageStore
{
    /**
     * @param array{tool_calls?:?array,tool_call_id?:?string,tool_name?:?string,meta?:?array} $opts
     * @return array<string,mixed>
     */
    public static function add(
        string $sessionId,
        ?string $runId,
        string $role,
        ?string $content,
        array $opts = []
    ): array {
        $toolCalls = $opts['tool_calls'] ?? null;
        $toolCallId = $opts['tool_call_id'] ?? null;
        $toolName = $opts['tool_name'] ?? null;
        $meta = $opts['meta'] ?? null;
        $createdAt = now_dt_ms();

        $stmt = Database::pdo()->prepare(
            'INSERT INTO messages (session_id, run_id, role, content, tool_calls, tool_call_id, tool_name, meta, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $sessionId,
            $runId,
            $role,
            $content,
            $toolCalls !== null ? json_encode_utf8($toolCalls) : null,
            $toolCallId,
            $toolName,
            $meta !== null ? json_encode_utf8($meta) : null,
            $createdAt,
        ]);
        $id = (int) Database::pdo()->lastInsertId();

        return [
            'id' => $id,
            'role' => $role,
            'content' => $content,
            'tool_calls' => $toolCalls,
            'tool_call_id' => $toolCallId,
            'tool_name' => $toolName,
            'meta' => $meta,
            'created_at' => $createdAt,
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function forSession(string $sessionId): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM messages WHERE session_id = ? ORDER BY id ASC');
        $stmt->execute([$sessionId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = self::formatRow($row);
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private static function formatRow(array $row): array
    {
        $toolCalls = null;
        if ($row['tool_calls'] !== null && $row['tool_calls'] !== '') {
            $decoded = json_decode((string) $row['tool_calls'], true);
            $toolCalls = is_array($decoded) ? $decoded : null;
        }
        $meta = null;
        if ($row['meta'] !== null && $row['meta'] !== '') {
            $decoded = json_decode((string) $row['meta'], true);
            $meta = is_array($decoded) ? $decoded : null;
        }
        return [
            'id' => (int) $row['id'],
            'role' => (string) $row['role'],
            'content' => $row['content'] !== null ? (string) $row['content'] : null,
            'tool_calls' => $toolCalls,
            'tool_call_id' => $row['tool_call_id'] !== null ? (string) $row['tool_call_id'] : null,
            'tool_name' => $row['tool_name'] !== null ? (string) $row['tool_name'] : null,
            'meta' => $meta,
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * Monta o histórico no formato aceito por /chat/completions.
     * Garante que todo tool_call tenha uma mensagem "tool" correspondente (histórico consistente).
     *
     * @return list<array<string,mixed>>
     */
    public static function apiHistory(string $sessionId, string $systemPrompt, bool $includeReasoningForTools): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM messages WHERE session_id = ? ORDER BY id ASC');
        $stmt->execute([$sessionId]);
        $rows = $stmt->fetchAll();

        $messages = [['role' => 'system', 'content' => $systemPrompt]];
        $pending = []; // tool_call_ids aguardando resultado

        $flushPending = static function () use (&$messages, &$pending): void {
            foreach ($pending as $callId => $toolName) {
                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => (string) $callId,
                    'content' => json_encode_utf8([
                        'ok' => false,
                        'error' => 'Execução interrompida antes desta ferramenta ser concluída.',
                    ]),
                ];
            }
            $pending = [];
        };

        foreach ($rows as $row) {
            $role = (string) $row['role'];

            if ($role === 'user') {
                $flushPending();
                $messages[] = ['role' => 'user', 'content' => (string) ($row['content'] ?? '')];
                continue;
            }

            if ($role === 'assistant') {
                $flushPending();
                $toolCalls = [];
                if ($row['tool_calls'] !== null && $row['tool_calls'] !== '') {
                    $decoded = json_decode((string) $row['tool_calls'], true);
                    if (is_array($decoded)) {
                        foreach ($decoded as $call) {
                            $id = (string) ($call['id'] ?? '');
                            $name = (string) ($call['function']['name'] ?? '');
                            $args = (string) ($call['function']['arguments'] ?? '');
                            if ($id === '' || $name === '') {
                                continue;
                            }
                            $toolCalls[] = [
                                'id' => $id,
                                'type' => 'function',
                                'function' => ['name' => $name, 'arguments' => $args],
                            ];
                        }
                    }
                }
                $content = (string) ($row['content'] ?? '');
                if ($content === '' && !$toolCalls) {
                    continue; // nada aproveitável
                }
                $message = ['role' => 'assistant', 'content' => $content];
                if ($toolCalls) {
                    $message['tool_calls'] = $toolCalls;
                    // A API oficial da DeepSeek (modo thinking) exige reasoning_content de volta nos turnos com tool calls.
                    if ($includeReasoningForTools && $row['meta']) {
                        $meta = json_decode((string) $row['meta'], true);
                        $reasoning = is_array($meta) ? (string) ($meta['reasoning'] ?? '') : '';
                        if ($reasoning !== '') {
                            $message['reasoning_content'] = $reasoning;
                        }
                    }
                    foreach ($toolCalls as $call) {
                        $pending[$call['id']] = $call['function']['name'];
                    }
                }
                $messages[] = $message;
                continue;
            }

            if ($role === 'tool') {
                $callId = (string) ($row['tool_call_id'] ?? '');
                if (array_key_exists($callId, $pending)) {
                    unset($pending[$callId]);
                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $callId,
                        'content' => (string) ($row['content'] ?? ''),
                    ];
                }
                continue;
            }
        }

        $flushPending();
        return $messages;
    }
}
