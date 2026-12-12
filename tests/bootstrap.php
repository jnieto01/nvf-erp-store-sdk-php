<?php

declare(strict_types=1);

// Sin Composer: carga las clases de src/ por su namespace.
spl_autoload_register(static function (string $class): void {
    $prefix = 'NvfErp\\StoreSdk\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

/** Un runner mínimo: cada función test_* es un caso; check() falla con su mensaje. */
final class Check
{
    public static int $asserts = 0;
}

function check(bool $ok, string $what): void
{
    Check::$asserts++;
    if (!$ok) {
        throw new RuntimeException($what);
    }
}

function same(mixed $expected, mixed $got, string $what): void
{
    check($expected === $got, $what . ': se esperaba ' . var_export($expected, true) . ', llegó ' . var_export($got, true));
}

/** @param class-string<Throwable> $class */
function throws(string $class, callable $fn, string $what): Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        check($e instanceof $class, "$what: se esperaba $class, llegó " . $e::class . ' (' . $e->getMessage() . ')');
        return $e;
    }
    check(false, "$what: se esperaba $class y no se lanzó nada");
    throw new LogicException('unreachable');
}
