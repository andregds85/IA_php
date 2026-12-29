<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Configurações persistidas no MySQL (tabela settings) com valores padrão.
 */
final class Settings
{
    /** @var array<string,string> */
    private static array $defaults = [];
    /** @var array<string,string>|null */
    private static ?array $cache = null;

    /** @var array<string,array<string,mixed>> */
    public const PROVIDERS = [
        'pollinations' => [
            'label' => 'Pollinations (nuvem grátis, sem chave)',
            'description' => 'Nuvem pública compatível com OpenAI, sem cadastro e sem chave. Usa o modelo openai-fast (com ferramentas). Na camada anônima o provedor limita a 1 resposta a cada 45 s por rede; o agente aguarda e tenta de novo sozinho. Para uso intenso, prefira o Ollama local ou uma chave própria.',
            'base_url' => 'https://text.pollinations.ai/openai',
            'model' => 'openai-fast',
            'needs_key' => false,
        ],
        'llm7' => [
            'label' => 'LLM7 (nuvem grátis, sem chave)',
            'description' => 'API pública compatível com OpenAI, sem cadastro e sem chave. Modelos grátis com ferramentas: gemma4:31b e gpt-oss:20b (contexto grande). A cota gratuita de tokens é limitada e pode esgotar por algumas horas (HTTP 429); se acontecer, use a Pollinations ou outro provedor.',
            'base_url' => 'https://api.llm7.io/v1',
            'model' => 'gemma4:31b',
            'needs_key' => false,
        ],
        'deepseek' => [
            'label' => 'DeepSeek oficial',
            'description' => 'API oficial em api.deepseek.com. Requer chave criada em platform.deepseek.com (paga por uso).',
            'base_url' => 'https://api.deepseek.com/v1',
            'model' => 'deepseek-chat',
            'needs_key' => true,
        ],
        'openrouter' => [
            'label' => 'OpenRouter (modelos grátis)',
            'description' => 'Modelos DeepSeek com sufixo :free. Requer chave gratuita em openrouter.ai/keys. Use "Carregar modelos" para ver os modelos atuais.',
            'base_url' => 'https://openrouter.ai/api/v1',
            'model' => 'deepseek/deepseek-chat-v3.1:free',
            'needs_key' => true,
        ],
        'groq' => [
            'label' => 'Groq (grátis com chave gratuita)',
            'description' => 'Muito rápido e com camada gratuita generosa. Crie uma chave gratuita em console.groq.com/keys, cole no campo Chave de API e clique em "Carregar modelos".',
            'base_url' => 'https://api.groq.com/openai/v1',
            'model' => 'llama-3.3-70b-versatile',
            'needs_key' => true,
        ],
        'gemini' => [
            'label' => 'Google Gemini (grátis com chave gratuita)',
            'description' => 'Camada gratuita do Google AI Studio. Crie uma chave gratuita em aistudio.google.com/apikey, cole no campo Chave de API e clique em "Carregar modelos".',
            'base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai',
            'model' => 'gemini-2.5-flash',
            'needs_key' => true,
        ],
        'mistral' => [
            'label' => 'Mistral (grátis com chave gratuita)',
            'description' => 'Camada gratuita da Mistral (La Plateforme). Crie uma chave gratuita em console.mistral.ai/api-keys, cole no campo Chave de API e clique em "Carregar modelos".',
            'base_url' => 'https://api.mistral.ai/v1',
            'model' => 'mistral-small-latest',
            'needs_key' => true,
        ],
        'ollama' => [
            'label' => 'Ollama local (grátis, sem chave)',
            'description' => 'Roda na sua máquina. Instale ollama.com, execute "ollama pull deepseek-r1:7b" e deixe o Ollama aberto.',
            'base_url' => 'http://localhost:11434/v1',
            'model' => 'deepseek-r1:7b',
            'needs_key' => false,
        ],
        'custom' => [
            'label' => 'Personalizado (compatível com OpenAI)',
            'description' => 'Qualquer endpoint /chat/completions. A chave pode ficar vazia se o servidor não exigir autenticação.',
            'base_url' => '',
            'model' => '',
            'needs_key' => false,
        ],
    ];

