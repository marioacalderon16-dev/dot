<?php

declare(strict_types=1);

use Dot\Auth\User;

/** @var \Dot\Env $env los servicios están en el ámbito, como en los endpoints */

// REVOKED: sub sin sesión válida; el resto recibe los roles «de la DB» (ROLES), no los del token.
return ['verify' => fn (User $u): ?User => $u->id === $env->get('REVOKED')
    ? null
    : new User($u->id, explode(',', $env->get('ROLES') ?? ''), $u->claims)];
