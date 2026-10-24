<?php

declare(strict_types=1);

use Dot\Auth\User;
use Dot\Endpoint;
use Dot\Fail;
use Dot\Http\Request;
use Dot\Tests\Fixture\CreateUser;

return Endpoint::post('/guarded', fn (array $input) => $input)
    ->group('authenticated')
    ->guard(fn (User $u, Request $r) => $u->claim('ok') === true)
    ->through(fn () => throw Fail::with(418, 'through'))
    ->expects(['name' => 'required|string']);
