<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Db\Db;
use Dot\Http\Response;

/** @var Db $db */
return Endpoint::post('/orders', function (array $in) use ($db): Response {
    $db->run('INSERT INTO hits (n) VALUES (1)');
    return Response::created(['qty' => $in['qty'], 'n' => $db->table('hits')->count()], ['Location' => '/orders/9']);
})->group('authenticated')->idempotent()->mcp('Crea un pedido', 'Crear', 'create_order')->expects(['qty' => 'required|integer|min:1']);
