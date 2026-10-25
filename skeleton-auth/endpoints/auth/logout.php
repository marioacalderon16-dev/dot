<?php

declare(strict_types=1);

use App\Actions\Logout;
use Dot\Endpoint;

return Endpoint::post('/auth/logout', Logout::class);
