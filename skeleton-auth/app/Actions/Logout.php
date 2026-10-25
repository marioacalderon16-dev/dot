<?php

declare(strict_types=1);

namespace App\Actions;

use App\Auth\Audit;
use App\Auth\Users;
use Dot\Auth\User;
use Dot\Db\Db;
use Dot\Env;
use Dot\Fail;
use Dot\Http\ClientIp;
use Dot\Http\Request;

/** Cierra todas las sesiones del usuario (bump de token_version); 204. */
final readonly class Logout
{
    public function __construct(private Db $db, private Env $env, private ClientIp $clientIp) {}

    /** @param array<mixed> $in */
    public function __invoke(array $in, ?User $u, Request $r): null
    {
        $u ?? throw Fail::unauthorized();
        new Users($this->db)->bump($u->id);
        new Audit($this->env, $this->clientIp)->log('logout', $r, $u->id);
        return null;
    }
}
