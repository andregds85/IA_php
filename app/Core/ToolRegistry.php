<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Ferramentas do agente (formato function calling da OpenAI).
 * Todas operam dentro do Workspace da sessão.
 */
final class ToolRegistry
{
    private const SKIP_DIRS = [
        '.git', '.svn', '.hg', 'vendor', 'node_modules', '.idea', '.vscode', '.next', '.nuxt', '.cache',
    ];

    /** @param array<string,string> $settings */
    public function __construct(private array $settings)
    {
    }

    /** @return list<array<string,mixed>> */
    public function definitions(): array
    {
        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'list_files',
                    'description' => 'Lista o conteúdo de uma pasta do workspace ou encontra arquivos por um padrão glob (ex.: **/*.php). Pastas como .git, vendor e node_modules são ignoradas.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'path' => ['type' => 'string', 'description' => 'Pasta relativa ao workspace. Use "." para a raiz.'],
                            'pattern' => ['type' => 'string', 'description' => 'Padrão glob opcional, ex.: **/*.php ou *.css. Se informado, lista arquivos recursivamente.'],
                        ],
                        'required' => [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'read_file',
                    'description' => 'Lê um arquivo de texto do workspace e retorna as linhas numeradas. Use offset e limit para arquivos grandes.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'path' => ['type' => 'string', 'description' => 'Caminho do arquivo relativo ao workspace.'],
                            'offset' => ['type' => 'integer', 'description' => 'Linha inicial (1-based). Padrão: 1.'],
                            'limit' => ['type' => 'integer', 'description' => 'Quantidade de linhas (padrão 300, máximo 800).'],
                        ],
                        'required' => ['path'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'search_text',
                    'description' => 'Procura um texto literal nos arquivos do workspace e retorna as correspondências no formato caminho:linha: conteúdo.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'query' => ['type' => 'string', 'description' => 'Texto a procurar (busca literal).'],
                            'path' => ['type' => 'string', 'description' => 'Pasta ou arquivo inicial relativo ao workspace. Padrão: "."'],
                            'glob' => ['type' => 'string', 'description' => 'Filtro glob opcional de arquivos, ex.: *.php'],
                            'case_sensitive' => ['type' => 'boolean', 'description' => 'Se true, diferencia maiúsculas/minúsculas. Padrão: false.'],
                            'limit' => ['type' => 'integer', 'description' => 'Máximo de resultados (padrão 100, máximo 200).'],
                        ],
                        'required' => ['query'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'write_file',
                    'description' => 'Cria ou sobrescreve um arquivo de texto no workspace com o conteúdo completo informado. Use para arquivos novos ou reescritas completas.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'path' => ['type' => 'string', 'description' => 'Caminho do arquivo relativo ao workspace.'],
                            'content' => ['type' => 'string', 'description' => 'Conteúdo completo do arquivo.'],
                        ],
                        'required' => ['path', 'content'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'edit_file',
                    'description' => 'Substitui um trecho exato (old_string) por outro (new_string) em um arquivo já existente. Leia o arquivo antes. O trecho precisa ser único, a menos que replace_all seja true.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'path' => ['type' => 'string', 'description' => 'Caminho do arquivo relativo ao workspace.'],
                            'old_string' => ['type' => 'string', 'description' => 'Texto exato a ser substituído (copie do arquivo, sem os números de linha).'],
                            'new_string' => ['type' => 'string', 'description' => 'Novo texto que substituirá old_string.'],
                            'replace_all' => ['type' => 'boolean', 'description' => 'Se true, substitui todas as ocorrências. Padrão: false.'],
                        ],
                        'required' => ['path', 'old_string', 'new_string'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'run_command',
                    'description' => 'Executa um comando de shell no workspace e retorna saída e código de saída. Use para rodar testes, scripts (ex.: php -l, php arquivo.php, git status, composer, npm). Evite comandos interativos ou destrutivos.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'command' => ['type' => 'string', 'description' => 'Comando a executar no shell do sistema.'],
                            'cwd' => ['type' => 'string', 'description' => 'Pasta de execução relativa ao workspace. Padrão: "."'],
                            'timeout' => ['type' => 'integer', 'description' => 'Tempo máximo em segundos (padrão das configurações, limite 300).'],
                        ],
                        'required' => ['command'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public function execute(string $name, array $args, Workspace $ws): array
    {
        try {
            return match ($name) {
                'list_files' => $this->toolListFiles($args, $ws),
                'read_file' => $this->toolReadFile($args, $ws),
                'search_text' => $this->toolSearchText($args, $ws),
                'write_file' => $this->toolWriteFile($args, $ws),
                'edit_file' => $this->toolEditFile($args, $ws),
                'run_command' => $this->toolRunCommand($args, $ws),
                default => throw new RuntimeException('Ferramenta desconhecida: ' . $name),
            };
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    // ---------------------------------------------------------------------
    // Ferramentas
    // ---------------------------------------------------------------------

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function toolListFiles(array $args, Workspace $ws): array
    {
        $path = (string) ($args['path'] ?? '.');
        $pattern = trim((string) ($args['pattern'] ?? ''));
        $dir = $ws->resolve($path === '' ? '.' : $path, true);
        if (!is_dir($dir)) {
            throw new RuntimeException('Não é uma pasta: ' . $path);
        }

        if ($pattern !== '') {
            $regex = self::globToRegex($pattern);
            $files = [];
            $truncated = false;
            $limit = 200;
            $this->walkFiles($dir, function (string $full) use ($ws, $pattern, $regex, &$files, &$truncated, $limit): bool {
                $rel = $ws->relative($full);
                if (!self::matchesGlob($rel, $pattern, $regex)) {
                    return true;
                }
                $files[] = $rel;
                if (count($files) >= $limit) {
                    $truncated = true;
                    return false;
                }
                return true;
            }, static function () use (&$truncated): bool {
                return $truncated;
            });
            return [
                'ok' => true,
                'path' => $ws->relative($dir),
                'pattern' => $pattern,
                'count' => count($files),
                'files' => $files,
                'truncated' => $truncated,
            ];
        }

        $items = @scandir($dir);
        if ($items === false) {
            throw new RuntimeException('Não foi possível ler a pasta: ' . $path);
        }
        $entries = [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $dir . '/' . $item;
            if (is_link($full)) {
                continue;
            }
            if (is_dir($full)) {
                $entries[] = ['type' => 'dir', 'path' => $ws->relative($full)];
            } elseif (is_file($full)) {
                $size = @filesize($full);
                $entries[] = [
                    'type' => 'file',
                    'path' => $ws->relative($full),
                    'size' => $size !== false ? $size : null,
                ];
            }
        }
        usort($entries, static function (array $a, array $b): int {
            if ($a['type'] !== $b['type']) {
                return $a['type'] === 'dir' ? -1 : 1;
            }
            return strnatcasecmp((string) $a['path'], (string) $b['path']);
        });
        $total = count($entries);
        $truncated = $total > 400;
        if ($truncated) {
            $entries = array_slice($entries, 0, 400);
        }
        $base = $ws->relative($dir);
        return [
            'ok' => true,
            'path' => $base === '' ? '.' : $base,
            'count' => $total,
            'entries' => $entries,
            'truncated' => $truncated,
        ];
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function toolReadFile(array $args, Workspace $ws): array
    {
        $path = (string) ($args['path'] ?? '');
        if (trim($path) === '') {
            throw new RuntimeException('Informe o caminho do arquivo (path).');
        }
        $abs = $ws->resolve($path, true);
        if (is_dir($abs)) {
            throw new RuntimeException('O caminho é uma pasta, não um arquivo: ' . $path);
        }
        $size = @filesize($abs);
        if ($size !== false && $size > 2 * 1024 * 1024) {
            throw new RuntimeException('Arquivo muito grande (' . $size . ' bytes). Limite: 2 MB.');
        }
        $raw = @file_get_contents($abs);
        if ($raw === false) {
            throw new RuntimeException('Não foi possível ler o arquivo: ' . $path);
        }
        if (str_contains($raw, "\0")) {
            throw new RuntimeException('O arquivo parece ser binário e não pode ser lido como texto: ' . $path);
        }
        $convertedFrom = null;
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
            if ($converted !== false) {
                $raw = $converted;
                $convertedFrom = 'Windows-1252';
            }
        }

        $lines = $raw === '' ? [] : (preg_split('/\r\n|\n|\r/', $raw) ?: []);
        if ($lines && end($lines) === '') {
            array_pop($lines); // newline final não conta como linha vazia extra
        }
        $total = count($lines);

        $offset = isset($args['offset']) ? (int) $args['offset'] : 1;
        $offset = max(1, $offset);
        $limit = isset($args['limit']) ? (int) $args['limit'] : 300;
        $limit = max(1, min(800, $limit));

        if ($total === 0) {
            return [
                'ok' => true,
                'path' => $ws->relative($abs),
                'total_lines' => 0,
                'from' => 0,
                'to' => 0,
                'truncated' => false,
                'content' => '(arquivo vazio)',
            ];
        }
        if ($offset > $total) {
            throw new RuntimeException('offset ' . $offset . ' além do fim do arquivo (' . $total . ' linhas).');
        }

        $slice = array_slice($lines, $offset - 1, $limit);
        $numbered = [];
        foreach ($slice as $i => $line) {
            $numbered[] = sprintf('%4d| %s', $offset + $i, $line);
        }
        $end = $offset + count($slice) - 1;
        $result = [
            'ok' => true,
            'path' => $ws->relative($abs),
            'total_lines' => $total,
            'from' => $offset,
            'to' => $end,
            'truncated' => $end < $total,
            'content' => implode("\n", $numbered),
        ];
        if ($end < $total) {
            $result['note'] = 'Mostrando linhas ' . $offset . '–' . $end . ' de ' . $total . '. Use offset/limit para ver o restante.';
        }
        if ($convertedFrom !== null) {
            $result['encoding_note'] = 'O arquivo não estava em UTF-8; o conteúdo foi convertido de ' . $convertedFrom . ' para leitura.';
        }
        return $result;
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function toolSearchText(array $args, Workspace $ws): array
    {
        $query = (string) ($args['query'] ?? '');
        if ($query === '') {
            throw new RuntimeException('Informe o texto a procurar (query).');
        }
        if (mb_strlen($query) > 200) {
            throw new RuntimeException('A consulta é longa demais (máximo 200 caracteres).');
        }
        $caseSensitive = !empty($args['case_sensitive']);
        $limit = isset($args['limit']) ? (int) $args['limit'] : 100;
        $limit = max(1, min(200, $limit));
        $glob = trim((string) ($args['glob'] ?? ''));
        $regex = $glob !== '' ? self::globToRegex($glob) : null;

        $target = $ws->resolve((string) ($args['path'] ?? '.') ?: '.', true);
        $matches = [];
        $truncated = false;
        $startedAt = microtime(true);

        $scanFile = function (string $full) use ($ws, $query, $caseSensitive, $glob, $regex, $limit, &$matches, &$truncated, $startedAt): bool {
            if (microtime(true) - $startedAt > 12) {
                $truncated = true;
                return false;
            }
            $rel = $ws->relative($full);
            if ($regex !== null && !self::matchesGlob($rel, $glob, $regex)) {
                return true;
            }
            $size = @filesize($full);
            if ($size === false || $size > 1572864) {
                return true; // ignora arquivos > 1,5 MB
            }
            $content = @file_get_contents($full);
            if ($content === false || str_contains($content, "\0")) {
                return true;
            }
            if (!mb_check_encoding($content, 'UTF-8')) {
                $converted = @mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
                if ($converted === false) {
                    return true;
                }
                $content = $converted;
            }
            foreach (preg_split('/\r\n|\n|\r/', $content) ?: [] as $i => $line) {
                $found = $caseSensitive
                    ? str_contains($line, $query)
                    : mb_stripos($line, $query, 0, 'UTF-8') !== false;
                if ($found) {
                    $text = trim($line);
                    $matches[] = $rel . ':' . ($i + 1) . ': ' . str_limit($text, 220);
                    if (count($matches) >= $limit) {
                        $truncated = true;
                        return false;
                    }
                }
            }
            return true;
        };

        if (is_dir($target)) {
            $this->walkFiles($target, $scanFile, static function () use (&$truncated): bool {
                return $truncated;
            });
        } else {
            $scanFile($target);
        }

        return [
            'ok' => true,
            'query' => $query,
            'count' => count($matches),
            'matches' => $matches,
            'truncated' => $truncated,
        ];
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function toolWriteFile(array $args, Workspace $ws): array
    {
        $path = (string) ($args['path'] ?? '');
        if (trim($path) === '') {
            throw new RuntimeException('Informe o caminho do arquivo (path).');
        }
        if (!array_key_exists('content', $args) || !is_string($args['content'])) {
            throw new RuntimeException('Informe o conteúdo completo do arquivo (content).');
        }
        $content = $args['content'];
        if (strlen($content) > 4 * 1024 * 1024) {
            throw new RuntimeException('Conteúdo muito grande (limite 4 MB).');
        }

        $abs = $ws->resolve($path, false);
        if (is_dir($abs)) {
            throw new RuntimeException('O caminho é uma pasta: ' . $path);
        }
        $dir = dirname($abs);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException('Não foi possível criar a pasta: ' . $ws->relative($dir));
        }
        $existed = is_file($abs);
        if ($existed && !is_writable($abs)) {
            throw new RuntimeException('O arquivo não tem permissão de escrita: ' . $path);
        }
        $bytes = @file_put_contents($abs, $content, LOCK_EX);
        if ($bytes === false) {
            throw new RuntimeException('Falha ao gravar o arquivo: ' . $path);
        }
        clearstatcache(true, $abs);
        return [
            'ok' => true,
            'path' => $ws->relative($abs),
            'action' => $existed ? 'sobrescrito' : 'criado',
            'bytes' => $bytes,
        ];
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function toolEditFile(array $args, Workspace $ws): array
    {
        $path = (string) ($args['path'] ?? '');
        if (trim($path) === '') {
            throw new RuntimeException('Informe o caminho do arquivo (path).');
        }
        if (!isset($args['old_string'], $args['new_string']) || !is_string($args['old_string']) || !is_string($args['new_string'])) {
            throw new RuntimeException('Informe old_string e new_string.');
        }
        $old = $args['old_string'];
        $new = $args['new_string'];
        if ($old === '') {
            throw new RuntimeException('old_string não pode ser vazio. Para criar um arquivo novo use write_file.');
        }
        if ($old === $new) {
            throw new RuntimeException('old_string e new_string são iguais; nada a alterar.');
        }

        $abs = $ws->resolve($path, true);
        if (is_dir($abs)) {
            throw new RuntimeException('O caminho é uma pasta, não um arquivo: ' . $path);
        }
        $raw = @file_get_contents($abs);
        if ($raw === false) {
            throw new RuntimeException('Não foi possível ler o arquivo: ' . $path);
        }
        if (str_contains($raw, "\0")) {
            throw new RuntimeException('O arquivo parece ser binário: ' . $path);
        }
        $encodingNote = null;
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
            if ($converted !== false) {
                $raw = $converted;
                $encodingNote = 'O arquivo foi convertido de Windows-1252 para UTF-8.';
            }
        }

        $count = substr_count($raw, $old);
        if ($count === 0) {
            // Tenta casar diferenças de fim de linha (CRLF x LF).
            if (str_contains($raw, "\r\n")) {
                $crlfOld = str_replace(["\r\n", "\n"], "\r\n", str_replace("\r\n", "\n", $old));
                $crlfNew = str_replace(["\r\n", "\n"], "\r\n", str_replace("\r\n", "\n", $new));
                $count = substr_count($raw, $crlfOld);
                if ($count > 0) {
                    $old = $crlfOld;
                    $new = $crlfNew;
                }
            } else {
                $lfOld = str_replace(["\r\n", "\r"], "\n", $old);
                $lfNew = str_replace(["\r\n", "\r"], "\n", $new);
                $count = substr_count($raw, $lfOld);
                if ($count > 0) {
                    $old = $lfOld;
                    $new = $lfNew;
                }
            }
        }
        if ($count === 0) {
            throw new RuntimeException('Trecho (old_string) não encontrado em ' . $ws->relative($abs) . '. Leia o arquivo novamente e copie o texto exato, sem os números de linha.');
        }

        $replaceAll = !empty($args['replace_all']);
        if ($count > 1 && !$replaceAll) {
            throw new RuntimeException('O trecho aparece ' . $count . ' vezes em ' . $ws->relative($abs) . '. Inclua mais contexto para ficar único ou use replace_all=true.');
        }

        if ($replaceAll) {
            $updated = str_replace($old, $new, $raw);
            $replacements = $count;
        } else {
            $pos = strpos($raw, $old);
            if ($pos === false) {
                throw new RuntimeException('Falha interna ao localizar o trecho.');
            }
            $updated = substr_replace($raw, $new, $pos, strlen($old));
            $replacements = 1;
        }

        $bytes = @file_put_contents($abs, $updated, LOCK_EX);
        if ($bytes === false) {
            throw new RuntimeException('Falha ao gravar o arquivo: ' . $path);
        }
        clearstatcache(true, $abs);

        $result = [
            'ok' => true,
            'path' => $ws->relative($abs),
            'replacements' => $replacements,
            'bytes' => $bytes,
        ];
        if ($encodingNote !== null) {
            $result['encoding_note'] = $encodingNote;
        }
        return $result;
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function toolRunCommand(array $args, Workspace $ws): array
    {
        if (($this->settings['allow_commands'] ?? '1') !== '1') {
            throw new RuntimeException('A execução de comandos está desabilitada nas configurações.');
        }
        $command = trim((string) ($args['command'] ?? ''));
        if ($command === '') {
            throw new RuntimeException('Informe o comando (command).');
        }
        $cwd = $ws->resolve((string) ($args['cwd'] ?? '.') ?: '.', true);
        if (!is_dir($cwd)) {
            throw new RuntimeException('A pasta de execução (cwd) não existe: ' . (string) ($args['cwd'] ?? '.'));
        }

        // Política de comandos bloqueados.
        $blockedRaw = (string) ($this->settings['blocked_commands'] ?? '');
        $patterns = preg_split('/[\r\n,]+/', $blockedRaw) ?: [];
        $normalizedCmd = mb_strtolower(preg_replace('/\s+/', ' ', $command) ?? $command, 'UTF-8');
        foreach ($patterns as $pattern) {
            $pattern = mb_strtolower(trim($pattern), 'UTF-8');
            if ($pattern !== '' && str_contains($normalizedCmd, $pattern)) {
                throw new RuntimeException('Comando bloqueado pela política de segurança (padrão: "' . $pattern . '").');
            }
        }

        $defaultTimeout = (int) ($this->settings['command_timeout'] ?? 60);
        $timeout = isset($args['timeout']) ? (int) $args['timeout'] : $defaultTimeout;
        $timeout = max(1, min(300, $timeout));

        $res = ShellRunner::run($command, $cwd, $timeout);
        $output = $res['output'];
        $maxOutput = 16000;
        $truncated = strlen($output) > $maxOutput;
        $display = $truncated ? str_limit_middle($output, $maxOutput, 4000) : $output;
        if ($display === '') {
            $display = '(sem saída)';
        }
        $ok = !$res['timed_out'] && $res['exit_code'] === 0;

        $result = [
            'ok' => $ok,
            'command' => $command,
            'cwd' => $ws->relative($cwd),
            'exit_code' => $res['exit_code'],
            'timed_out' => $res['timed_out'],
            'output' => $display,
            'truncated' => $truncated,
        ];
        if ($res['timed_out']) {
            $result['error'] = 'Tempo limite de ' . $timeout . 's excedido; o processo foi encerrado.';
        } elseif (!$ok) {
            $result['error'] = 'O comando terminou com código de saída ' . $res['exit_code'] . '.';
        }
        return $result;
    }

    // ---------------------------------------------------------------------
    // Utilidades
    // ---------------------------------------------------------------------

    private function walkFiles(string $dir, callable $onFile, callable $shouldStop, int $depth = 0): void
    {
        if ($depth > 12 || $shouldStop()) {
            return;
        }
        $entries = @scandir($dir);
        if ($entries === false) {
            return;
        }
        sort($entries, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if ($shouldStop()) {
                return;
            }
            $full = $dir . '/' . $entry;
            if (is_link($full)) {
                continue;
            }
            if (is_dir($full)) {
                if (str_starts_with($entry, '.') || in_array($entry, self::SKIP_DIRS, true)) {
                    continue;
                }
                // Evita varrer os arquivos internos de execuções desta aplicação.
                if (str_ends_with(str_replace('\\', '/', $full), '/storage/runs')) {
                    continue;
                }
                $this->walkFiles($full, $onFile, $shouldStop, $depth + 1);
            } elseif (is_file($full)) {
                if ($onFile($full) === false) {
                    return;
                }
            }
        }
    }

    public static function globToRegex(string $glob): string
    {
        $g = str_replace('\\', '/', trim($glob));
        $regex = '';
        $len = strlen($g);
        for ($i = 0; $i < $len; $i++) {
            $c = $g[$i];
            if ($c === '*') {
                if ($i + 1 < $len && $g[$i + 1] === '*') {
                    $i++;
                    if ($i + 1 < $len && $g[$i + 1] === '/') {
                        $i++;
                        $regex .= '(?:.*/)?';
                    } else {
                        $regex .= '.*';
                    }
                } else {
                    $regex .= '[^/]*';
                }
            } elseif ($c === '?') {
                $regex .= '[^/]';
            } else {
                $regex .= preg_quote($c, '#');
            }
        }
        return '#^' . $regex . '$#i';
    }

    public static function matchesGlob(string $relPath, string $glob, string $regex): bool
    {
        $relPath = str_replace('\\', '/', $relPath);
        $glob = str_replace('\\', '/', $glob);
        if (!str_contains($glob, '/')) {
            return (bool) preg_match($regex, basename($relPath));
        }
        return (bool) preg_match($regex, $relPath);
    }

    /** Resumo curto dos argumentos para exibir no cartão da ferramenta. */
    public static function summarizeArgs(string $name, array $args): string
    {
        return match ($name) {
            'list_files' => trim(((string) ($args['path'] ?? '.')) . (!empty($args['pattern']) ? ' · ' . $args['pattern'] : '')),
            'read_file' => (string) ($args['path'] ?? '') . (isset($args['offset']) ? ' · linha ' . (int) $args['offset'] : ''),
            'search_text' => '"' . (string) ($args['query'] ?? '') . '"' . (!empty($args['path']) && $args['path'] !== '.' ? ' em ' . $args['path'] : ''),
            'write_file' => (string) ($args['path'] ?? '') . ' · ' . mb_strlen((string) ($args['content'] ?? ''), 'UTF-8') . ' caracteres',
            'edit_file' => (string) ($args['path'] ?? '') . (!empty($args['replace_all']) ? ' · substituir tudo' : ''),
            'run_command' => (string) ($args['command'] ?? ''),
            default => '',
        };
    }

    /** Trunca strings grandes recursivamente (para eventos e cartões da interface). */
    public static function truncateForDisplay(mixed $value, int $maxStr = 4000): mixed
    {
        if (is_string($value)) {
            if (mb_strlen($value, 'UTF-8') > $maxStr) {
                $hidden = mb_strlen($value, 'UTF-8') - $maxStr;
                return mb_substr($value, 0, $maxStr, 'UTF-8') . "\n… [+{$hidden} caracteres]";
            }
            return $value;
        }
        if (is_array($value)) {
            $out = [];
            $count = 0;
            foreach ($value as $k => $v) {
                if (++$count > 300) {
                    $out['…'] = '[' . (count($value) - 300) . ' itens omitidos]';
                    break;
                }
                $out[$k] = self::truncateForDisplay($v, $maxStr);
            }
            return $out;
        }
        return $value;
    }
}
