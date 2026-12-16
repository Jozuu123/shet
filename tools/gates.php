<?php
/**
 * Tiered gate runner for banking-sim.
 *   php tools/gates.php 1     # lint + forbidden-pattern scan
 *   php tools/gates.php 2     # tiers 1-2 (unit)
 *   php tools/gates.php 3     # tiers 1-3 (integration; needs local MySQL test DB)
 *   php tools/gates.php 4     # tiers 1-4 (acceptance over HTTP; needs Apache running)
 * Exit code 0 = all requested tiers green.
 * Env: BANKSIM_TEST_DSN, BANKSIM_TEST_USER, BANKSIM_TEST_PASS, BANKSIM_BASE_URL
 * Each one left unset falls back to the standard local XAMPP value below. The DSN default is the
 * throwaway banking_sim_test database (rebuilt before every integration test), never banking_sim.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$max  = (int)($argv[1] ?? 1);
$ok   = true;

foreach ([
    'BANKSIM_TEST_DSN'  => 'mysql:host=127.0.0.1;dbname=banking_sim_test;charset=utf8mb4',
    'BANKSIM_TEST_USER' => 'root',
    'BANKSIM_BASE_URL'  => 'http://localhost/banking-sim/public',
] as $name => $default) {
    if (getenv($name) === false || getenv($name) === '') putenv("$name=$default");
}

function php_files(string $dir): array {
    if (!is_dir($dir)) return [];
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) if ($f->getExtension() === 'php') $out[] = $f->getPathname();
    sort($out);
    return $out;
}

function header_line(string $t): void { echo "\n== $t ==\n"; }

// ---------- Tier 1: lint + forbidden patterns ----------
header_line('Tier 1: php -l + forbidden patterns');
$srcDirs = ['app', 'public', 'tests', 'tools'];
$files = [];
foreach ($srcDirs as $d) $files = array_merge($files, php_files("$root/$d"));
$lintFail = 0;
foreach ($files as $f) {
    $out = []; $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($f) . ' 2>&1', $out, $code);
    if ($code !== 0) { $lintFail++; echo '  LINT ' . implode(' ', $out) . "\n"; }
}
echo '  linted ' . count($files) . " file(s), $lintFail error(s)\n";

// Patterns that violate CLAUDE.md rules. Scanned in app/ and public/ only.
$forbidden = [
    '/\bmysqli_/'                                   => 'use PDO, not mysqli',
    '/->(query|exec)\s*\(\s*["\'][^"\']*\$/'        => 'interpolated SQL; use prepared statements',
    '/->(query|exec)\s*\([^)]*\.\s*\$/'             => 'concatenated SQL; use prepared statements',
    '/\bmd5\s*\(|\bsha1\s*\(/'                      => 'weak hash; use password_hash',
    '/\becho\s+\$_(GET|POST|REQUEST|COOKIE)/'       => 'unescaped request echo',
    '/\(float\)\s*\$\w*(amount|balance|fee)/i'      => 'float money; use bcmath strings',
    '/\bfloatval\s*\(\s*\$\w*(amount|balance|fee)/i'=> 'float money; use bcmath strings',
    '#https?://(cdn\.|cdnjs\.|unpkg\.|code\.jquery)#' => 'external CDN; vendor assets locally',
    '/\brand\s*\(|\bmt_rand\s*\(/'                  => 'insecure RNG; use random_int',
    '/UPDATE\s+audit_logs|DELETE\s+FROM\s+audit_logs/i' => 'audit log must be append-only',
];
$patFail = 0;
$scan = array_merge(php_files("$root/app"), php_files("$root/public"));
foreach ($scan as $f) {
    foreach (file($f) as $n => $line) {
        foreach ($forbidden as $re => $why) {
            if (preg_match($re, $line)) {
                $patFail++;
                echo '  RULE ' . substr($f, strlen($root) + 1) . ':' . ($n + 1) . " — $why\n";
            }
        }
    }
}
// Every public entry point must load the bootstrap (CSRF on POST) and, unless it is a
// pre-login page, call an Rbac guard server-side (CLAUDE.md rule 2).
$preLogin = ['index.php', 'login.php', 'otp.php', 'logout.php', 'register.php', 'forgot_password.php'];
foreach (glob("$root/public/*.php") ?: [] as $f) {
    $src = file_get_contents($f);
    $name = basename($f);
    if (!str_contains($src, "require __DIR__ . '/../app/bootstrap.php'")) { $patFail++; echo "  RULE public/$name — missing bootstrap (CSRF/session)\n"; }
    if (!in_array($name, $preLogin, true) && !preg_match('/Rbac::require(Login)?\(/', $src)) { $patFail++; echo "  RULE public/$name — no Rbac::require guard\n"; }
}
echo '  scanned ' . count($scan) . " app/public file(s), $patFail rule hit(s)\n";
if ($lintFail || $patFail) $ok = false;

// ---------- Tier 2/3/4: test suites ----------
function run_suite(string $root, string $dir, string $label): bool {
    require_once "$root/tests/lib.php";
    $files = glob("$root/tests/$dir/*.php") ?: [];
    if (!$files) { echo "  (no $label tests yet)\n"; return true; }
    $p = 0; $f = 0;
    foreach ($files as $file) {
        require $file;
        [$a, $b] = run_tests(basename($file));
        $p += $a; $f += $b;
    }
    echo "  $label: $p passed, $f failed\n";
    return $f === 0;
}

if ($ok && $max >= 2) {
    header_line('Tier 2: unit');
    $ok = run_suite($root, 'unit', 'unit') && $ok;
}
if ($ok && $max >= 3) {
    header_line('Tier 3: integration (MySQL test DB)');
    if (!getenv('BANKSIM_TEST_DSN')) {
        echo "  BANKSIM_TEST_DSN not set (e.g. mysql:host=127.0.0.1;dbname=banking_sim_test;charset=utf8mb4)\n";
        $ok = false;
    } else {
        $ok = run_suite($root, 'integration', 'integration') && $ok;
    }
}
if ($ok && $max >= 4) {
    header_line('Tier 4: acceptance (HTTP)');
    if (!getenv('BANKSIM_BASE_URL')) {
        echo "  BANKSIM_BASE_URL not set (e.g. http://localhost/banking-sim/public)\n";
        $ok = false;
    } else {
        $ok = run_suite($root, 'acceptance', 'acceptance') && $ok;
    }
}

echo "\n" . ($ok ? "GATES GREEN (tiers 1-$max)" : "GATES RED") . "\n";
exit($ok ? 0 : 1);
