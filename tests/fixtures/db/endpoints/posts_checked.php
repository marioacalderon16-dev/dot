<?php

declare(strict_types=1);

use Dot\Endpoint;

/** @var \Dot\Db\Db $db */
return Endpoint::post('/posts/checked', fn (array $input) => ['inserted' => $db->table('posts')->insert($input)])
    ->expects(['user_id' => 'required|integer|exists:users,id', 'title' => 'string'])
    ->group('public');
