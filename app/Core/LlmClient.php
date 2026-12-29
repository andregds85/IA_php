<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Cliente para APIs compatíveis com OpenAI (/chat/completions com streaming SSE e tool calling).
 * Funciona com Pollinations, DeepSeek oficial, OpenRouter, Ollama e endpoints personalizados.
 */
final class LlmClient
{
    /**
     * Monta a URL de chat a partir da URL base configurada.
     * A API clássica da Pollinations expõe o endpoint OpenAI direto em /openai (sem /chat/completions).
     */
    private static function chatUrl(string $base): string
    {
        $base = rtrim($base, '/');
        $host = strtolower((string) parse_url($base, PHP_URL_HOST));
        if ($host === 'text.pollinations.ai') {
            if (str_ends_with($base, '/chat/completions')) {
                $base = substr($base, 0, -strlen('/chat/completions'));
            }
            return str_ends_with($base, '/openai') ? $base : $base . '/openai';
        }
        return str_ends_with($base, '/chat/completions') ? $base : $base . '/chat/completions';
    }

    /**
     * Envia o histórico e faz streaming das deltas, acumulando texto, raciocínio e tool calls.
     *
     * @param array{base_url:string, api_key:string, model:string, temperature?:?float, max_tokens?:?int} $cfg
     * @param list<array<string,mixed>> $messages
     * @param list<array<string,mixed>> $tools
     * @param callable(string):void $onText
     * @param callable(string):void $onReasoning
     * @param callable():bool $shouldCancel
     * @return array{content:string, reasoning:string, tool_calls:list<array<string,mixed>>, finish_reason:?string, usage:?array<string,int>}
     */
    public static function streamChat(
        array $cfg,
        array $messages,
        array $tools,
        callable $onText,
        callable $onReasoning,
        callable $shouldCancel
    ): array {
        $base = rtrim(trim((string) ($cfg['base_url'] ?? '')), '/');
        if ($base === '') {
            throw new RuntimeException('URL base da API não configurada. Abra as configurações e informe o provedor.');
        }
        $model = trim((string) ($cfg['model'] ?? ''));
        if ($model === '') {
            throw new RuntimeException('Modelo não configurado. Abra as configurações e informe o modelo.');
        }
        $url = self::chatUrl($base);

        $payload = [
            'model' => $model,
            'messages' => $messages,
            'stream' => true,
        ];
        if ($tools) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }
        if (isset($cfg['temperature']) && $cfg['temperature'] !== null) {
            $payload['temperature'] = (float) $cfg['temperature'];
        }
        if (!empty($cfg['max_tokens'])) {
            $payload['max_tokens'] = (int) $cfg['max_tokens'];
        }

        $headers = [
            'Content-Type: application/json',
            'Accept: text/event-stream',
            'Expect:',
        ];
        $apiKey = trim((string) ($cfg['api_key'] ?? ''));
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        $host = strtolower((string) parse_url($base, PHP_URL_HOST));
        if (str_contains($host, 'openrouter.ai')) {
            $headers[] = 'HTTP-Referer: http://localhost';
            $headers[] = 'X-Title: OpenCode PHP';
        }

        // Estado compartilhado com os callbacks do cURL.
        $buffer = '';
        $jsonBody = '';
        $rawError = '';
        $jsonMode = null;      // null = ainda não detectado; true = resposta JSON única; false = SSE
        $sawSse = false;
        $streamDone = false;
        $streamError = null;
        $aborted = false;
        $lastCancelCheck = 0.0;

        $content = '';
        $reasoning = '';
        $toolCalls = [];
        $finishReason = null;
        $usage = null;

