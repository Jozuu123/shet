<?php
/**
 * Tier 2 bootstrap: autoloader, config, error handling, session and CSRF.
 * Every public/*.php entry point requires this file first.
 */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    foreach (['core', 'modules'] as $dir) {
        $file = APP_ROOT . "/app/$dir/$class.php";
        if (is_file($file)) { require $file; return; }
    }
});

Config::load(require APP_ROOT . '/app/config/config.php');

if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
    error_reporting(E_ALL);
    set_exception_handler([ErrorHandler::class, 'handle']);
    set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
        throw new ErrorException($msg, 0, $no, $file, $line);
    });
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'");

    Session::start();
    // Every state-changing request must carry a valid CSRF token (CLAUDE.md rule 2).
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        Csrf::verifyOrDie();
    }
}
