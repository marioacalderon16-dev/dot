<?php

declare(strict_types=1);

use Dot\Db\Db;
use Dot\Endpoint;

/** @var Db $db */
return Endpoint::post('/carts/{id}/lines', function (array $in) use ($db): array {
    $db->run('INSERT INTO hits (n) VALUES (1)');
    return ['cart' => $in['id'], 'n' => $db->table('hits')->count()];
})->group('authenticated')->idempotent();
