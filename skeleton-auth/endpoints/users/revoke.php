<?php

declare(strict_types=1);

use App\Actions\RevokeUser;
use Dot\Endpoint;

return Endpoint::post('/users/{id}/revoke', RevokeUser::class)
    ->group('admin')
    ->mcp('Cierra todas las sesiones de un usuario');
