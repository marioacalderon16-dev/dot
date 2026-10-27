<?php

declare(strict_types=1);

use App\Actions\ListUsers;
use Dot\Endpoint;

return Endpoint::get('/users', ListUsers::class)
    ->group('admin')
    ->mcp('Lista los usuarios paginados (page, per); filtra por email exacto con email');
