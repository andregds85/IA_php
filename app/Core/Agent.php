<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;
use Throwable;

/**
 * Loop do agente: chama a API em nuvem, executa ferramentas e grava mensagens/eventos.
 * Roda em um processo PHP CLI separado (bin/agent.php <runId>).
 */
final class Agent
{
    public function __construct(private string $runId)
    {
    }

    public function run(): int
    {
        $run = RunStore::find($this->runId);
        if (!$run) {
            return 1;
        }
        // Se foi cancelado enquanto estava na fila, markRunning retorna false e nada é feito.
        if (!RunStore::markRunning($this->runId)) {
            return 0;
        }

        $events = new EventLog($this->runId);

        try {
            $session = SessionStore::find($run['session_id']);
            if (!$session) {
                throw new RuntimeException('Sessão não encontrada.');
            }

            $settings = Settings::all(true);
            $llm = Settings::llmConfig();
            $providerInfo = Settings::PROVIDERS[$llm['provider']] ?? null;
            if ($providerInfo && !empty($providerInfo['needs_key']) && $llm['api_key'] === '') {
                throw new RuntimeException(
                    'Nenhuma chave de API configurada para "' . $providerInfo['label'] . '". Abra as Configurações (ícone de engrenagem) → "Modelos grátis": escolha um modelo sem chave (Pollinations ou LLM7) ou cole uma chave gratuita (Groq, Google Gemini, Mistral, OpenRouter) e salve.'
                );
            }

            $ws = new Workspace($session['workspace']);
            $registry = new ToolRegistry($settings);
            $tools = $registry->definitions();
            $systemPrompt = self::systemPrompt($session, $ws, $settings);
            $history = MessageStore::apiHistory($session['id'], $systemPrompt, Settings::isOfficialDeepSeek($llm));
            $maxSteps = max(1, (int) $settings['max_steps']);
            $completed = false;
            $startedAll = microtime(true);

            for ($step = 1; $step <= $maxSteps; $step++) {
                if (RunStore::isCancelRequested($this->runId)) {
                    throw new CancelledException('Execução cancelada pelo usuário.');
                }

                $events->emit('assistant_start', ['step' => $step]);

                // Agrupa deltas em lotes curtos para reduzir acessos a disco/eventos.
                $pendingText = '';
                $pendingReason = '';
                $lastFlush = microtime(true);
                $flush = static function (bool $force = false) use (
                    &$pendingText,
                    &$pendingReason,
                    &$lastFlush,
                    $events,
                    $step
                ): void {
                    $now = microtime(true);
                    $size = strlen($pendingText) + strlen($pendingReason);
                    if (!$force && ($now - $lastFlush) < 0.06 && $size < 320) {
                        return;
                    }
                    if ($pendingReason !== '') {
                        $events->emit('reasoning_delta', ['step' => $step, 'text' => $pendingReason]);
                        $pendingReason = '';
                    }
                    if ($pendingText !== '') {
                        $events->emit('text_delta', ['step' => $step, 'text' => $pendingText]);
                        $pendingText = '';
                    }
                    $lastFlush = $now;
                };

                $startedAt = microtime(true);
                $attempt = 0;
                while (true) {
                    $attempt++;
                    $emitted = false;
                    $pendingText = '';
                    $pendingReason = '';
                    $lastFlush = microtime(true);
                    try {
                        $res = LlmClient::streamChat(
                            $llm,
                            self::fitHistoryForProvider($history, $tools, $llm),
                            $tools,
                            static function (string $delta) use (&$pendingText, &$emitted, $flush): void {
                                $emitted = true;
                                $pendingText .= $delta;
                                $flush();
                            },
                            static function (string $delta) use (&$pendingReason, &$emitted, $flush): void {
                                $emitted = true;
                                $pendingReason .= $delta;
                                $flush();
                            },
                            fn (): bool => RunStore::isCancelRequested($this->runId)
                        );
                        break;
                    } catch (RuntimeException $e) {
                        // Provedores gratuitos (ex.: Pollinations sem chave) limitam requisições,
                        // devolvendo 402/429/503 com "Retry after Ns". Se nada foi emitido ainda,
                        // espera o tempo pedido (cancelável) e tenta de novo.
                        $wait = ($attempt < 3 && !$emitted) ? self::rateLimitDelay($e->getMessage()) : null;
                        if ($wait === null) {
                            $quota = self::quotaErrorMessage($e->getMessage());
                            throw $quota !== null ? new RuntimeException($quota) : $e;
                        }
                        app_log("Limite do provedor (tentativa {$attempt}); aguardando {$wait}s", ['run' => $this->runId]);
                        $events->emit('status', [
                            'message' => 'Limite do provedor gratuito: aguardando ' . $wait . ' s para tentar de novo…',
                        ]);
                        self::sleepCancellable($wait, fn (): bool => RunStore::isCancelRequested($this->runId));
                    }
                }
                $flush(true);
                $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

                $toolCalls = $res['tool_calls'];
                $meta = [
                    'reasoning' => $res['reasoning'],
                    'usage' => $res['usage'],
                    'finish_reason' => $res['finish_reason'],
                    'model' => $llm['model'],
                    'duration_ms' => $durationMs,
                ];

                if (!$toolCalls) {
                    $content = $res['content'];
                    if (trim($content) === '' && trim($res['reasoning']) === '') {
                        throw new RuntimeException('A API retornou uma resposta vazia. Tente novamente.');
                    }
                    $message = MessageStore::add($session['id'], $this->runId, 'assistant', $content, ['meta' => $meta]);
                    $events->emit('assistant_end', [
                        'step' => $step,
                        'message_id' => $message['id'],
                        'has_tool_calls' => false,
                        'usage' => $res['usage'],
                        'finish_reason' => $res['finish_reason'],
                        'duration_ms' => $durationMs,
                    ]);
                    $events->emit('done', [
                        'steps' => $step,
                        'usage' => $res['usage'],
                        'duration_ms' => (int) round((microtime(true) - $startedAll) * 1000),
                    ]);
                    RunStore::finish($this->runId, 'done');
                    $completed = true;
                    break;
                }

                // Turno do assistente com chamadas de ferramenta.
                $assistantContent = $res['content'] !== '' ? $res['content'] : null;
                $message = MessageStore::add($session['id'], $this->runId, 'assistant', $assistantContent, [
                    'tool_calls' => $toolCalls,
                    'meta' => $meta,
                ]);
                $events->emit('assistant_end', [
                    'step' => $step,
                    'message_id' => $message['id'],
                    'has_tool_calls' => true,
                    'tool_calls' => array_map(static fn (array $tc): array => [
                        'id' => $tc['id'],
                        'name' => $tc['function']['name'],
                    ], $toolCalls),
                    'usage' => $res['usage'],
                    'finish_reason' => $res['finish_reason'],
                    'duration_ms' => $durationMs,
                ]);

                $apiAssistant = [
                    'role' => 'assistant',
                    'content' => $res['content'],
                    'tool_calls' => array_map(static fn (array $tc): array => [
                        'id' => $tc['id'],
                        'type' => 'function',
                        'function' => [
                            'name' => $tc['function']['name'],
                            'arguments' => $tc['function']['arguments'],
                        ],
                    ], $toolCalls),
                ];
                if (Settings::isOfficialDeepSeek($llm) && $res['reasoning'] !== '') {
                    // Exigido pela DeepSeek em turnos de tool call no modo thinking.
                    $apiAssistant['reasoning_content'] = $res['reasoning'];
                }
                $history[] = $apiAssistant;

                foreach ($toolCalls as $tc) {
                    $callId = (string) $tc['id'];
                    $name = (string) $tc['function']['name'];
                    $rawArgs = (string) $tc['function']['arguments'];

                    $args = [];
                    $argsError = null;
                    if (trim($rawArgs) !== '') {
                        $decoded = json_decode($rawArgs, true);
                        if (is_array($decoded)) {
                            $args = $decoded;
                        } else {
                            $argsError = 'Argumentos JSON inválidos enviados pelo modelo: ' . json_last_error_msg();
                        }
                    }

                    $events->emit('tool_start', [
                        'step' => $step,
                        'tool_call_id' => $callId,
                        'name' => $name,
                        'args' => ToolRegistry::truncateForDisplay($args, 1500),
                        'summary' => ToolRegistry::summarizeArgs($name, $args),
                    ]);

                    $toolStarted = microtime(true);
                    if ($argsError !== null) {
                        $result = ['ok' => false, 'error' => $argsError];
                    } elseif (RunStore::isCancelRequested($this->runId)) {
                        $result = ['ok' => false, 'error' => 'Execução cancelada pelo usuário antes desta ferramenta.'];
                    } else {
                        $result = $registry->execute($name, $args, $ws);
                        if (!array_key_exists('ok', $result)) {
                            $result['ok'] = true;
                        }
                    }
                    $toolMs = (int) round((microtime(true) - $toolStarted) * 1000);

                    $resultJson = json_encode_utf8($result);
                    if (strlen($resultJson) > 60000) {
                        $resultJson = json_encode_utf8(ToolRegistry::truncateForDisplay($result, 12000));
                    }

                    // Persiste o resultado antes de emitir o evento (a interface usa isso para retomar execuções).
                    MessageStore::add($session['id'], $this->runId, 'tool', $resultJson, [
                        'tool_call_id' => $callId,
                        'tool_name' => $name,
                        'meta' => [
                            'ok' => (bool) ($result['ok'] ?? false),
                            'duration_ms' => $toolMs,
                            'args' => ToolRegistry::truncateForDisplay($args, 600),
                        ],
                    ]);
                    $events->emit('tool_end', [
                        'step' => $step,
                        'tool_call_id' => $callId,
                        'name' => $name,
                        'ok' => (bool) ($result['ok'] ?? false),
                        'duration_ms' => $toolMs,
                        'result' => ToolRegistry::truncateForDisplay($result, 5000),
                    ]);
                    $history[] = ['role' => 'tool', 'tool_call_id' => $callId, 'content' => $resultJson];
                }

                if (RunStore::isCancelRequested($this->runId)) {
                    throw new CancelledException('Execução cancelada pelo usuário.');
                }
            }

            if (!$completed) {
                throw new RuntimeException(
                    'Limite de ' . $maxSteps . ' passos atingido sem uma resposta final. '
                    . 'Aumente "Máximo de passos" nas configurações ou envie "continue" para prosseguir.'
                );
            }
        } catch (CancelledException $e) {
            // Emite o evento antes de marcar o status final: quando a interface vir
            // status "cancelled"/"error", o evento correspondente já estará no log.
            $events->emit('cancelled', ['message' => 'Execução cancelada pelo usuário.']);
            RunStore::finish($this->runId, 'cancelled', $e->getMessage());
        } catch (Throwable $e) {
            app_log('Erro na execução ' . $this->runId, ['message' => $e->getMessage()]);
            $events->emit('error', ['message' => $e->getMessage()]);
            RunStore::finish($this->runId, 'error', $e->getMessage());
        }

        return 0;
    }

