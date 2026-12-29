<?php
/**
 * Front controller da API JSON: api.php?action=...
 */

declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

App\Controllers\ApiController::handle();
