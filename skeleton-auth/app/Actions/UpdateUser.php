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

/** Los roles nuevos rigen en la siguiente petición: Users::verify() los lee de la DB. */
final readonly class UpdateUser
{
    public function __construct(private Db $db, private Env $env, private ClientIp $clientIp) {}

    /** @return array<string, string> */
    public static function rules(): array
    {
        return ['id' => 'required|string|max:64', 'name' => 'trim|string|max:100', 'email' => 'trim|email|max:254',
            'roles' => 'array|min:1|each:(string|in:user,admin)'];
    }

    /**
     * @param array{id: string, name?: string, email?: string, roles?: list<string>} $in
     * @return array<string, mixed>
     */
    public function __invoke(array $in, ?User $u, Request $r): array
    {
        $users = new Users($this->db);
        $user = $this->db->transaction(function () use ($users, $in): array {
            $current = $users->account($in['id']) ?? throw Fail::notFound();
            $demoted = isset($in['roles']) && in_array('admin', $current['roles'], true)
                && !in_array('admin', $in['roles'], true);
            $demoted && $users->keepAnAdmin($in['id']);
            return $users->update($in['id'], array_diff_key($in, ['id' => 1])) ?? throw Fail::notFound();
        });
        isset($in['roles']) && new Audit($this->env, $this->clientIp)->log('roles.change', $r, $in['id']);
        return $user;
    }
}
