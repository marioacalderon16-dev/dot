<?php

declare(strict_types=1);

use App\Auth\Users;
use Dot\Auth\User;

/** @var \Dot\Db\Db $db */

// Cada petición con token: la fila debe existir y su token_version casar con el claim tv; los roles salen de la DB.
return ['verify' => fn (User $u): ?User => new Users($db)->verify($u)];
