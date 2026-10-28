<?php

declare(strict_types=1);

use App\Auth\AuthMail;
use App\Auth\Users;
use Dot\Auth\User;

/** @var \Dot\Db\Db $db */
/** @var \Dot\Env $env */

// Cada petición con token: la fila debe existir y su token_version casar con el claim tv; los roles salen de la DB.
// Con AUTH_REQUIRE_VERIFIED=1, además, el email debe estar verificado.
// Las plantillas de enlaces de los correos se validan al arrancar (AuthMail::check).
AuthMail::check($env);
$verified = Users::requireVerified($env);
return ['verify' => fn (User $u): ?User => new Users($db)->verify($u, $verified)];