    /**
     * Interpreta erros temporários/limite de uso devolvidos por provedores gratuitos
     * (HTTP 402 FREE_LIMIT, 429 ou 503). Retorna quantos segundos esperar antes de
     * tentar de novo, ou null quando não vale a pena repetir.
     */
    private static function rateLimitDelay(string $message): ?int
    {
        $isFreeLimit = preg_match('/\bHTTP\s+402\b/i', $message) === 1
            && preg_match('/FREE_LIMIT|free limit|limit reached|limite/i', $message) === 1;
        $is429 = preg_match('/\bHTTP\s+429\b/i', $message) === 1;
        $is503 = preg_match('/\bHTTP\s+503\b/i', $message) === 1;
        if (!$isFreeLimit && !$is429 && !$is503) {
            return null;
        }
        $seconds = 0;
        if (preg_match('/\bretry\s+after\s+(\d+)\s*s/i', $message, $m) === 1) {
            $seconds = (int) $m[1];
        } elseif (preg_match('/\bretry\s+in\s+(\d+)\s*s/i', $message, $m) === 1) {
            $seconds = (int) $m[1];
        }
        if ($seconds <= 0) {
            $seconds = $isFreeLimit ? 45 : ($is429 ? 15 : 10);
        }
        if ($seconds > 90) {
            return null; // espera longa demais: mostra o erro para o usuário decidir
        }
        return max(1, $seconds + 1);
    }

