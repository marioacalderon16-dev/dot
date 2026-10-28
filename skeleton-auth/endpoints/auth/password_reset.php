<?php

declare(strict_types=1);

use App\Actions\ResetPassword;
use Dot\Endpoint;

return Endpoint::post('/auth/password/reset', ResetPassword::class)
    ->group('public');
