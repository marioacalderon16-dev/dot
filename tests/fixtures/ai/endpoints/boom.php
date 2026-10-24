<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Db\Db;

/** @var Db $db */
return Endpoint::post('/boom', function () use ($db): never {
    $db->run('INSERT INTO hits (n) VALUES (1)');
    throw new RuntimeException('boom');
})->group('authenticated')->idempotent();
