<?php

declare(strict_types=1);

use App\Actions\ShowUser;
use Dot\Endpoint;

return Endpoint::get('/users/{id}', ShowUser::class)
    ->group('admin')
    ->mcp('Muestra un usuario por su id');
