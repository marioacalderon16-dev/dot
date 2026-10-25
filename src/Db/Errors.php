<?php

declare(strict_types=1);

namespace Dot\Db;

use Dot\Fail;

/** Traducción de errores PDO: UNIQUE/FK → 409, NOT NULL/CHECK → 422, conexión → 503. */
final class Errors
{
    public static function translate(\PDOException $e, bool $pg): \Throwable
    {
        [$state, $msg] = [self::state($e), $e->getMessage()];
        $sqlite = fn (string $re): bool => $state === '23000' && preg_match($re, $msg) === 1;
        if ($pg ? in_array($state, ['23505', '23503'], true) : $sqlite('~UNIQUE|FOREIGN KEY~')) {
            return Fail::conflict('Conflict');
        }
        if ($pg ? in_array($state, ['23502', '23514'], true) : $sqlite('~NOT NULL|CHECK constraint~')) {
            return new Fail(422, 'invalid', 'Unprocessable Content');
        }
        // SQLite con otra escritura en curso (busy_timeout agotado o interbloqueo): conflicto, reintentable
        if (!$pg && preg_match('~database (table )?is locked|SQLITE_BUSY~i', $msg) === 1) {
            return new Fail(409, 'conflict', 'Conflict', headers: ['retry-after' => '1'], previous: $e);
        }
        return $e;
    }

    public static function lost(\PDOException $e): bool
    {
        $state = self::state($e);
        return str_starts_with($state, '08') || in_array($state, ['57P01', '57P02', '57P03'], true)
            || str_contains($e->getMessage(), 'server closed the connection');
    }

    public static function state(\PDOException $e): string
    {
        $state = $e->errorInfo[0] ?? null;
        return is_string($state) ? $state : (string) $e->getCode();
    }

    public static function unavailable(string $cause): Fail
    {
        return new Fail(503, 'database_unavailable', 'Database unavailable', previous: new \RuntimeException($cause));
    }

    public static function host(string $dsn, string $driver): string
    {
        return preg_match('~host=([^;]+)~', $dsn, $m) === 1 ? $m[1] : $driver;
    }
}
