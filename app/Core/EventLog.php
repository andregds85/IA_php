<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Log de eventos de uma execução em arquivo JSONL (um evento por linha).
 * O runner grava; a interface lê incrementalmente via polling.
 */
final class EventLog
{
    private string $runId;
    private int $seq = 0;

    public function __construct(string $runId)
    {
        $this->runId = $runId;
        // Se o arquivo já existe (ex.: retomada após erro fatal), continua a numeração.
        $path = self::path($runId);
        if (is_file($path)) {
            $last = 0;
            foreach (self::readAll($runId) as $event) {
                $last = max($last, (int) $event['seq']);
            }
            $this->seq = $last;
        }
    }

    public static function path(string $runId): string
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $runId)) {
            throw new \InvalidArgumentException('runId inválido.');
        }
        return RUNS_PATH . '/' . $runId . '.jsonl';
    }

    public static function cancelFile(string $runId): string
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $runId)) {
            throw new \InvalidArgumentException('runId inválido.');
        }
        return RUNS_PATH . '/' . $runId . '.cancel';
    }

    public static function logFile(string $runId): string
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $runId)) {
            throw new \InvalidArgumentException('runId inválido.');
        }
        return RUNS_PATH . '/' . $runId . '.log';
    }

    /** @var array<string,float> */
    private static array $lastBeat = [];

    public static function heartbeatFile(string $runId): string
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $runId)) {
            throw new \InvalidArgumentException('runId inválido.');
        }
        return RUNS_PATH . '/' . $runId . '.hb';
    }

    /**
     * Sinal de vida do processo do agente (usado para detectar execuções órfãs).
     * Grava no máximo uma vez por segundo.
     */
    public static function heartbeat(string $runId, bool $force = false): void
    {
        $now = microtime(true);
        if (!$force && isset(self::$lastBeat[$runId]) && ($now - self::$lastBeat[$runId]) < 1.0) {
            return;
        }
        self::$lastBeat[$runId] = $now;
        @file_put_contents(self::heartbeatFile($runId), (string) time());
    }

    public function emit(string $type, array $data = []): void
    {
        $this->seq++;
        $event = [
            'seq' => $this->seq,
            'type' => $type,
            'ts' => now_ms(),
            'data' => $data === [] ? new \stdClass() : $data,
        ];
        $line = json_encode(
            $event,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($line === false) {
            $line = '{"seq":' . $this->seq . ',"type":"' . $type . '","data":{}}';
        }
        @file_put_contents(self::path($this->runId), $line . "\n", FILE_APPEND | LOCK_EX);
        self::heartbeat($this->runId);
    }

    /** @return list<array<string,mixed>> */
    public static function readAll(string $runId): array
    {
        $file = self::path($runId);
        if (!is_file($file)) {
            return [];
        }
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            return [];
        }
        $events = [];
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (is_array($decoded) && isset($decoded['seq'], $decoded['type'])) {
                $events[] = $decoded;
            }
        }
        return $events;
    }

    /** @return list<array<string,mixed>> */
    public static function readAfter(string $runId, int $afterSeq): array
    {
        $out = [];
        foreach (self::readAll($runId) as $event) {
            if ((int) $event['seq'] > $afterSeq) {
                $out[] = $event;
            }
        }
        return $out;
    }

    /** Remove arquivos de execuções antigas. */
    public static function cleanup(int $days = 7): void
    {
        if (!is_dir(RUNS_PATH)) {
            return;
        }
        $limit = time() - $days * 86400;
        $entries = @scandir(RUNS_PATH) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '.gitkeep') {
                continue;
            }
            $file = RUNS_PATH . '/' . $entry;
            if (is_file($file) && @filemtime($file) < $limit) {
                @unlink($file);
            }
        }
    }
}
