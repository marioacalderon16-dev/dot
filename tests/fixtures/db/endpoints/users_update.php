<?php

declare(strict_types=1);

use Dot\Endpoint;

/** @var \Dot\Db\Db $db */
return Endpoint::patch('/users/{id}', fn (array $input) => ['updated' => $db->table('users')->where('id', $input['id'])->update($input)])
    ->expects(['id' => 'required|integer', 'email' => 'required|email|unique:users,email,id'])
    ->group('public');
