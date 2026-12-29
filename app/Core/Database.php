<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/**
 * Conexão PDO + criação automática do banco/tabelas na primeira execução.
 */
final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $cfg = (array) app_config('db');
        $host = (string) ($cfg['host'] ?? '127.0.0.1');
        $port = (string) ($cfg['port'] ?? '3306');
        $name = (string) ($cfg['name'] ?? 'opencode_php');
        if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new \RuntimeException('Nome do banco inválido em config/config.php: ' . $name);
        }

        $base = "mysql:host={$host};port={$port};charset=utf8mb4";
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        try {
            $pdo = new PDO($base . ";dbname={$name}", (string) $cfg['user'], (string) $cfg['pass'], $options);
        } catch (PDOException $e) {
            $code = (int) ($e->errorInfo[1] ?? 0);
            if ($code !== 1049) {
                throw new \RuntimeException(
                    'Falha ao conectar ao MySQL: ' . $e->getMessage() . '. Verifique se o MySQL do XAMPP está ligado e as credenciais em config/config.php.',
                    0,
                    $e
                );
            }
            // Banco ainda não existe: cria e conecta nele.
            $server = new PDO($base, (string) $cfg['user'], (string) $cfg['pass'], $options);
            $server->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $server = null;
            $pdo = new PDO($base . ";dbname={$name}", (string) $cfg['user'], (string) $cfg['pass'], $options);
        }

        self::migrate($pdo);
        self::$pdo = $pdo;
        return $pdo;
    }

    private static function migrate(PDO $pdo): void
    {
        $exists = $pdo->query("SHOW TABLES LIKE 'sessions'")->fetchColumn();
        if ($exists !== false) {
            // Garante que uma migração futura simples possa rodar (idempotente).
            return;
        }

        $schemaFile = APP_ROOT . '/sql/schema.sql';
        $sql = is_file($schemaFile) ? (string) file_get_contents($schemaFile) : '';
        if (trim($sql) === '') {
            throw new \RuntimeException('Arquivo sql/schema.sql não encontrado.');
        }
        // Remove comentários de linha e divide por ';' no fim da instrução.
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        $statements = preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [];
        foreach ($statements as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $pdo->exec($statement);
            }
        }
    }

    public static function reset(): void
    {
        self::$pdo = null;
    }
}
