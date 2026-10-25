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

/** Sus tokens dejan de valer al instante: Users::verify() ya no encuentra la fila. */
final readonly class DeleteUser
{
    public function __construct(private Db $db, private Env $env, private ClientIp $clientIp) {}

    /** @return array<string, string> */
    public static function rules(): array { return ['id' => 'required|string|max:64']; }

    /** @param array{id: string} $in */
    public function __invoke(array $in, ?User $u, Request $r): null
    {
        $u?->id === $in['id'] && throw Fail::conflict('No puedes borrarte a ti mismo');
        $users = new Users($this->db);
        $this->db->transaction(function () use ($users, $in): void {
            $target = $users->account($in['id']) ?? throw Fail::notFound();
            in_array('admin', $target['roles'], true) && $users->keepAnAdmin($in['id']);
            $users->delete($in['id']);
        });
        new Audit($this->env, $this->clientIp)->log('user.delete', $r, $in['id']);
        return null;
    }
}
