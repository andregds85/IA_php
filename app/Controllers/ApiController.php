<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\AgentLauncher;
use App\Core\ApiException;
use App\Core\EventLog;
use App\Core\LlmClient;
use App\Core\MessageStore;
use App\Core\RunStore;
use App\Core\SessionStore;
use App\Core\Settings;
use App\Core\Workspace;
use InvalidArgumentException;
use Throwable;

/**
 * Endpoints JSON da aplicação (api.php?action=...).
 */
final class ApiController
{
    private const POST_ACTIONS = [
        'settings.save', 'settings.models',
        'sessions.create', 'sessions.rename', 'sessions.workspace', 'sessions.delete',
        'chat.send', 'run.cancel',
    ];

    public static function handle(): void
    {
        $action = (string) ($_GET['action'] ?? '');
        try {
            if ($action === '') {
                throw new ApiException('Informe a ação (?action=...).', 400);
            }
            if (in_array($action, self::POST_ACTIONS, true) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                throw new ApiException('Esta ação exige POST.', 405);
            }

            $result = match ($action) {
                'ping' => ['ok' => true, 'pong' => true],
                'settings.get' => self::settingsGet(),
                'settings.save' => self::settingsSave(),
                'settings.models' => self::settingsModels(),
                'sessions.list' => ['sessions' => SessionStore::all()],
                'sessions.create' => self::sessionsCreate(),
                'sessions.rename' => self::sessionsRename(),
                'sessions.workspace' => self::sessionsWorkspace(),
                'sessions.delete' => self::sessionsDelete(),
                'messages.list' => self::messagesList(),
                'chat.send' => self::chatSend(),
                'run.poll' => self::runPoll(),
                'run.attach' => self::runAttach(),
                'run.cancel' => self::runCancel(),
                'files.list' => self::filesList(),
                'files.read' => self::filesRead(),
                default => throw new ApiException('Ação desconhecida: ' . $action, 404),
            };
            self::respond($result);
        } catch (ApiException $e) {
            self::respond(['error' => $e->getMessage()], $e->status);
        } catch (InvalidArgumentException $e) {
            self::respond(['error' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            app_log('API ' . $action . ': ' . $e->getMessage(), [
                'file' => basename($e->getFile()) . ':' . $e->getLine(),
            ]);
            self::respond(['error' => 'Erro interno: ' . $e->getMessage()], 500);
        }
    }

    // -----------------------------------------------------------------
    // Settings
    // -----------------------------------------------------------------

    private static function settingsGet(): array
    {
        return [
            'settings' => Settings::publicAll(),
            'providers' => Settings::PROVIDERS,
            'free_models' => Settings::FREE_MODELS,
            'app' => [
                'name' => (string) app_config('app.name', 'OpenCode PHP'),
                'version' => (string) app_config('app.version', '1.0.0'),
            ],
        ];
    }

    private static function settingsSave(): array
    {
        $in = self::input();
        Settings::updateFromInput($in);
        return [
            'ok' => true,
            'settings' => Settings::publicAll(),
            'providers' => Settings::PROVIDERS,
        ];
    }

    private static function settingsModels(): array
    {
        $in = self::input();
        $baseUrl = trim((string) ($in['base_url'] ?? Settings::get('base_url', '')));
        $apiKey = trim((string) ($in['api_key'] ?? ''));
        if ($apiKey === '') {
            $apiKey = (string) Settings::get('api_key', '');
        }
        if ($baseUrl === '') {
            throw new ApiException('Informe a URL base da API antes de carregar os modelos.', 422);
        }
        $models = LlmClient::listModels(['base_url' => $baseUrl, 'api_key' => $apiKey]);
        return ['ok' => true, 'models' => $models, 'count' => count($models)];
    }

    // -----------------------------------------------------------------
    // Sessões
    // -----------------------------------------------------------------

    private static function sessionsCreate(): array
    {
        $in = self::input();
        $workspace = trim((string) ($in['workspace'] ?? ''));
        if ($workspace === '') {
            $workspace = (string) Settings::get('workspace', APP_ROOT);
        }
        $session = SessionStore::create($workspace);
        return ['ok' => true, 'session' => $session, 'sessions' => SessionStore::all()];
    }

    private static function sessionsRename(): array
    {
        $in = self::input();
        $id = trim((string) ($in['id'] ?? ''));
        self::mustFindSession($id);
        SessionStore::rename($id, (string) ($in['title'] ?? ''));
        return ['ok' => true, 'session' => SessionStore::find($id), 'sessions' => SessionStore::all()];
    }

    private static function sessionsWorkspace(): array
    {
        $in = self::input();
        $id = trim((string) ($in['id'] ?? ''));
        self::mustFindSession($id);
        if (RunStore::activeForSession($id)) {
            throw new ApiException('Cancele a execução em andamento antes de trocar a pasta de trabalho.', 409);
        }
        $workspace = SessionStore::updateWorkspace($id, (string) ($in['workspace'] ?? ''));
        return ['ok' => true, 'workspace' => $workspace, 'session' => SessionStore::find($id), 'sessions' => SessionStore::all()];
    }

    private static function sessionsDelete(): array
    {
        $in = self::input();
        $id = trim((string) ($in['id'] ?? ''));
        self::mustFindSession($id);
        if (RunStore::activeForSession($id)) {
            throw new ApiException('Cancele a execução em andamento antes de excluir a sessão.', 409);
        }
        SessionStore::delete($id);
        return ['ok' => true, 'sessions' => SessionStore::all()];
    }

    private static function mustFindSession(string $id): array
    {
        if ($id === '') {
            throw new ApiException('Informe o id da sessão.', 422);
        }
        $session = SessionStore::find($id);
        if (!$session) {
            throw new ApiException('Sessão não encontrada.', 404);
        }
        return $session;
    }

    // -----------------------------------------------------------------
    // Mensagens e chat
    // -----------------------------------------------------------------

    private static function messagesList(): array
    {
        $sessionId = (string) ($_GET['session_id'] ?? '');
        $session = self::mustFindSession($sessionId);
        return [
            'session' => $session,
            'messages' => MessageStore::forSession($sessionId),
            'active_run' => RunStore::activeForSession($sessionId),
            'workspace_exists' => is_dir($session['workspace']),
        ];
    }

    private static function chatSend(): array
    {
        $in = self::input();
        $sessionId = trim((string) ($in['session_id'] ?? ''));
        $content = trim((string) ($in['content'] ?? ''));
        if ($content === '') {
            throw new ApiException('Escreva uma mensagem antes de enviar.', 422);
        }
        if (mb_strlen($content, 'UTF-8') > 100000) {
            throw new ApiException('Mensagem muito longa (limite 100.000 caracteres).', 422);
        }
        $session = self::mustFindSession($sessionId);
        if (!is_dir($session['workspace'])) {
            throw new ApiException(
                'A pasta de trabalho desta sessão não existe mais: ' . $session['workspace'] . '. Escolha outra pasta no topo da conversa.',
                422
            );
        }
        if (RunStore::activeForSession($sessionId)) {
            throw new ApiException('Já existe uma execução em andamento nesta sessão. Aguarde terminar ou clique em Parar.', 409);
        }

        $run = RunStore::create($sessionId);
        $userMessage = MessageStore::add($sessionId, $run['id'], 'user', $content);

        $title = null;
        if ($session['title'] === SessionStore::DEFAULT_TITLE) {
            $firstLine = trim((string) (preg_split('/\r\n|\n|\r/', $content)[0] ?? $content));
            $title = mb_substr($firstLine !== '' ? $firstLine : 'Conversa', 0, 60, 'UTF-8');
        }
        SessionStore::touch($sessionId, $title);

        try {
            AgentLauncher::start($run['id']);
        } catch (Throwable $e) {
            $msg = 'Falha ao iniciar o agente: ' . $e->getMessage();
            RunStore::finish($run['id'], 'error', $msg);
            (new EventLog($run['id']))->emit('error', ['message' => $msg]);
            throw new ApiException($msg, 500);
        }

        return [
            'ok' => true,
            'run_id' => $run['id'],
            'user_message' => $userMessage,
            'session' => SessionStore::find($sessionId),
            'sessions' => SessionStore::all(),
        ];
    }

    private static function runPoll(): array
    {
        $runId = (string) ($_GET['run_id'] ?? '');
        $run = self::mustFindRun($runId);
        $after = max(0, (int) ($_GET['after'] ?? 0));
        $events = EventLog::readAfter($runId, $after);
        $lastSeq = $after;
        foreach ($events as $event) {
            $lastSeq = max($lastSeq, (int) $event['seq']);
        }
        return ['run' => $run, 'events' => $events, 'last_seq' => $lastSeq];
    }

    /**
     * Retorna o estado de uma execução + mensagens persistidas + somente os eventos
     * ainda não refletidos nas mensagens (para retomar a tela sem duplicar conteúdo).
     */
    private static function runAttach(): array
    {
        $runId = (string) ($_GET['run_id'] ?? '');
        $run = self::mustFindRun($runId);
        $session = SessionStore::find($run['session_id']);
        $messages = $session ? MessageStore::forSession($session['id']) : [];
        $activeRun = $session ? RunStore::activeForSession($session['id']) : null;

        $result = [
            'run' => $run,
            'session' => $session,
            'messages' => $messages,
            'active_run' => $activeRun,
            'workspace_exists' => $session ? is_dir($session['workspace']) : false,
            'events' => [],
            'last_seq' => 0,
        ];

        if ($session && in_array($run['status'], RunStore::ACTIVE_STATUSES, true)) {
            $all = EventLog::readAll($runId);
            $lastSeq = $all ? (int) $all[count($all) - 1]['seq'] : 0;

            $persistedIds = [];
            foreach ($messages as $m) {
                $persistedIds[(int) $m['id']] = true;
            }
            $persistedSteps = [];
            foreach ($all as $ev) {
                if (($ev['type'] ?? '') === 'assistant_end'
                    && isset($ev['data']['message_id'], $ev['data']['step'])
                    && isset($persistedIds[(int) $ev['data']['message_id']])
                ) {
                    $persistedSteps[(int) $ev['data']['step']] = true;
                }
            }
            $events = [];
            $currentStep = 0;
            foreach ($all as $ev) {
                $type = (string) ($ev['type'] ?? '');
                if ($type === 'assistant_start') {
                    $currentStep = (int) ($ev['data']['step'] ?? 0);
                }
                if ($currentStep > 0 && isset($persistedSteps[$currentStep])) {
                    continue;
                }
                if (in_array($type, ['done', 'error', 'cancelled'], true)) {
                    continue; // estado final já vem em run.status
                }
                // Eventos sem assistant_start (ex.: erro antes do primeiro passo) são mantidos.
                $events[] = $ev;
            }
            $result['events'] = $events;
            $result['last_seq'] = $lastSeq;
        }

        return $result;
    }

    private static function runCancel(): array
    {
        $in = self::input();
        $runId = trim((string) ($in['run_id'] ?? ''));
        $run = RunStore::cancel($runId);
        if (!$run) {
            throw new ApiException('Execução não encontrada.', 404);
        }
        return ['ok' => true, 'run' => $run];
    }

    private static function mustFindRun(string $runId): array
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $runId)) {
            throw new ApiException('Identificador de execução inválido.', 422);
        }
        $run = RunStore::find($runId);
        if (!$run) {
            throw new ApiException('Execução não encontrada.', 404);
        }
        return $run;
    }

    // -----------------------------------------------------------------
    // Arquivos do workspace (visualizador lateral)
    // -----------------------------------------------------------------

    private static function filesList(): array
    {
        $session = self::mustFindSession((string) ($_GET['session_id'] ?? ''));
        $ws = self::sessionWorkspace($session);
        $path = (string) ($_GET['path'] ?? '.');
        try {
            $dir = $ws->resolve($path === '' ? '.' : $path, true);
        } catch (Throwable $e) {
            throw new ApiException($e->getMessage(), 422);
        }
        if (!is_dir($dir)) {
            throw new ApiException('Não é uma pasta: ' . $path, 422);
        }
        $items = @scandir($dir);
        if ($items === false) {
            throw new ApiException('Não foi possível ler a pasta.', 422);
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
                $entries[] = ['name' => $item, 'type' => 'dir', 'size' => null];
            } elseif (is_file($full)) {
                $size = @filesize($full);
                $entries[] = ['name' => $item, 'type' => 'file', 'size' => $size !== false ? $size : 0];
            }
        }
        usort($entries, static function (array $a, array $b): int {
            if ($a['type'] !== $b['type']) {
                return $a['type'] === 'dir' ? -1 : 1;
            }
            return strnatcasecmp($a['name'], $b['name']);
        });
        $truncated = count($entries) > 500;
        if ($truncated) {
            $entries = array_slice($entries, 0, 500);
        }
        $rel = $ws->relative($dir);
        return ['path' => $rel === '' ? '.' : $rel, 'entries' => $entries, 'truncated' => $truncated];
    }

    private static function filesRead(): array
    {
        $session = self::mustFindSession((string) ($_GET['session_id'] ?? ''));
        $ws = self::sessionWorkspace($session);
        $path = (string) ($_GET['path'] ?? '');
        if (trim($path) === '') {
            throw new ApiException('Informe o arquivo (path).', 422);
        }
        try {
            $abs = $ws->resolve($path, true);
        } catch (Throwable $e) {
            throw new ApiException($e->getMessage(), 422);
        }
        if (is_dir($abs)) {
            throw new ApiException('O caminho é uma pasta: ' . $path, 422);
        }
        $size = @filesize($abs);
        if ($size !== false && $size > 400 * 1024) {
            throw new ApiException('Arquivo muito grande para visualizar aqui (' . $size . ' bytes).', 422);
        }
        $raw = @file_get_contents($abs);
        if ($raw === false) {
            throw new ApiException('Não foi possível ler o arquivo.', 422);
        }
        if (str_contains($raw, "\0")) {
            throw new ApiException('Arquivo binário: não é possível exibir como texto.', 422);
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
            if ($converted !== false) {
                $raw = $converted;
            }
        }
        return ['path' => $ws->relative($abs), 'content' => $raw, 'size' => strlen($raw)];
    }

    private static function sessionWorkspace(array $session): Workspace
    {
        try {
            return new Workspace($session['workspace']);
        } catch (Throwable $e) {
            throw new ApiException($e->getMessage(), 422);
        }
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /** @return array<string,mixed> */
    private static function input(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw !== false && trim($raw) !== '') {
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                throw new ApiException('Corpo da requisição inválido (esperado JSON).', 400);
            }
            return $data;
        }
        return $_POST;
    }

    private static function respond(array $data, int $status = 200): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('X-Content-Type-Options: nosniff');
        }
        echo json_encode_utf8($data);
        exit;
    }
}
