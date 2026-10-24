<?php

declare(strict_types=1);

use Dot\Auth\User;
use Dot\Endpoint;
use Dot\Fail;
use Dot\Http\Request;
use Dot\Tests\Fixture\CreateUser;

return Endpoint::post('/action', CreateUser::class)->group('authenticated');
