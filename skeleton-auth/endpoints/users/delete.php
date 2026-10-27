<?php

declare(strict_types=1);

use App\Actions\DeleteUser;
use Dot\Endpoint;

return Endpoint::delete('/users/{id}', DeleteUser::class)
    ->group('admin');
// Sin ->mcp() a propósito: borrar es irreversible y no se deja en manos de un asistente de IA.
