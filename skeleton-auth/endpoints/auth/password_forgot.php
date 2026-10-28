<?php

declare(strict_types=1);

use App\Actions\ForgotPassword;
use Dot\Endpoint;

return Endpoint::post('/auth/password/forgot', ForgotPassword::class)
    ->group('public');
