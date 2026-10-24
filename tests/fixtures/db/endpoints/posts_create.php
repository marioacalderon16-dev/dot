<?php

declare(strict_types=1);

use Dot\Endpoint;

/** @var \Dot\Db\Db $db */
return Endpoint::post('/posts', fn (array $input) => ['inserted' => $db->table('posts')->insert($input)])
    ->group('public');
