<?php
/**
 * Bootstrap da aplicação: constantes, autoload, configuração e helpers.
 */

declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_PATH', APP_ROOT . '/app');
define('STORAGE_PATH', APP_ROOT . '/storage');
define('RUNS_PATH', STORAGE_PATH . '/runs');

if (!is_dir(RUNS_PATH)) {
    @mkdir(RUNS_PATH, 0777, true);
}
if (!is_dir(STORAGE_PATH . '/logs')) {
    @mkdir(STORAGE_PATH . '/logs', 0777, true);
}

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', STORAGE_PATH . '/logs/php-error.log');

date_default_timezone_set('America/Sao_Paulo');

/** @var array|null $GLOBALS['__oc_config'] */
$GLOBALS['__oc_config'] = require APP_ROOT . '/config/config.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = APP_PATH . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require APP_PATH . '/Support/helpers.php';

App\Core\Settings::boot(app_config());
