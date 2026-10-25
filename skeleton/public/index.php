<?php

declare(strict_types=1);

use Dot\Env;
use Dot\Http\Request;
use Dot\Kernel;

$root = dirname(__DIR__);
require "$root/vendor/autoload.php";

// El entorno real gana a .env, como en Kernel::boot. Fuera de debug, ningún error sale al cliente.
$debug = (getenv('APP_DEBUG') ?: (Env::read("$root/.env")['APP_DEBUG'] ?? '0')) === '1';
ini_set('display_errors', $debug ? '1' : '0');

$kernel = Kernel::boot($root, debug: $debug);

// FrankenPHP define frankenphp_handle_request() también en modo clásico; solo el worker trae FRANKENPHP_WORKER.
if (getenv('FRANKENPHP_WORKER') !== '1' || !function_exists('frankenphp_handle_request')) {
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
