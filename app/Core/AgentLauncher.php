<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Inicia o processo CLI do agente em segundo plano (sem bloquear a requisição HTTP).
 */
final class AgentLauncher
{
    public static function start(string $runId): void
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $runId)) {
            throw new RuntimeException('Identificador de execução inválido.');
        }
        $php = self::phpBinary();
        $script = APP_ROOT . '/bin/agent.php';
        if (!is_file($script)) {
            throw new RuntimeException('Runner não encontrado: bin/agent.php');
        }
        if (!is_dir(RUNS_PATH) && !@mkdir(RUNS_PATH, 0777, true) && !is_dir(RUNS_PATH)) {
            throw new RuntimeException('Não foi possível criar a pasta storage/runs.');
        }

        if (PHP_OS_FAMILY === 'Windows') {
            // Um .bat evita todos os problemas de aspas/redirecionamento do cmd via popen.
            $batFile = RUNS_PATH . '/' . $runId . '.bat';
            $logFile = EventLog::logFile($runId);
            $bat = "@echo off\r\n"
                . '"' . str_replace('"', '', $php) . '" "' . str_replace('"', '', $script) . '" ' . $runId
                . ' > "' . str_replace('"', '', $logFile) . '" 2>&1' . "\r\n";
            if (@file_put_contents($batFile, $bat) === false) {
                throw new RuntimeException('Não foi possível criar o script de inicialização em storage/runs.');
            }
            $cmd = 'start "" /B cmd.exe /D /C "' . $batFile . '"';
            $handle = @popen($cmd, 'r');
            if (!is_resource($handle)) {
                throw new RuntimeException('Não foi possível iniciar o processo do agente (popen falhou).');
            }
            pclose($handle);
            return;
        }

        $logFile = EventLog::logFile($runId);
        $cmd = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($runId)
            . ' > ' . escapeshellarg($logFile) . ' 2>&1 &';
        $handle = @popen($cmd, 'r');
        if (!is_resource($handle)) {
            throw new RuntimeException('Não foi possível iniciar o processo do agente.');
        }
        pclose($handle);
    }

    public static function phpBinary(): string
    {
        $configured = trim((string) Settings::get('php_bin', ''));
        if ($configured !== '' && is_file($configured)) {
            return normalize_path($configured);
        }

        $candidates = [];
        if (defined('PHP_BINARY') && PHP_BINARY) {
            $candidates[] = PHP_BINARY;
        }
        if (defined('PHP_BINDIR') && PHP_BINDIR) {
            $candidates[] = rtrim(PHP_BINDIR, '/\\') . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $candidates[] = 'C:/xampp/php/php.exe';
            $candidates[] = 'C:/php/php.exe';
            $candidates[] = 'C:/Program Files/PHP/php.exe';
        } else {
            $candidates[] = '/usr/bin/php';
            $candidates[] = '/usr/local/bin/php';
        }

        foreach ($candidates as $candidate) {
            $normalized = normalize_path($candidate);
            $base = strtolower(basename($normalized));
            // Ignora httpd.exe/apache quando o PHP roda como módulo do Apache.
            if (preg_match('/^php(\d+(\.\d+)?)?(\.exe)?$/', $base) && is_file($normalized)) {
                return $normalized;
            }
        }

        throw new RuntimeException(
            'Não foi possível localizar o PHP CLI (php.exe). Defina o caminho em Configurações → Avançado → Binário do PHP.'
        );
    }
}