    /** Mensagem amigável quando a cota gratuita do provedor acabou (ex.: LLM7 "free token allowance"). */
    private static function quotaErrorMessage(string $message): ?string
    {
        if (preg_match('/free token allowance|quota_exceeded|insufficient_quota|exceeded your current quota/i', $message) !== 1) {
            return null;
        }
        $when = '';
        if (preg_match('/retry in (\d+)\s*seconds?/i', $message, $m) === 1) {
            $secs = (int) $m[1];
            if ($secs >= 3600) {
                $when = ' Volta em cerca de ' . (int) round($secs / 3600) . ' h.';
            } elseif ($secs >= 60) {
                $when = ' Volta em cerca de ' . (int) ceil($secs / 60) . ' min.';
            } else {
                $when = ' Volta em ' . $secs . ' s.';
            }
        }
        $clean = trim((string) preg_replace('/\s+/', ' ', $message));
        return 'A cota gratuita do provedor esgotou (' . str_limit($clean, 180) . ').' . $when
            . ' Abra Configurações → "Modelos grátis" e escolha outro modelo (ex.: Pollinations · openai-fast) ou use uma chave própria.';
    }

    /**
     * Provedores com limite pequeno de contexto (Pollinations Classic: 16.000 caracteres
     * somando mensagens + ferramentas) recebem uma cópia compactada do histórico:
     * saídas grandes de ferramentas são encurtadas e turnos antigos são omitidos.
     *
     * @param list<array<string,mixed>> $history
     * @param list<array<string,mixed>> $tools
     * @param array<string,mixed> $llm
     * @return list<array<string,mixed>>
     */
    private static function fitHistoryForProvider(array $history, array $tools, array $llm): array
    {
        $host = strtolower((string) parse_url((string) ($llm['base_url'] ?? ''), PHP_URL_HOST));
        if ($host !== 'text.pollinations.ai') {
            return $history;
        }
        // Margem de segurança sobre os 16.000 caracteres do Classic API.
        $fitted = self::compactHistory($history, $tools, 15000);
        if (count($fitted) !== count($history)) {
            app_log('Histórico compactado para caber no limite do provedor', [
                'messages_before' => count($history),
                'messages_after' => count($fitted),
            ]);
        }
        return $fitted;
    }

