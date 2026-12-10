<?php
declare(strict_types=1);

/**
 * Simulated SMS gateway. There is no real phone delivery in this simulation, so each one-time code is
 * appended to a server-side outbox file (inside storage/, which Apache denies). Whoever operates the
 * simulation reads it with `php tools/outbox.php <username>`; it never reaches the requesting browser
 * unless Config 'otp_onscreen' is on.
 */
final class SimSms
{
    public static function deliver(int $userId, string $purpose, string $code): void
    {
        $file = (string)Config::get('sms_outbox', APP_ROOT . '/storage/sim_sms/outbox.log');
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('SMS outbox directory cannot be created');
        }
        $user = (string)(Db::value('SELECT username FROM users WHERE id = ?', [$userId]) ?? '');
        $line = json_encode(['at' => Clock::sql(), 'user_id' => $userId, 'user' => $user, 'purpose' => $purpose, 'code' => $code],
            JSON_UNESCAPED_SLASHES) . "
";
        if (file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('SMS outbox is not writable');
        }
    }
}
