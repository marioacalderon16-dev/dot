<?php

declare(strict_types=1);

use Dot\Cli\Testing\T;
use Dot\Http\Request;
use Dot\Kernel;

$kernel = Kernel::boot(dirname(__DIR__), debug: true);

return [
    'GET /health responde ok' => function () use ($kernel): void {
        $response = $kernel->handle(Request::create('GET', '/health'));
        T::same(200, $response->status);
        T::same(['ok' => true], $response->data());
    },
];