    /**
     * Lista curada de modelos grátis exibida em Configurações → "Modelos grátis".
     * "keyless" funciona sem cadastro; "free_key" é grátis mas exige uma chave gratuita do provedor.
     * Mantida em sincronia com Settings::PROVIDERS.
     *
     * @var list<array{id:string,title:string,models:list<array<string,mixed>>}>
     */
    public const FREE_MODELS = [
        [
            'id' => 'keyless',
            'title' => 'Sem chave — nuvem grátis (funcionam agora)',
            'models' => [
                [
                    'provider' => 'pollinations',
                    'label' => 'Pollinations',
                    'base_url' => 'https://text.pollinations.ai/openai',
                    'model' => 'openai-fast',
                    'needs_key' => false,
                    'tools' => true,
                    'note' => '1 resposta a cada 45 s por rede e até 16.000 caracteres por pedido (o agente aguarda e tenta de novo; saídas grandes de ferramentas são compactadas). Apelidos: openai, gpt-oss, gpt-oss-20b, ovh-reasoning.',
                ],
                [
                    'provider' => 'llm7',
                    'label' => 'LLM7',
                    'base_url' => 'https://api.llm7.io/v1',
                    'model' => 'gemma4:31b',
                    'needs_key' => false,
                    'tools' => true,
                    'note' => 'Contexto de 256 mil tokens, aceita imagens e ferramentas. Cota gratuita de tokens limitada: se esgotar (HTTP 429), aguarde algumas horas ou escolha outro modelo.',
                ],
                [
                    'provider' => 'llm7',
                    'label' => 'LLM7',
                    'base_url' => 'https://api.llm7.io/v1',
                    'model' => 'gpt-oss:20b',
                    'needs_key' => false,
                    'tools' => true,
                    'note' => 'Contexto de 128 mil tokens e ferramentas. Cota gratuita de tokens limitada: se esgotar (HTTP 429), aguarde algumas horas ou escolha outro modelo.',
                ],
            ],
        ],
        [
            'id' => 'free_key',
            'title' => 'Grátis com chave gratuita (cadastro grátis no provedor, sem cartão)',
            'models' => [
                [
                    'provider' => 'groq',
                    'label' => 'Groq',
                    'base_url' => 'https://api.groq.com/openai/v1',
                    'model' => 'llama-3.3-70b-versatile',
                    'needs_key' => true,
                    'key_url' => 'https://console.groq.com/keys',
                    'tools' => true,
                    'note' => 'Respostas muito rápidas e camada gratuita generosa. Cole a chave e use "Carregar modelos" para ver os modelos atuais.',
                ],
                [
                    'provider' => 'gemini',
                    'label' => 'Google Gemini',
                    'base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai',
                    'model' => 'gemini-2.5-flash',
                    'needs_key' => true,
                    'key_url' => 'https://aistudio.google.com/apikey',
                    'tools' => true,
                    'note' => 'Camada gratuita do Google AI Studio. Cole a chave e use "Carregar modelos" para ver os modelos atuais.',
                ],
                [
                    'provider' => 'mistral',
                    'label' => 'Mistral',
                    'base_url' => 'https://api.mistral.ai/v1',
                    'model' => 'mistral-small-latest',
                    'needs_key' => true,
                    'key_url' => 'https://console.mistral.ai/api-keys',
                    'tools' => true,
                    'note' => 'Camada gratuita da Mistral. Cole a chave e use "Carregar modelos" para ver os modelos atuais.',
                ],
                [
                    'provider' => 'openrouter',
                    'label' => 'OpenRouter',
                    'base_url' => 'https://openrouter.ai/api/v1',
                    'model' => 'deepseek/deepseek-chat-v3.1:free',
                    'needs_key' => true,
                    'key_url' => 'https://openrouter.ai/keys',
                    'tools' => true,
                    'note' => 'Modelos com sufixo :free (inclui DeepSeek). Os nomes mudam com frequência; use "Carregar modelos" para ver os atuais.',
                ],
            ],
        ],
        [
            'id' => 'local',
            'title' => 'Local (sem chave — precisa instalar o Ollama na sua máquina)',
            'models' => [
                [
                    'provider' => 'ollama',
                    'label' => 'Ollama local',
                    'base_url' => 'http://localhost:11434/v1',
                    'model' => 'deepseek-r1:7b',
                    'needs_key' => false,
                    'tools' => true,
                    'note' => 'Sem limites de nuvem, mas exige instalar o Ollama (ollama.com) e baixar o modelo. Se o Ollama não estiver aberto, a conexão em localhost:11434 falha.',
                ],
            ],
        ],
    ];

