<?php
/**
 * Página única da interface (SPA em JS puro, sem build).
 */

declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

$assetVersion = (string) max(
    (int) (@filemtime(APP_ROOT . '/assets/app.css') ?: 1),
    (int) (@filemtime(APP_ROOT . '/assets/app.js') ?: 1)
);

require APP_ROOT . '/views/app.php';
