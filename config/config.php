<?php
/**
 * Configuração do OpenCode PHP.
 *
 * Você pode sobrescrever qualquer valor criando config/config.local.php
 * que deve retornar um array com a mesma estrutura (mesclado recursivamente).
 */

$config = [
    'db' => [
        'host' => getenv('OPENCODE_DB_HOST') ?: '127.0.0.1',
        'port' => getenv('OPENCODE_DB_PORT') ?: '3306',
        'name' => getenv('OPENCODE_DB_NAME') ?: 'opencode_php',
        'user' => getenv('OPENCODE_DB_USER') ?: 'root',
        'pass' => getenv('OPENCODE_DB_PASS') !== false ? getenv('OPENCODE_DB_PASS') : '',
    ],
    'app' => [
        'name' => 'OpenCode PHP',
        'version' => '1.0.0',
        // Raiz permitida para os workspaces das sessões.
        'workspace_root' => 'C:/xampp/htdocs',
        // Vazio = detecta automaticamente (C:\xampp\php\php.exe etc.)
        'php_bin' => '',
    ],
];

$localFile = __DIR__ . '/config.local.php';
if (is_file($localFile)) {
    $local = require $localFile;
    if (is_array($local)) {
        $config = array_replace_recursive($config, $local);
    }
}

return $config;
