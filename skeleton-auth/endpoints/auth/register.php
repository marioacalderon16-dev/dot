<?php

declare(strict_types=1);

use App\Actions\Register;
use App\Auth\RegistrationOpen;
use Dot\Endpoint;

return Endpoint::post('/auth/register', Register::class)
    ->through(RegistrationOpen::class)
    ->group('public');