    /**
     * Encurta o histórico para caber em $limit caracteres (JSON de mensagens + ferramentas).
     * Mantém o prompt de sistema, a mensagem atual do usuário e os turnos mais recentes,
     * sempre com pares assistant(tool_calls)/tool completos.
     *
     * @param list<array<string,mixed>> $history
     * @param list<array<string,mixed>> $tools
     * @return list<array<string,mixed>>
     */
    private static function compactHistory(array $history, array $tools, int $limit): array
    {
        $system = [];
        $rest = [];
        foreach ($history as $msg) {
            if (($msg['role'] ?? '') === 'system') {
                $system[] = $msg;
            } else {
                $rest[] = $msg;
            }
        }
        if (!$rest) {
            return $history;
        }
        $size = static fn (array $msg): int => strlen((string) json_encode_utf8($msg)) + 1;
        $toolsLen = strlen((string) json_encode_utf8($tools));
        $available = max(1200, $limit - $toolsLen - 600);
        $baseSize = strlen((string) json_encode_utf8($system));
        $budget = $available - $baseSize;

        // Unidades conversacionais: cada uma começa em uma mensagem "user".
        $groupUnits = static function (array $messages): array {
            $units = [];
            $cur = [];
            foreach ($messages as $m) {
                if (($m['role'] ?? '') === 'user' && $cur) {
                    $units[] = $cur;
                    $cur = [];
                }
                $cur[] = $m;
            }
            if ($cur) {
                $units[] = $cur;
            }
            return $units;
        };
        // Separa a unidade em mensagem "user" (cabeça) + rodadas assistant(...)/tool(...).
        $splitUnit = static function (array $unit): array {
            $head = null;
            $rounds = [];
            foreach ($unit as $m) {
                $role = (string) ($m['role'] ?? '');
                if ($role === 'user' && $head === null && !$rounds) {
                    $head = $m;
                } elseif ($role === 'assistant' || !$rounds) {
                    $rounds[] = [$m];
                } else {
                    $rounds[count($rounds) - 1][] = $m;
                }
            }
            return [$head, $rounds];
        };
        $flattenRounds = static function (array $rounds): array {
            $out = [];
            foreach ($rounds as $round) {
                foreach ($round as $m) {
                    $out[] = $m;
                }
            }
            return $out;
        };

        $rawUnits = $groupUnits($rest);
        $lastIdx = count($rawUnits) - 1;

        foreach ([2400, 1600, 1100, 700, 400, 240] as $cap) {
            $units = [];
            foreach ($rawUnits as $unit) {
                $units[] = array_map(static fn (array $m): array => self::shrinkMessageForModel($m, $cap), $unit);
            }
            [$head, $rounds] = $splitUnit($units[$lastIdx]);
            $headList = $head !== null ? [$head] : [];
            $sizeOf = static function (array $msgs) use ($size): int {
                $total = 0;
                foreach ($msgs as $m) {
                    $total += $size($m);
                }
                return $total;
            };

            $keep = $rounds;
            $newestSize = $sizeOf($headList) + $sizeOf($flattenRounds($keep));
            if ($newestSize > $budget) {
                // Descarta as rodadas mais antigas da mensagem atual (mantém os pares completos).
                $keep = [];
                for ($i = count($rounds) - 1; $i >= 0; $i--) {
                    $candidate = array_merge([$rounds[$i]], $keep);
                    $candSize = $sizeOf($headList) + $sizeOf($flattenRounds($candidate));
                    if ($candSize > $budget) {
                        break;
                    }
                    $keep = $candidate;
                }
                $newestSize = $sizeOf($headList) + $sizeOf($flattenRounds($keep));
            }
            if ($newestSize > $budget && $head !== null) {
                // A própria mensagem do usuário não coube: encurta o texto e tenta de novo.
                $maxHead = max(200, $budget - 140);
                if (strlen((string) ($head['content'] ?? '')) > $maxHead) {
                    $head['content'] = mb_strcut((string) $head['content'], 0, $maxHead, 'UTF-8') . '… [mensagem encurtada]';
                }
                $headList = [$head];
                $newestSize = $sizeOf($headList) + $sizeOf($flattenRounds($keep));
            }
            if ($newestSize > $budget) {
                continue; // tenta um corte menor (ou a mensagem atual é grande demais)
            }

            $included = []; // unidades antigas incluídas, da mais recente para a mais antiga
            $used = $newestSize;
            for ($i = $lastIdx - 1; $i >= 0; $i--) {
                $unitSize = $sizeOf($units[$i]);
                if ($used + $unitSize > $budget) {
                    break;
                }
                $included[] = $units[$i];
                $used += $unitSize;
            }
            $included = array_reverse($included);
            $out = $system;
            foreach ($included as $unit) {
                foreach ($unit as $m) {
                    $out[] = $m;
                }
            }
            foreach ($headList as $m) {
                $out[] = $m;
            }
            foreach ($flattenRounds($keep) as $m) {
                $out[] = $m;
            }
            return $out;
        }

        // Último recurso: só o prompt de sistema e o último texto do usuário (encurtado).
        $lastUser = null;
        for ($i = count($rest) - 1; $i >= 0; $i--) {
            if (($rest[$i]['role'] ?? '') === 'user') {
                $lastUser = $rest[$i];
                break;
            }
        }
        if ($lastUser === null) {
            $lastUser = $rest[count($rest) - 1];
        }
        $maxText = max(200, $budget - 200);
        $lastUser['content'] = mb_strcut((string) ($lastUser['content'] ?? ''), 0, $maxText, 'UTF-8') . '… [mensagem encurtada]';
        return array_merge($system, [$lastUser]);
    }

