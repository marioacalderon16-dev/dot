<?php

declare(strict_types=1);

use App\Actions\UpdateUser;
use Dot\Endpoint;

return Endpoint::patch('/users/{id}', UpdateUser::class)
    ->group('admin');
