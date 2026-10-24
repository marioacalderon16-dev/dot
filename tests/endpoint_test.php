<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Tests\T;

return [
    'las fábricas ponen el método' => function (): void {
        $f = fn () => null;
        $methods = array_map(fn (Endpoint $e) => $e->method, [
            Endpoint::get('/', $f), Endpoint::post('/', $f), Endpoint::put('/', $f), Endpoint::patch('/', $f), Endpoint::delete('/', $f),
        ]);
        T::same(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $methods);
    },
    'extrae los params' => fn () => T::same(['post', 'id'], Endpoint::get('/posts/{post}/comments/{id}', fn () => null)->params()),
    'with clona con meta' => function (): void {
        $e = Endpoint::get('/', fn () => null);
        $e2 = $e->with('summary', 'Inicio');
        T::same([[], ['summary' => 'Inicio']], [$e->meta, $e2->meta]);
    },
];