    /** @param array<string,mixed> $m */
    private static function shrinkMessageForModel(array $m, int $cap): array
    {
        if (!isset($m['content']) || !is_string($m['content'])) {
            return $m;
        }
        $role = (string) ($m['role'] ?? '');
        if ($role === 'tool') {
            $m['content'] = self::shrinkTextForModel($m['content'], $cap, true);
        } elseif ($role === 'assistant' && strlen($m['content']) > $cap * 2) {
            $m['content'] = self::shrinkTextForModel($m['content'], $cap * 2, false);
        } elseif ($role === 'user' && strlen($m['content']) > $cap * 4) {
            $m['content'] = self::shrinkTextForModel($m['content'], $cap * 4, false);
        }
        return $m;
    }

    /** Encurta um texto/JSON de ferramenta preservando JSON válido quando possível. */
    private static function shrinkTextForModel(string $text, int $max, bool $toolResult): string
    {
        if (strlen($text) <= $max) {
            return $text;
        }
        if ($toolResult) {
            $decoded = json_decode($text, true);
            if (is_array($decoded)) {
                $perString = max(80, (int) floor($max / 3));
                for ($i = 0; $i < 12; $i++) {
                    $copy = self::truncateStringsDeep($decoded, $perString);
                    $copy['truncated_for_model'] = true;
                    $copy['truncated_note'] = 'Saída encurtada para caber no limite do provedor gratuito. Peça um trecho menor (ex.: read_file com from/to) se precisar do restante.';
                    $encoded = (string) json_encode_utf8($copy);
                    if (strlen($encoded) <= $max) {
                        return $encoded;
                    }
                    $perString = (int) floor($perString * 0.6);
                    if ($perString < 40) {
                        break;
                    }
                }
            }
        }
        $cut = mb_strcut($text, 0, max(0, $max - 70), 'UTF-8');
        return $cut . "\n… [encurtado para caber no limite do provedor]";
    }

