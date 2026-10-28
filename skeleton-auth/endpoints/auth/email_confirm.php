<?php

declare(strict_types=1);

use App\Actions\ConfirmEmail;
use Dot\Endpoint;

return Endpoint::post('/auth/email/confirm', ConfirmEmail::class)
    ->group('public');
