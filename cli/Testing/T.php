<?php

declare(strict_types=1);

namespace Dot\Cli\Testing;

/** Aserciones mínimas para los tests del framework y de los proyectos: cada fallo lanza Failure. */
final class T
{
    public static function true(bool $condition, string $message = 'se esperaba verdadero'): void
    {
        if (!$condition) {
            throw new Failure($message);
        }
    }

    public static function same(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            $detail = 'esperado ' . var_export($expected, true) . ', obtenido ' . var_export($actual, true);
            throw new Failure($message === '' ? $detail : "$message: $detail");
        }
    }

    /** @param class-string<\Throwable> $class */
    public static function throws(string $class, callable $fn): \Throwable
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if ($e instanceof $class) {
                return $e;
            }
            throw new Failure("se esperaba $class, se lanzó " . $e::class . ': ' . $e->getMessage());
        }
        throw new Failure("se esperaba $class y no se lanzó nada");
    }
}
