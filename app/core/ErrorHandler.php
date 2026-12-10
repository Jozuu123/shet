<?php
declare(strict_types=1);

/** Logs details server-side; shows a generic message (never DB errors, CLAUDE.md rule 8). */
final class ErrorHandler
{
    public static function handle(Throwable $e): void
    {
        if ($e instanceof AccessDenied) {
            if (!headers_sent()) http_response_code(403);
            View::errorPage(403, 'Access denied', 'You do not have permission to access this resource.');
            return;
        }
        $id = bin2hex(random_bytes(4));
        self::log("[$id] " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
        if (!headers_sent()) http_response_code(500);
        View::errorPage(500, 'Something went wrong', "The request could not be completed. Reference: $id");
    }

    public static function log(string $msg): void
    {
        $dir = Config::get('log_dir');
        if ($dir && (is_dir($dir) || @mkdir($dir, 0700, true))) {
            @file_put_contents("$dir/app.log", '[' . date('c') . "] $msg\n", FILE_APPEND | LOCK_EX);
        }
    }
}
