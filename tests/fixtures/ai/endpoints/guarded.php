<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Auth\User;
use Dot\Fail;

return Endpoint::post('/guarded', fn (array $in) => $in)->group('authenticated')
    ->guard(fn (User $u) => $u->claim('ok') === true)
    ->through(fn () => throw Fail::with(418, 'through'))
    ->mcp('Protegida');
