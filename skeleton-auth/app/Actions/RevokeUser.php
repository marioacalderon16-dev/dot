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

/** Un admin cierra todas las sesiones de otro usuario; 204 (404 si no existe). */
final readonly class RevokeUser
{
    public function __construct(private Db $db, private Env $env, private ClientIp $clientIp) {}

    /** @return array<string, string> */
    public static function rules(): array { return ['id' => 'required|string|max:64']; }

    /** @param array{id: string} $in */
    public function __invoke(array $in, ?User $u, Request $r): null
    {
        new Users($this->db)->bump($in['id']) > 0 || throw Fail::notFound();
        new Audit($this->env, $this->clientIp)->log('revoke', $r, $in['id']);
        return null;
    }
}
