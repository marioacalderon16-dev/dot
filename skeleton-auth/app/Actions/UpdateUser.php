<?php

declare(strict_types=1);

namespace App\Actions;

use App\Auth\Audit;
use App\Auth\AuthMail;
use App\Auth\OneTimeTokens;
use App\Auth\Users;
use Dot\Auth\User;
use Dot\Db\Db;
use Dot\Env;
use Dot\Fail;
use Dot\Http\ClientIp;
use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Mail\Mailer;

/** Los roles nuevos rigen en la siguiente petición: Users::verify() los lee de la DB. */
final readonly class UpdateUser
{
    public function __construct(private Db $db, private Env $env, private ClientIp $clientIp, private Mailer $mailer) {}

    /** @return array<string, string> */
    public static function rules(): array
    {
        return ['id' => 'required|string|max:64', 'name' => 'trim|string|max:100', 'email' => 'trim|email|max:254',
            'roles' => 'array|min:1|each:(string|in:user,admin)'];
    }

    /**
     * El email no cambia aquí: queda en pending_email y el usuario lo confirma con el enlace que le llega (y su email
     * actual recibe un aviso), como en PATCH /me.
     *
     * @param array{id: string, name?: string, email?: string, roles?: list<string>} $in
     */
    public function __invoke(array $in, ?User $u, Request $r): Response
    {
        $users = new Users($this->db);
        [$user, $old, $pending, $token] = $this->db->transaction(function () use ($users, $in): array {
            $current = $users->account($in['id']) ?? throw Fail::notFound();
            $demoted = isset($in['roles']) && in_array('admin', $current['roles'], true)
                && !in_array('admin', $in['roles'], true);
            $demoted && $users->keepAnAdmin($in['id']);
            $old = $users->find($in['id'])['email'] ?? null;
            $users->update($in['id'], array_diff_key($in, ['id' => 1, 'email' => 1])) ?? throw Fail::notFound();
            $pending = isset($in['email']) ? $users->requestEmail($in['id'], $in['email']) : null;
            $tokens = new OneTimeTokens($this->db);
            $token = $pending === null ? null : $tokens->fresh($in['id'], OneTimeTokens::EMAIL, $this->env);
            return [$users->find($in['id']), is_string($old) ? $old : '', $pending, $token];
        });
        $audit = new Audit($this->env, $this->clientIp);
        isset($in['roles']) && $audit->log('roles.change', $r, $in['id']);
        $response = Response::json($user);
        if ($pending === null || $token === null) {
            return $response;
        }
        $audit->log('email.change', $r, $in['id'], $pending);
        $mail = new AuthMail($this->mailer, $this->env);
        return $response->after($mail->emailChange($pending, $token))->after($mail->emailNotice($old));
    }
}