    private static function truncateStringsDeep(mixed $value, int $maxString): mixed
    {
        if (is_string($value)) {
            if (strlen($value) <= $maxString) {
                return $value;
            }
            return mb_strcut($value, 0, $maxString, 'UTF-8') . '… [encurtado]';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::truncateStringsDeep($v, $maxString);
            }
            return $out;
        }
        return $value;
    }

    /** Dorme em fatias curtas verificando cancelamento (não segura o processo para sempre). */
    private static function sleepCancellable(int $seconds, callable $shouldCancel): void
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            if ($shouldCancel()) {
                throw new CancelledException('Execução cancelada pelo usuário.');
            }
            usleep(150000);
        }
        if ($shouldCancel()) {
            throw new CancelledException('Execução cancelada pelo usuário.');
        }
    }

    /** @param array<string,string> $settings */
    public static function systemPrompt(array $session, Workspace $ws, array $settings): string
    {
        $os = PHP_OS_FAMILY === 'Windows' ? 'Windows' : PHP_OS_FAMILY;
        $shell = PHP_OS_FAMILY === 'Windows'
            ? 'cmd.exe (ex.: dir, type, php -l arquivo.php, php script.php)'
            : '/bin/sh';
        $date = date('Y-m-d H:i');
        $workspace = $ws->root();

        $prompt = <<<TXT
Você é o OpenCode PHP, um agente de programação autônomo que roda localmente dentro de um projeto e ajuda o usuário a entender, criar e modificar código.

## Ambiente
- Sistema operacional: {$os}
- Shell usado por run_command: {$shell}
- Workspace (pasta de trabalho da sessão): {$workspace}
- Data/hora: {$date}

## Ferramentas
Você tem ferramentas para listar arquivos (list_files), ler arquivos (read_file), procurar texto (search_text), criar/sobrescrever arquivos (write_file), editar trechos exatos (edit_file) e executar comandos (run_command). Todos os caminhos são relativos ao workspace.

## Como trabalhar
- Responda sempre no idioma do usuário (normalmente português do Brasil), de forma direta e útil.
- Perguntas de conhecimento geral (que não envolvem os arquivos ou comandos deste projeto) devem ser respondidas direto, sem usar ferramentas.
- Em tarefas do projeto, investigue antes de responder: use list_files, search_text e read_file para conhecer o código real; nunca invente o conteúdo de arquivos.
- Em arquivos grandes, leia em trechos (search_text ou read_file com from/to) para não estourar o limite de contexto de provedores gratuitos.
- Antes de usar edit_file, leia o arquivo e copie old_string exatamente como está (sem os números de linha exibidos pelo read_file).
- Use edit_file para alterações pontuais e write_file para arquivos novos ou reescritas completas.
- Depois de alterar código, valide quando possível com run_command (ex.: php -l arquivo.php, testes ou executando o script).
- Se um comando falhar, leia a saída, corrija e tente de novo; não repita o mesmo comando sem mudanças.
- Não execute comandos destrutivos, não apague dados sem necessidade e não tente acessar caminhos fora do workspace.
- Você pode fazer várias chamadas de ferramenta em sequência; só entregue a resposta final quando a tarefa estiver concluída.
- Na resposta final, use Markdown e resuma em poucas linhas o que foi feito, os arquivos alterados e o resultado das validações.
- Se faltar alguma informação essencial (ex.: chave de API, requisito ambíguo), pergunte ao usuário em vez de supor.
TXT;

        $extra = trim((string) ($settings['system_prompt_extra'] ?? ''));
        if ($extra !== '') {
            $prompt .= "\n\n## Instruções adicionais do usuário\n" . $extra;
        }
        return $prompt;
    }
}
