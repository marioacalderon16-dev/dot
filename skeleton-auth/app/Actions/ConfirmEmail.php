<?php

declare(strict_types=1);

namespace App\Actions;

use App\Auth\Audit;
use App\Auth\LoginThrottle;
use App\Auth\OneTimeTokens;
use App\Auth\Users;
use Dot\Auth\User;
use Dot\Db\Db;
use Dot\Env;
use Dot\Http\ClientIp;
use Dot\Http\Request;

/**
 * POST /auth/email/confirm {token}: el enlace que llegó al email nuevo aplica pending_email, lo marca verificado y
 * cierra las sesiones; 409 si otro usuario lo registró entretanto (el token no se gasta).
 */
final readonly class ConfirmEmail
{
    public function __construct(private Db $db, private Env $env, private ClientIp $clientIp) {}

    /** @return array<string, string> */
    public static function rules(): array { return ['token' => 'required|string|max:100']; }

    /**
     * @param array{token: string} $in
     * @return array<string, mixed>
     */
    public function __invoke(array $in, ?User $u, Request $r): array
    {
        new LoginThrottle($this->db, $this->env)->mail('email_token', ($this->clientIp)($r));
        $users = new Users($this->db);
        [$id, $user] = $this->db->transaction(function () use ($in, $users): array {
            $id = new OneTimeTokens($this->db)->consume($in['token'], OneTimeTokens::EMAIL);
            $id ?? throw VerifyEmail::invalid();
            return [$id, $users->confirmEmail($id) ?? throw VerifyEmail::invalid()];
        });
        $email = is_string($user['email'] ?? null) ? $user['email'] : null;
        new Audit($this->env, $this->clientIp)->log('email.confirmed', $r, $id, $email);
        return ['user' => $user];
    }
}
