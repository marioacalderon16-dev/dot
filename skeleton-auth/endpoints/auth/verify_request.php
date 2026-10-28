<?php

declare(strict_types=1);

use App\Actions\RequestVerification;
use Dot\Endpoint;

return Endpoint::post('/auth/verify/request', RequestVerification::class)
    ->group('public');
