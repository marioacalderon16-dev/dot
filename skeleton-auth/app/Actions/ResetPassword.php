<?php

declare(strict_types=1);

namespace App\Actions;

use App\Auth\Audit;
use App\Auth\AuthMail;
use App\Auth\LoginThrottle;
use App\Auth\OneTimeTokens;
use App\Auth\Passwords;
use App\Auth\Users;
use Dot\Auth\User;
use Dot\Db\Db;
use Dot\Env;
use Dot\Http\ClientIp;
use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Mail\Mailer;

/**
 * POST /auth/password/reset {token, password}: cambia la contraseña, cierra todas las sesiones, anula los demás
 * tokens y el email pendiente, y marca el email como verificado (quien abrió el correo controla el buzón). Avisa al
 * email de la cuenta tras responder. Todo en una transacción: una contraseña débil da 422 y deshace el consumo, así
 * que el mismo enlace sirve para otro intento.
 */
final readonly class ResetPassword
{
    public function __construct(private Db $db, private Env $env, private ClientIp $clientIp, private Mailer $mailer) {}

    /** @return array<string, string> */
    public static function rules(): array
    {
        return ['token' => 'required|string|max:100',
            'password' => 'required|string|min:' . Passwords::MIN . '|max:256'];
    }

    /** @param array{token: string, password: string} $in */
    public function __invoke(array $in, ?User $u, Request $r): Response
    {
        new LoginThrottle($this->db, $this->env)->mail('reset', ($this->clientIp)($r));
        $users = new Users($this->db);
        [$id, $email] = $this->db->transaction(function () use ($in, $users): array {
            $id = new OneTimeTokens($this->db)->consume($in['token'], OneTimeTokens::RESET);
            $email = $id === null ? null : $users->find($id)['email'] ?? null;
            is_string($id) && is_string($email) || throw VerifyEmail::invalid();
            Passwords::check($in['password'], $email);
            $users->update($id, ['password' => $in['password']]);
            $users->bump($id);
            $users->markVerified($id);
            $users->forget($id);
            return [$id, $email];
        });
        new Audit($this->env, $this->clientIp)->log('reset', $r, $id);
        $notice = new AuthMail($this->mailer, $this->env)->passwordChanged($email);
        return Response::json(['message' => 'Contraseña cambiada: entra con la nueva'])->after($notice);
    }
}
