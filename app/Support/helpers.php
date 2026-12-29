<?php

declare(strict_types=1);

use App\Core\Settings;
use App\Core\Workspace;

/**
 * Configuração estática (config/config.php + config.local.php).
 */
function app_config(?string $key = null, mixed $default = null): mixed
{
    $config = $GLOBALS['__oc_config'] ?? [];
    if ($key === null) {
        return $config;
    }
    $value = $config;
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

function app_root(): string
{
    return APP_ROOT;
}

function now_ms(): int
{
    return (int) round(microtime(true) * 1000);
}

function now_dt(): string
{
    return date('Y-m-d H:i:s');
}

function now_dt_ms(): string
{
    $t = microtime(true);
    return date('Y-m-d H:i:s', (int) $t) . sprintf('.%03d', (int) (($t - floor($t)) * 1000));
}

function random_id(int $bytes = 8): string
{
    return bin2hex(random_bytes($bytes));
}

/**
 * Limita uma string preservando o início e o final.
 */
function str_limit_middle(string $text, int $max = 16000, int $tailKeep = 4000): string
{
    if (strlen($text) <= $max) {
        return $text;
    }
    $head = max(0, $max - $tailKeep);
    $omitted = strlen($text) - $head - $tailKeep;
    return mb_strcut($text, 0, $head, 'UTF-8')
        . "\n\n... [{$omitted} bytes omitidos] ...\n\n"
        . ($tailKeep > 0 ? mb_strcut($text, strlen($text) - $tailKeep, $tailKeep, 'UTF-8') : '');
}

function str_limit(string $text, int $max = 200): string
{
    if (mb_strlen($text, 'UTF-8') <= $max) {
        return $text;
    }
    return mb_substr($text, 0, $max, 'UTF-8') . '…';
}

function json_encode_utf8(mixed $value, int $flags = 0): string
{
    $out = json_encode(
        $value,
        $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    return $out === false ? 'null' : $out;
}

/**
 * Normaliza o workspace salvo (barras, sem barra final).
 */
function normalize_path(string $path): string
{
    $path = str_replace('\\', '/', trim($path));
    $path = preg_replace('#/+#', '/', $path) ?? $path;
    if (strlen($path) > 1) {
        $path = rtrim($path, '/');
    }
    return $path;
}

/**
 * Converte caminho absoluto em caminho relativo à raiz informada, se estiver dentro dela.
 */
function path_relative_to(string $abs, string $root): ?string
{
    $abs = normalize_path($abs);
    $root = normalize_path($root);
    $caseInsensitive = PHP_OS_FAMILY === 'Windows';
    $a = $caseInsensitive ? mb_strtolower($abs) : $abs;
    $r = $caseInsensitive ? mb_strtolower($root) : $root;
    if ($a === $r) {
        return '';
    }
    if (!str_starts_with($a, $r . '/')) {
        return null;
    }
    return substr($abs, strlen($root) + 1);
}

/**
 * Locale/status helper para logs da aplicação.
 */
function app_log(string $message, array $context = []): void
{
    $dir = STORAGE_PATH . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message;
    if ($context) {
        $line .= ' ' . json_encode_utf8($context);
    }
    @file_put_contents($dir . '/app.log', $line . "\n", FILE_APPEND | LOCK_EX);
}
