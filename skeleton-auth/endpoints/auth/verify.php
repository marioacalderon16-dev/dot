<?php

declare(strict_types=1);

use App\Actions\VerifyEmail;
use Dot\Endpoint;

return Endpoint::post('/auth/verify', VerifyEmail::class)
    ->group('public');
