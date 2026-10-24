<?php

declare(strict_types=1);

use Dot\Endpoint;

/** @var \Dot\Db\Db $db */
return Endpoint::post('/users/raw', fn (array $input) => ['inserted' => $db->table('users')->insert($input)])
    ->group('public');
