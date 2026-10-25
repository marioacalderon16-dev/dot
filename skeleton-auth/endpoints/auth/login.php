<?php

declare(strict_types=1);

use App\Actions\Login;
use Dot\Endpoint;

return Endpoint::post('/auth/login', Login::class)
    ->group('public');
