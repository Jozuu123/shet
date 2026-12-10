<?php
// Zero-dependency test harness for banking-sim (no Composer needed on XAMPP).
declare(strict_types=1);

$GLOBALS['__tests'] = [];

function test(string $name, callable $fn): void { $GLOBALS['__tests'][] = [$name, $fn]; }

function assert_true($cond, string $msg = 'expected true'): void {
    if (!$cond) throw new AssertionError($msg);
}
function assert_eq($expected, $actual, string $msg = ''): void {
    if ($expected !== $actual) {
        throw new AssertionError(($msg ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function assert_throws(callable $fn, string $class = Throwable::class): void {
    try { $fn(); } catch (Throwable $e) {
        if ($e instanceof $class) return;
        throw new AssertionError("expected $class, got " . get_class($e) . ': ' . $e->getMessage());
    }
    throw new AssertionError("expected $class, nothing thrown");
}

/** Runs all registered tests; returns [passed, failed]. */
function run_tests(string $label): array {
    $pass = 0; $fail = 0;
    foreach ($GLOBALS['__tests'] as [$name, $fn]) {
        try { $fn(); $pass++; echo "  ok   $label :: $name\n"; }
        catch (Throwable $e) { $fail++; echo "  FAIL $label :: $name — " . $e->getMessage() . "\n"; }
    }
    $GLOBALS['__tests'] = [];
    return [$pass, $fail];
}