    public static function boot(array $config): void
    {
        $workspaceRoot = normalize_path((string) ($config['workspace_root'] ?? dirname(APP_ROOT)));
        $realRoot = realpath($workspaceRoot);
        if ($realRoot !== false) {
            $workspaceRoot = normalize_path($realRoot);
        }

        self::$defaults = [
            'provider' => 'pollinations',
            'base_url' => 'https://text.pollinations.ai/openai',
            'api_key' => '',
            'model' => 'openai-fast',
            'temperature' => '0.2',
            'max_tokens' => '',
            'max_steps' => '20',
            'allow_commands' => '1',
            'command_timeout' => '60',
            'blocked_commands' => "format ,shutdown,diskpart,bcdedit,reg delete,del /s,del /q,rd /s,rmdir /s,rm -rf /,mkfs,dd if=,:(){",
            'workspace_root' => $workspaceRoot,
            'workspace' => normalize_path(APP_ROOT),
            'php_bin' => (string) ($config['php_bin'] ?? ''),
            'system_prompt_extra' => '',
        ];
        self::$cache = null;
    }

    /** @return array<string,string> */
    public static function all(bool $fresh = false): array
    {
        if (self::$cache !== null && !$fresh) {
            return self::$cache;
        }
        $values = self::$defaults;
        try {
            $rows = Database::pdo()->query('SELECT k, v FROM settings')->fetchAll();
            foreach ($rows as $row) {
                if (array_key_exists((string) $row['k'], $values)) {
                    $values[(string) $row['k']] = (string) $row['v'];
                }
            }
        } catch (\Throwable $e) {
            // Sem banco ainda (ex.: antes de instalar) usa apenas os padrões.
            if (!($e instanceof \PDOException)) {
                throw $e;
            }
        }
        self::$cache = $values;
        return $values;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $all = self::all();
        return $all[$key] ?? $default;
    }

