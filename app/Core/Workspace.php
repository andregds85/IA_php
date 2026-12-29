<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Representa a pasta de trabalho de uma sessão e garante que nenhuma
 * ferramenta acesse caminhos fora dela (sandbox por realpath).
 */
final class Workspace
{
    private string $root;

    public function __construct(string $root)
    {
        $real = realpath($root);
        if ($real === false || !is_dir($real)) {
            throw new RuntimeException('Pasta de trabalho não encontrada: ' . $root);
        }
        $this->root = self::clean($real);
    }

    public function root(): string
    {
        return $this->root;
    }

    public function basename(): string
    {
        $parts = explode('/', $this->root);
        return (string) end($parts);
    }

    /**
     * Caminho relativo (com barras '/') de um arquivo dentro do workspace.
     */
    public function relative(string $absolute): string
    {
        $rel = path_relative_to($absolute, $this->root);
        return $rel ?? self::clean($absolute);
    }

    /**
     * Resolve um caminho informado pelo modelo para um caminho absoluto seguro.
     *
     * @throws RuntimeException quando o caminho sai do workspace ou não existe (se $mustExist).
     */
    public function resolve(string $path, bool $mustExist = false): string
    {
        if (str_contains($path, "\0")) {
            throw new RuntimeException('Caminho inválido.');
        }
        $original = $path;
        $path = str_replace('\\', '/', trim($path));
        if ($path === '') {
            $path = '.';
        }

        $isAbsolute = (bool) preg_match('#^[A-Za-z]:/#', $path);
        if (PHP_OS_FAMILY !== 'Windows' && str_starts_with($path, '/')) {
            $isAbsolute = true;
        }
        if (!$isAbsolute) {
            $path = ltrim($path, '/');
            $candidate = $this->normalize($this->root . '/' . $path);
        } else {
            $candidate = $this->normalize($path);
        }

        if (!$this->isInside($candidate)) {
            throw new RuntimeException('Acesso negado: o caminho "' . $original . '" está fora do workspace.');
        }

        $exists = @file_exists($candidate) || is_link($candidate);
        if ($exists) {
            $real = realpath($candidate);
            if ($real === false) {
                throw new RuntimeException('Caminho inválido: ' . $original);
            }
            $real = self::clean($real);
            if (!$this->isInside($real)) {
                throw new RuntimeException('Acesso negado: o caminho "' . $original . '" aponta para fora do workspace.');
            }
            return $real;
        }

        if ($mustExist) {
            throw new RuntimeException('Arquivo ou pasta não encontrado: ' . $original);
        }

        // Caminho ainda não existe: valida o ancestral existente mais próximo (protege contra links simbólicos).
        $probe = dirname($candidate);
        while ($probe !== '' && !@file_exists($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }
            $probe = $parent;
        }
        $realProbe = realpath($probe);
        if ($realProbe === false || !$this->isInside(self::clean($realProbe))) {
            throw new RuntimeException('Acesso negado: o caminho "' . $original . '" está fora do workspace.');
        }

        return $candidate;
    }

    public function isInside(string $absolute): bool
    {
        $abs = self::clean($absolute);
        $caseInsensitive = PHP_OS_FAMILY === 'Windows';
        $a = $caseInsensitive ? mb_strtolower($abs) : $abs;
        $r = $caseInsensitive ? mb_strtolower($this->root) : $this->root;
        if ($a === $r) {
            return true;
        }
        $prefix = str_ends_with($r, '/') ? $r : $r . '/';
        return str_starts_with($a, $prefix);
    }

    /**
     * Verifica se $path (já existente) está dentro de $root (ambos resolvidos via realpath).
     */
    public static function contains(string $root, string $path): bool
    {
        $realRoot = realpath($root);
        $realPath = realpath($path);
        if ($realRoot === false || $realPath === false) {
            return false;
        }
        $r = self::clean($realRoot);
        $p = self::clean($realPath);
        $caseInsensitive = PHP_OS_FAMILY === 'Windows';
        if ($caseInsensitive) {
            $r = mb_strtolower($r);
            $p = mb_strtolower($p);
        }
        if ($p === $r) {
            return true;
        }
        $prefix = str_ends_with($r, '/') ? $r : $r . '/';
        return str_starts_with($p, $prefix);
    }

    public static function clean(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $path = preg_replace('#/+#', '/', $path) ?? $path;
        if (strlen($path) > 1 && !preg_match('#^[A-Za-z]:/$#', $path)) {
            $path = rtrim($path, '/');
        }
        return $path;
    }

    /**
     * Normaliza lexicalmente um caminho absoluto (resolve '.' e '..').
     */
    private function normalize(string $absolute): string
    {
        $absolute = str_replace('\\', '/', $absolute);
        $prefix = '';
        if (preg_match('#^([A-Za-z]:)/#', $absolute, $m)) {
            $prefix = $m[1] . '/';
            $rest = substr($absolute, strlen($m[0]));
        } elseif (str_starts_with($absolute, '/')) {
            $prefix = '/';
            $rest = ltrim($absolute, '/');
        } else {
            $rest = $absolute;
        }
        $parts = [];
        foreach (explode('/', $rest) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }
        return $prefix . implode('/', $parts);
    }
}
