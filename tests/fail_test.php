<?php

declare(strict_types=1);

use Dot\Fail;
use Dot\Cli\Testing\T;

$shape = fn (Fail $f): array => [$f->status, $f->error, $f->getMessage(), $f->details];

return [
    'forbidden' => fn () => T::same([403, 'forbidden', 'Forbidden', []], $shape(Fail::forbidden())),
    'conflict' => fn () => T::same([409, 'conflict', 'Ya existe', ['id' => 1]], $shape(Fail::conflict('Ya existe', ['id' => 1]))),
    'invalid' => function () use ($shape): void {
        $errors = ['email' => ['El campo email debe ser un email válido']];
        T::same([422, 'invalid', 'Los datos enviados no son válidos', $errors], $shape(Fail::invalid($errors)));
        T::throws(InvalidArgumentException::class, fn () => Fail::invalid([]));
    },
    'with usa el código del mapa o http_N' => function () use ($shape): void {
        T::same([429, 'too_many_requests', 'Despacio', ['retry' => 5]], $shape(Fail::with(429, 'Despacio', ['retry' => 5])));
        T::same([418, 'http_418', 'Tetera', []], $shape(Fail::with(418, 'Tetera')));
    },
];
