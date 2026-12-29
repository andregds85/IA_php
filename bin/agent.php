<?php
/**
 * Runner do agente (PHP CLI). Uso: php bin/agent.php <runId>
 * Iniciado em segundo plano por AgentLauncher; grava eventos em storage/runs.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Acesso permitido apenas via CLI.\n");
}

set_time_limit(0);
ignore_user_abort(true);

require dirname(__DIR__) . '/app/bootstrap.php';

$runId = $argv[1] ?? '';

if (!preg_match('/^[a-f0-9]{16}$/', $runId)) {
    fwrite(STDERR, "runId inválido.\n");
    exit(1);
}

register_shutdown_function(static function () use ($runId): void {
    $error = error_get_last();
    if (!$error || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        return;
    }
    try {
        $run = App\Core\RunStore::find($runId);
        if ($run && in_array($run['status'], ['queued', 'running'], true)) {
            $message = 'Erro fatal no agente: ' . $error['message'] . ' (' . basename($error['file']) . ':' . $error['line'] . ')';
            App\Core\RunStore::finish($runId, 'error', $message);
            (new App\Core\EventLog($runId))->emit('error', ['message' => $message]);
        }
    } catch (Throwable $e) {
        @file_put_contents(App\Core\EventLog::logFile($runId), 'shutdown: ' . $e->getMessage() . "\n", FILE_APPEND);
    }
});

try {
    $agent = new App\Core\Agent($runId);
    exit($agent->run());
} catch (Throwable $e) {
    try {
        App\Core\RunStore::finish($runId, 'error', $e->getMessage());
        (new App\Core\EventLog($runId))->emit('error', ['message' => $e->getMessage()]);
    } catch (Throwable $inner) {
        @file_put_contents(App\Core\EventLog::logFile($runId), 'fatal: ' . $inner->getMessage() . "\n", FILE_APPEND);
    }
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
