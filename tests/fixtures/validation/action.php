<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Tests\Fixture\CreateUser;

return Endpoint::post('/action', CreateUser::class);
