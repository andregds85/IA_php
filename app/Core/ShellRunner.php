<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Executa comandos de shell capturando stdout+stderr com timeout e kill da árvore de processos.
 */
final class ShellRunner
{
    private const CAPTURE_LIMIT = 200000;

    /**
     * @return array{exit_code:int, output:string, timed_out:bool}
     */
    public static function run(string $command, string $cwd, int $timeout): array
    {
        $isWindows = PHP_OS_FAMILY === 'Windows';
        $tmpOut = null;
        $tmpErr = null;

        if ($isWindows) {
            // Em Windows, pipes de proc_open bloqueiam mesmo em modo não bloqueante e
            // stream_select() ignora o timeout. Por isso a saída vai para arquivos
            // temporários, que podem ser lidos/lidos de novo sem travar.
            $base = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'oc_cmd_' . bin2hex(random_bytes(8));
            $tmpOut = $base . '.out';
            $tmpErr = $base . '.err';
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['file', $tmpOut, 'w'],
                2 => ['file', $tmpErr, 'w'],
            ];
            // A forma string do proc_open entrega o comando ao cmd.exe /c (COMSPEC),
            // preservando aspas, pipes e redirecionamentos digitados pelo usuário.
            $proc = @proc_open($command, $descriptors, $pipes, $cwd);
        } else {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = @proc_open(['/bin/sh', '-c', $command], $descriptors, $pipes, $cwd);
        }

        if (!is_resource($proc)) {
            if ($tmpOut !== null) {
                @unlink($tmpOut);
                @unlink($tmpErr);
            }
            throw new RuntimeException('Não foi possível iniciar o processo (proc_open falhou).');
        }

        fclose($pipes[0]);
        if (!$isWindows) {
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
        }

        $output = '';
        $dropped = 0;
        $timedOut = false;
        $exitCode = -1;
        $startedAt = microtime(true);

        $append = static function (string $chunk) use (&$output, &$dropped): void {
            $room = self::CAPTURE_LIMIT - strlen($output);
            if ($room > 0) {
                $output .= substr($chunk, 0, $room);
                $chunk = strlen($chunk) > $room ? substr($chunk, $room) : '';
            }
            if ($chunk !== '') {
                $dropped += strlen($chunk);
            }
        };

        if ($isWindows) {
            // Windows: apenas acompanha o processo até terminar ou estourar o tempo.
            while (true) {
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    $exitCode = (int) $status['exitcode'];
                    break;
                }
                if (microtime(true) - $startedAt > $timeout) {
                    $timedOut = true;
                    $pid = (int) ($status['pid'] ?? 0);
                    if ($pid > 0) {
                        @exec('taskkill /F /T /PID ' . $pid . ' >NUL 2>&1');
                    }
                    // Dá um instante para o cmd.exe e os filhos liberarem os arquivos.
                    usleep(180000);
                    $status = proc_get_status($proc);
                    if (!$status['running']) {
                        $exitCode = (int) $status['exitcode'];
                    }
                    break;
                }
                usleep(20000);
            }

            // Garante que o processo foi encerrado antes de ler os arquivos.
            @proc_close($proc);
            clearstatcache(true, $tmpOut);
            clearstatcache(true, $tmpErr);
            $append((string) @file_get_contents($tmpOut));
            $append((string) @file_get_contents($tmpErr));
            @unlink($tmpOut);
            @unlink($tmpErr);
        } else {
            while (true) {
                $read = [];
                if (!feof($pipes[1])) {
                    $read[] = $pipes[1];
                }
                if (!feof($pipes[2])) {
                    $read[] = $pipes[2];
                }
                if ($read) {
                    $write = null;
                    $except = null;
                    @stream_select($read, $write, $except, 0, 200000);
                    foreach ($read as $stream) {
                        $chunk = stream_get_contents($stream);
                        if ($chunk !== false && $chunk !== '') {
                            $append($chunk);
                        }
                    }
                } else {
                    usleep(30000);
                }

                $status = proc_get_status($proc);
                if (!$status['running']) {
                    $exitCode = (int) $status['exitcode'];
                    foreach ([1, 2] as $i) {
                        $rest = stream_get_contents($pipes[$i]);
                        if ($rest !== false && $rest !== '') {
                            $append($rest);
                        }
                    }
                    break;
                }
                if (microtime(true) - $startedAt > $timeout) {
                    $timedOut = true;
                    @proc_terminate($proc, 9);
                    usleep(150000);
                    break;
                }
            }

            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    @fclose($pipe);
                }
            }
            $closeCode = @proc_close($proc);
            if (!$timedOut && $exitCode < 0 && $closeCode >= 0) {
                $exitCode = $closeCode;
            }
        }

        if ($dropped > 0) {
            $output .= "\n... [{$dropped} bytes de saída descartados]";
        }

        if ($output !== '' && !mb_check_encoding($output, 'UTF-8')) {
            $converted = @mb_convert_encoding($output, 'UTF-8', 'Windows-1252');
            if ($converted !== false) {
                $output = $converted;
            }
        }

        return [
            'exit_code' => $exitCode,
            'output' => $output,
            'timed_out' => $timedOut,
        ];
    }
}
