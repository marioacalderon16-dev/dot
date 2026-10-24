<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Db\Db;
use Dot\Http\Request;

/** @var Db $db */
return Endpoint::post('/notes', function (array $in, Request $r) use ($db): array {
    $db->run('INSERT INTO hits (n) VALUES (1)');
    return ['user' => $r->user()?->id, 'n' => $db->table('hits')->count()];
})->group('authenticated')->idempotent();
