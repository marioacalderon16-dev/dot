<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Tests\Fixture\CountUsers;

return Endpoint::get('/count', CountUsers::class)
    ->group('public');
