<?php

declare(strict_types=1);

use Dot\Auth\User;
use Dot\Endpoint;
use Dot\Fail;
use Dot\Http\Request;
use Dot\Tests\Fixture\CreateUser;

return Endpoint::get('/a', fn () => null)->group('public')->guard(fn (User $u, Request $r) => true);