        $processLine = static function (string $line) use (
            &$sawSse, &$streamDone, &$streamError, &$content, &$reasoning, &$toolCalls, &$finishReason, &$usage,
            $onText, $onReasoning
        ): void {
            $line = rtrim($line, "\r\n");
            if ($line === '' || $line[0] === ':') {
                return;
            }
            if (!str_starts_with($line, 'data:')) {
                return;
            }
            $data = trim(substr($line, 5));
            if ($data === '') {
                return;
            }
            if ($data === '[DONE]') {
                $streamDone = true;
                return;
            }
            $chunk = json_decode($data, true);
            if (!is_array($chunk)) {
                return;
            }
            if (isset($chunk['error'])) {
                $streamError = self::formatApiError($chunk['error']);
                return;
            }
            if (isset($chunk['usage']) && is_array($chunk['usage'])) {
                $usage = self::normalizeUsage($chunk['usage']);
            }
            $choices = $chunk['choices'] ?? null;
            if (!is_array($choices) || $choices === []) {
                return; // chunk só com usage
            }
            $sawSse = true;
            $choice = $choices[0];
            if (isset($choice['finish_reason']) && $choice['finish_reason'] !== null) {
                $finishReason = (string) $choice['finish_reason'];
            }
            $delta = $choice['delta'] ?? $choice['message'] ?? null;
            if (!is_array($delta)) {
                return;
            }

            $r = '';
            if (isset($delta['reasoning_content']) && is_string($delta['reasoning_content'])) {
                $r = $delta['reasoning_content'];
            } elseif (isset($delta['reasoning']) && is_string($delta['reasoning'])) {
                $r = $delta['reasoning'];
            }
            if ($r !== '') {
                $reasoning .= $r;
                $onReasoning($r);
            }
            if (isset($delta['content']) && is_string($delta['content']) && $delta['content'] !== '') {
                $content .= $delta['content'];
                $onText($delta['content']);
            }
            if (isset($delta['tool_calls']) && is_array($delta['tool_calls'])) {
                foreach ($delta['tool_calls'] as $tc) {
                    if (!is_array($tc)) {
                        continue;
                    }
                    $idx = (int) ($tc['index'] ?? 0);
                    if (!isset($toolCalls[$idx])) {
                        $toolCalls[$idx] = ['id' => '', 'type' => 'function', 'function' => ['name' => '', 'arguments' => '']];
                    }
                    if (!empty($tc['id'])) {
                        $toolCalls[$idx]['id'] = (string) $tc['id'];
                    }
                    $fn = $tc['function'] ?? null;
                    if (is_array($fn)) {
                        if (isset($fn['name']) && is_string($fn['name'])) {
                            $toolCalls[$idx]['function']['name'] .= $fn['name'];
                        }
                        if (array_key_exists('arguments', $fn)) {
                            $arg = $fn['arguments'];
                            if (is_array($arg)) {
                                $arg = json_encode_utf8($arg);
                            }
                            $toolCalls[$idx]['function']['arguments'] .= (string) $arg;
                        }
                    }
                }
            }
        };

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Não foi possível inicializar o cURL.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode_utf8($payload),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 180,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (
                &$buffer, &$jsonBody, &$rawError, &$jsonMode, &$sawSse, &$streamDone, &$streamError,
                &$aborted, &$lastCancelCheck, $processLine, $shouldCancel
            ): int {
                $len = strlen($chunk);
                if ($len === 0) {
                    return 0;
                }
                $now = microtime(true);
                if ($now - $lastCancelCheck > 0.15) {
                    $lastCancelCheck = $now;
                    if ($shouldCancel()) {
                        $aborted = true;
                        return 0;
                    }
                }
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if ($httpCode >= 400) {
                    $rawError .= $chunk;
                    return $len;
                }
                if ($jsonMode === null) {
                    $trim = ltrim($chunk);
                    if ($trim !== '') {
                        $jsonMode = str_starts_with($trim, '{') || str_starts_with($trim, '[');
                    }
                }
                if ($jsonMode) {
                    $jsonBody .= $chunk;
                    return $len;
                }
                $buffer .= $chunk;
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $pos);
                    $buffer = substr($buffer, $pos + 1);
                    $processLine($line);
                }
                if ($streamError !== null || $streamDone) {
                    return 0; // encerra a transferência
                }
                return $len;
            },
        ]);

        curl_exec($ch);
        $curlErrno = curl_errno($ch);
        $curlError = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($aborted) {
            throw new CancelledException('Execução cancelada pelo usuário.');
        }
        if ($streamError !== null) {
            throw new RuntimeException('Erro da API: ' . $streamError);
        }
        if ($httpCode >= 400) {
            $msg = self::extractError($rawError);
            throw new RuntimeException('Erro da API (HTTP ' . $httpCode . '): ' . $msg);
        }

        if ($jsonMode) {
            if ($jsonBody === '') {
                throw new RuntimeException('A API retornou uma resposta vazia.' . ($curlError !== '' ? ' (' . $curlError . ')' : ''));
            }
            $data = json_decode($jsonBody, true);
            if (!is_array($data)) {
                throw new RuntimeException('Resposta inválida da API: ' . str_limit($jsonBody, 300));
            }
            if (isset($data['error'])) {
                throw new RuntimeException('Erro da API: ' . self::formatApiError($data['error']));
            }
            $choice = $data['choices'][0] ?? null;
            if (!is_array($choice)) {
                throw new RuntimeException('Resposta da API sem "choices": ' . str_limit($jsonBody, 300));
            }
            $msg = $choice['message'] ?? [];
            if (!is_array($msg)) {
                $msg = [];
            }
            $c = isset($msg['content']) && is_string($msg['content']) ? $msg['content'] : '';
            if ($c !== '') {
                $content = $c;
                $onText($c);
            }
            $r = '';
            if (isset($msg['reasoning_content']) && is_string($msg['reasoning_content'])) {
                $r = $msg['reasoning_content'];
            } elseif (isset($msg['reasoning']) && is_string($msg['reasoning'])) {
                $r = $msg['reasoning'];
            }
            if ($r !== '') {
                $reasoning = $r;
                $onReasoning($r);
            }
            $toolCalls = [];
            if (isset($msg['tool_calls']) && is_array($msg['tool_calls'])) {
                foreach ($msg['tool_calls'] as $i => $tc) {
                    if (!is_array($tc)) {
                        continue;
                    }
                    $fn = is_array($tc['function'] ?? null) ? $tc['function'] : [];
                    $args = $fn['arguments'] ?? '';
                    if (is_array($args)) {
                        $args = json_encode_utf8($args);
                    }
                    $name = (string) ($fn['name'] ?? '');
                    if ($name === '') {
                        continue;
                    }
                    $toolCalls[(int) $i] = [
                        'id' => (string) ($tc['id'] ?? ''),
                        'type' => 'function',
                        'function' => ['name' => $name, 'arguments' => (string) $args],
                    ];
                }
            }
            $finishReason = isset($choice['finish_reason']) ? (string) $choice['finish_reason'] : null;
            if (isset($data['usage']) && is_array($data['usage'])) {
                $usage = self::normalizeUsage($data['usage']);
            }
        } else {
            // Processa o que restou no buffer (última linha sem \n).
            $buffer .= "\n";
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 1);
                $processLine($line);
            }
            if ($streamError !== null) {
                throw new RuntimeException('Erro da API: ' . $streamError);
            }
            $writeAbort = $curlErrno === CURLE_WRITE_ERROR && $streamDone;
            if ($curlErrno !== 0 && !$writeAbort) {
                $hint = $sawSse || $content !== '' || $toolCalls
                    ? 'A conexão caiu durante a resposta: '
                    : 'Falha na conexão com a API: ';
                throw new RuntimeException($hint . ($curlError !== '' ? $curlError : 'erro cURL ' . $curlErrno));
            }
            if (!$sawSse && $content === '' && !$toolCalls && $reasoning === '') {
                throw new RuntimeException(
                    'A API não retornou dados. Verifique a URL base, o modelo e a chave de API nas configurações.'
                );
            }
        }

        // Finaliza tool calls acumulados.
        ksort($toolCalls);
        $finalCalls = [];
        foreach ($toolCalls as $tc) {
            $name = trim((string) $tc['function']['name']);
            if ($name === '') {
                continue;
            }
            $id = $tc['id'] !== '' ? $tc['id'] : 'call_' . bin2hex(random_bytes(6));
            $finalCalls[] = [
                'id' => $id,
                'type' => 'function',
                'function' => [
                    'name' => $name,
                    'arguments' => (string) $tc['function']['arguments'],
                ],
            ];
        }

        return [
            'content' => $content,
            'reasoning' => $reasoning,
            'tool_calls' => $finalCalls,
            'finish_reason' => $finishReason,
            'usage' => $usage,
        ];
    }

    /**
     * Lista os modelos disponíveis no provedor (GET /models).
     *
     * @param array{base_url:string, api_key?:string} $cfg
     * @return list<string>
     */
    public static function listModels(array $cfg): array
    {
        $base = rtrim(trim((string) ($cfg['base_url'] ?? '')), '/');
        if ($base === '') {
            throw new RuntimeException('Informe a URL base da API.');
        }
        if (str_ends_with($base, '/chat/completions')) {
            $base = substr($base, 0, -strlen('/chat/completions'));
        }
        $baseHost = strtolower((string) parse_url($base, PHP_URL_HOST));
        if ($baseHost === 'text.pollinations.ai') {
            // Lista de modelos da Pollinations fica em /openai/models.
            if (!str_ends_with($base, '/openai')) {
                $base .= '/openai';
            }
        }
        $url = $base . '/models';
        $headers = ['Accept: application/json', 'Expect:'];
        $apiKey = trim((string) ($cfg['api_key'] ?? ''));
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        $host = strtolower((string) parse_url($base, PHP_URL_HOST));
        if (str_contains($host, 'openrouter.ai')) {
            $headers[] = 'HTTP-Referer: http://localhost';
            $headers[] = 'X-Title: OpenCode PHP';
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Não foi possível inicializar o cURL.');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPGET => true,
        ]);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $errno !== 0) {
            throw new RuntimeException('Falha ao conectar em ' . $url . ': ' . ($error !== '' ? $error : 'erro ' . $errno));
        }
        if ($httpCode >= 400) {
            throw new RuntimeException('Erro da API (HTTP ' . $httpCode . '): ' . self::extractError((string) $body));
        }
        $data = json_decode((string) $body, true);
        if (!is_array($data)) {
            throw new RuntimeException('Resposta inválida ao listar modelos: ' . str_limit((string) $body, 200));
        }
        if (isset($data['error'])) {
            throw new RuntimeException('Erro da API: ' . self::formatApiError($data['error']));
        }
        $items = $data['data'] ?? $data['models'] ?? null;
        if (!is_array($items)) {
            throw new RuntimeException('O provedor não retornou uma lista de modelos em /models.');
        }
        $isLlm7 = $baseHost === 'llm7.io' || str_ends_with($baseHost, '.llm7.io');
        $ids = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $id = $item['id'] ?? $item['name'] ?? $item['model'] ?? null;
                if (!is_string($id) || $id === '') {
                    continue;
                }
                if ($isLlm7) {
                    // Na LLM7 só a camada "turbo" (tier preenchido e diferente de "pro") é grátis sem chave.
                    $tier = isset($item['tier']) && is_string($item['tier']) ? $item['tier'] : '';
                    if ($tier === '' || strtolower($tier) === 'pro') {
                        continue;
                    }
                    // O agente sempre envia ferramentas: modelos sem suporte a tools falham com HTTP 400.
                    $caps = is_array($item['capabilities'] ?? null) ? $item['capabilities'] : [];
                    $tools = $item['tools_calling'] ?? ($caps['tools'] ?? null);
                    if ($tools === false) {
                        continue;
                    }
                }
                $ids[] = $id;
            } elseif (is_string($item) && $item !== '') {
                $ids[] = $item;
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NATURAL | SORT_FLAG_CASE);
        return $ids;
    }

    private static function normalizeUsage(array $u): array
    {
        $prompt = (int) ($u['prompt_tokens'] ?? $u['input_tokens'] ?? 0);
        $completion = (int) ($u['completion_tokens'] ?? $u['output_tokens'] ?? 0);
        $total = (int) ($u['total_tokens'] ?? ($prompt + $completion));
        $out = [
            'prompt_tokens' => $prompt,
            'completion_tokens' => $completion,
            'total_tokens' => $total,
        ];
        $cached = $u['prompt_cache_hit_tokens'] ?? $u['prompt_tokens_details']['cached_tokens'] ?? null;
        if ($cached !== null) {
            $out['cached_tokens'] = (int) $cached;
        }
        return $out;
    }

    private static function extractError(string $body): string
    {
        $body = trim($body);
        if ($body === '') {
            return 'sem detalhes';
        }
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            if (isset($decoded['error'])) {
                return self::formatApiError($decoded['error']);
            }
            if (isset($decoded['message'])) {
                return self::formatApiError($decoded['message']);
            }
            if (isset($decoded['detail'])) {
                return self::formatApiError($decoded['detail']);
            }
        }
        return str_limit($body, 400);
    }

    private static function formatApiError(mixed $error): string
    {
        if (is_string($error)) {
            return $error;
        }
        if (is_array($error)) {
            $msg = $error['message'] ?? $error['detail'] ?? null;
            if ($msg === null) {
                return json_encode_utf8($error);
            }
            $msg = is_string($msg) ? $msg : json_encode_utf8($msg);
            if (isset($error['code']) && is_scalar($error['code'])) {
                $msg .= ' [código ' . $error['code'] . ']';
            }
            return $msg;
        }
        return json_encode_utf8($error);
    }
}
