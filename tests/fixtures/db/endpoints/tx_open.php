<?php

declare(strict_types=1);

use Dot\Endpoint;

/** @var \Dot\Db\Db $db */
return Endpoint::post('/tx', function () use ($db): array {
    $db->raw('BEGIN');
    return ['inserted' => $db->table('users')->insert(['email' => 'tx@x.co'])];
})
    ->group('public');
