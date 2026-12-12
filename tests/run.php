<?php

declare(strict_types=1);

// php tests/run.php [filtro]: corre cada test_* de tests/*Test.php.
require __DIR__ . '/bootstrap.php';

$filter = $argv[1] ?? '';
foreach (glob(__DIR__ . '/*Test.php') ?: [] as $file) {
    require $file;
}

$failed = 0;
$ran = 0;
foreach (get_defined_functions()['user'] as $fn) {
    if (!str_starts_with($fn, 'test_') || ($filter !== '' && !str_contains($fn, strtolower($filter)))) {
        continue;
    }
    $ran++;
    try {
        $fn();
        echo "ok   $fn\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL $fn: " . $e->getMessage() . "\n     " . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    }
}
printf("\n%d tests, %d comprobaciones, %d fallidos (PHP %s)\n", $ran, Check::$asserts, $failed, PHP_VERSION);
exit($failed === 0 && $ran > 0 ? 0 : 1);