    /** @param array<string,string> $pairs */
    public static function setMany(array $pairs): void
    {
        if (!$pairs) {
            return;
        }
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO settings (k, v, updated_at) VALUES (:k, :v, :t)
             ON DUPLICATE KEY UPDATE v = VALUES(v), updated_at = VALUES(updated_at)'
        );
        $now = now_dt();
        foreach ($pairs as $k => $v) {
            $stmt->execute([':k' => $k, ':v' => (string) $v, ':t' => $now]);
        }
        self::$cache = null;
    }

    /** Configuração exposta com segurança para a interface (sem a chave). */
    public static function publicAll(): array
    {
        $all = self::all();
        $key = $all['api_key'];
        unset($all['api_key']);
        $all['api_key_set'] = $key !== '';
        $all['api_key_hint'] = $key !== '' ? '…' . substr($key, -4) : '';
        return $all;
    }

    /**
     * Valida e grava os campos editáveis. Lança InvalidArgumentException com mensagem amigável.
     *
     * @param array<string,mixed> $input
     */
    public static function updateFromInput(array $input): void
    {
        $current = self::all(true);
        $out = [];

        $provider = (string) ($input['provider'] ?? $current['provider']);
        if (!isset(self::PROVIDERS[$provider])) {
            throw new \InvalidArgumentException('Provedor inválido.');
        }
        $out['provider'] = $provider;

        $baseUrl = trim((string) ($input['base_url'] ?? $current['base_url']));
        $baseUrl = rtrim($baseUrl, '/');
        if ($baseUrl === '' || !filter_var($baseUrl, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('URL base inválida. Exemplo: https://api.deepseek.com/v1');
        }
        $scheme = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('A URL base deve começar com http:// ou https://.');
        }
        $out['base_url'] = $baseUrl;

        $model = trim((string) ($input['model'] ?? $current['model']));
        if ($model === '' || mb_strlen($model) > 150) {
            throw new \InvalidArgumentException('Informe um modelo (ex.: deepseek-chat).');
        }
        $out['model'] = $model;

        $temperature = trim((string) ($input['temperature'] ?? $current['temperature']));
        if ($temperature !== '') {
            if (!is_numeric($temperature) || (float) $temperature < 0 || (float) $temperature > 2) {
                throw new \InvalidArgumentException('Temperatura deve estar entre 0 e 2.');
            }
            $temperature = (string) (float) $temperature;
        }
        $out['temperature'] = $temperature;

        $maxTokens = trim((string) ($input['max_tokens'] ?? $current['max_tokens']));
        if ($maxTokens !== '') {
            if (!ctype_digit($maxTokens) || (int) $maxTokens < 1 || (int) $maxTokens > 131072) {
                throw new \InvalidArgumentException('Máximo de tokens deve ser vazio (automático) ou um inteiro positivo.');
            }
        }
        $out['max_tokens'] = $maxTokens;

        $maxSteps = (int) ($input['max_steps'] ?? $current['max_steps']);
        if ($maxSteps < 1 || $maxSteps > 50) {
            throw new \InvalidArgumentException('Máximo de passos deve estar entre 1 e 50.');
        }
        $out['max_steps'] = (string) $maxSteps;

        $out['allow_commands'] = !empty($input['allow_commands']) ? '1' : '0';

        $timeout = (int) ($input['command_timeout'] ?? $current['command_timeout']);
        if ($timeout < 5 || $timeout > 300) {
            throw new \InvalidArgumentException('Timeout de comandos deve estar entre 5 e 300 segundos.');
        }
        $out['command_timeout'] = (string) $timeout;

        $blocked = (string) ($input['blocked_commands'] ?? $current['blocked_commands']);
        $blocked = trim(str_replace(["\r\n", "\r"], "\n", $blocked));
        $out['blocked_commands'] = mb_substr($blocked, 0, 4000);

        // Workspace root
        $rootInput = normalize_path((string) ($input['workspace_root'] ?? $current['workspace_root']));
        if ($rootInput === '' || !is_dir($rootInput)) {
            throw new \InvalidArgumentException('A pasta raiz de workspaces não existe: ' . $rootInput);
        }
        $realRoot = realpath($rootInput);
        if ($realRoot === false) {
            throw new \InvalidArgumentException('Não foi possível resolver a pasta raiz de workspaces.');
        }
        $root = normalize_path($realRoot);
        $out['workspace_root'] = $root;

        // Workspace padrão (precisa estar dentro da raiz)
        $wsInput = normalize_path((string) ($input['workspace'] ?? $current['workspace']));
        if ($wsInput === '' || !is_dir($wsInput)) {
            throw new \InvalidArgumentException('A pasta de trabalho padrão não existe: ' . $wsInput);
        }
        $realWs = realpath($wsInput);
        if ($realWs === false || path_relative_to(normalize_path($realWs), $root) === null) {
            throw new \InvalidArgumentException('A pasta de trabalho padrão precisa estar dentro da raiz de workspaces (' . $root . ').');
        }
        $out['workspace'] = normalize_path($realWs);

        $phpBin = trim((string) ($input['php_bin'] ?? $current['php_bin']));
        if ($phpBin !== '' && !is_file($phpBin)) {
            throw new \InvalidArgumentException('O binário do PHP informado não existe: ' . $phpBin);
        }
        $out['php_bin'] = $phpBin;

        $extra = trim((string) ($input['system_prompt_extra'] ?? $current['system_prompt_extra']));
        $out['system_prompt_extra'] = mb_substr($extra, 0, 8000);

        // Chave de API: só altera se enviada; permite limpar explicitamente.
        if (!empty($input['clear_api_key'])) {
            $out['api_key'] = '';
        } elseif (isset($input['api_key']) && trim((string) $input['api_key']) !== '') {
            $out['api_key'] = trim((string) $input['api_key']);
        }

        self::setMany($out);
    }

    /** Configuração usada pelo cliente LLM. */
    public static function llmConfig(): array
    {
        $all = self::all();
        $maxTokens = trim($all['max_tokens']);
        $temperature = trim($all['temperature']);
        return [
            'provider' => $all['provider'],
            'base_url' => $all['base_url'],
            'api_key' => $all['api_key'],
            'model' => $all['model'],
            'temperature' => $temperature === '' ? null : (float) $temperature,
            'max_tokens' => $maxTokens === '' ? null : (int) $maxTokens,
            'max_steps' => max(1, (int) $all['max_steps']),
        ];
    }

    /** true quando falamos com a API oficial da DeepSeek (que exige reasoning_content em tool calls). */
    public static function isOfficialDeepSeek(?array $llm = null): bool
    {
        $llm ??= self::llmConfig();
        $host = strtolower((string) parse_url((string) $llm['base_url'], PHP_URL_HOST));
        return $host === 'api.deepseek.com' || str_ends_with($host, '.deepseek.com');
    }
}
