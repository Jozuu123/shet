<?php
/**
 * Simulated SMS outbox reader (CLI only). One-time codes are never shown in the browser unless
 * 'otp_onscreen' is on; this is the simulation's "phone".
 *
 *   php tools/outbox.php              # last 10 messages
 *   php tools/outbox.php customer     # latest messages for one username
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';

$file = (string)Config::get('sms_outbox');
$user = $argv[1] ?? null;
if (!is_file($file)) { fwrite(STDOUT, "Outbox is empty.\n"); exit(0); }
$rows = [];
foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $m = json_decode($line, true);
    if (is_array($m) && ($user === null || ($m['user'] ?? '') === $user)) $rows[] = $m;
}
if (!$rows) { fwrite(STDOUT, $user ? "No messages for $user.\n" : "Outbox is empty.\n"); exit(0); }
$labels = ['login' => 'sign-in', 'password_reset' => 'password reset', 'pin_reset' => 'PIN reset'];
foreach (array_slice($rows, -10) as $m) {
    printf("%s  to %-20s %-15s code %s\n", $m['at'], $m['user'], $labels[$m['purpose']] ?? $m['purpose'], $m['code']);
}
