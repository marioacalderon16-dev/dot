<?php

declare(strict_types=1);

use Dot\Http\Request;
use Dot\Kernel;

require dirname(__DIR__) . '/vendor/autoload.php';

$kernel = Kernel::boot(dirname(__DIR__), debug: getenv('APP_DEBUG') === '1');

if (!function_exists('frankenphp_handle_request')) {
    $kernel->handle(Request::fromGlobals())->emit();
    return;
}

// Modo worker de FrankenPHP: el kernel y la tabla de rutas viven entre peticiones.
$handler = static fn () => $kernel->handle(Request::fromGlobals())->emit();
$max = (int) ($_SERVER['MAX_REQUESTS'] ?? 0);
for ($n = 0; $max === 0 || $n < $max; $n++) {
    $keep = frankenphp_handle_request($handler);
    if ($n % 100 === 99) {
        gc_collect_cycles();
    }
    if (!$keep) {
        break;
    }
}
