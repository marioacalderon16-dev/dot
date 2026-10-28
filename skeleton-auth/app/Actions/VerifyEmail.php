<?php

declare(strict_types=1);

namespace App\Actions;

use App\Auth\Audit;
use App\Auth\LoginThrottle;
use App\Auth\OneTimeTokens;
use App\Auth\Passwords;
use App\Auth\Users;
use Dot\Auth\User;
use Dot\Db\Db;
use Dot\Env;
use Dot\Fail;
use Dot\Http\ClientIp;
use Dot\Http\Request;

/**
 * POST /auth/verify {token, password}: lo llama el frontend al abrir el enlace del correo. Pide la contraseña de
 * la cuenta para frenar el pre-hijack: quien registró el email de otro no puede activarla, porque el enlace llega
 * a la víctima y ella no conoce esa contraseña (si no la recuerda, «olvidé mi contraseña»: el reset verifica).
 * Con la contraseña mala el token no se gasta.
 */
final readonly class VerifyEmail
{
    public function __construct(private Db $db, private Env $env, private ClientIp $clientIp) {}

    /** @return array<string, string> */
    public static function rules(): array
    {
        return ['token' => 'required|string|max:100', 'password' => 'required|string|max:1024'];
    }

    /** el mismo 400 para cualquier fallo: no existe, caducado, ya usado, de otro tipo o contraseña mala */
    public static function invalid(): Fail
    {
        return new Fail(400, 'invalid_token',
            'El enlace no es válido o ya se usó; si ya verificaste tu email, inicia sesión');
    }

    /**
     * @param array{token: string, password: string} $in
     * @return array<string, mixed>
     */
    public function __invoke(array $in, ?User $u, Request $r): array
    {
        new LoginThrottle($this->db, $this->env)->mail('verify_token', ($this->clientIp)($r));
        [$users, $tokens] = [new Users($this->db), new OneTimeTokens($this->db)];
        $id = $tokens->peek($in['token'], OneTimeTokens::VERIFY);
        $account = $id === null ? null : $users->account($id);
        // con token malo también se gasta un verify(): el coste no dice si el token existe
        if (!Passwords::verify($in['password'], $account['hash'] ?? null) || $id === null) {
            throw self::invalid();
        }
        $this->db->transaction(function () use ($in, $id, $users, $tokens): void {
            $tokens->consume($in['token'], OneTimeTokens::VERIFY) === $id || throw self::invalid();
            $users->markVerified($id);
        });
        new Audit($this->env, $this->clientIp)->log('verified', $r, $id);
        return ['user' => $users->find($id) ?? throw self::invalid()];
    }
}
