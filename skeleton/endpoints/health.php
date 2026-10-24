<?php

declare(strict_types=1);

use Dot\Endpoint;

/** @var \Dot\Db\Db $db */

return Endpoint::get('/health', fn () => ['ok' => true])
    ->group('public');
