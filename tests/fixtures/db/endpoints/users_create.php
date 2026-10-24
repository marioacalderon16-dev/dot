<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Http\Response;

/** @var \Dot\Db\Db $db */
return Endpoint::post('/users', fn (array $input) => Response::created($db->table('users')->insertReturning($input, 'id, name')))
    ->expects(['email' => 'required|email|unique:users,email', 'name' => 'string'])
    ->group('public');
