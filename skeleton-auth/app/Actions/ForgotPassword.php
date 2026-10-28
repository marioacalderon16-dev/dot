<?php

declare(strict_types=1);

namespace App\Actions;

use App\Auth\Audit;
use App\Auth\AuthMail;
use App\Auth\LoginThrottle;
use App\Auth\OneTimeTokens;
use App\Auth\Users;
use Dot\Auth\User;
use Dot\Db\Db;
use Dot\Env;
use Dot\Http\ClientIp;
use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Mail\Mailer;

/**
 * POST /auth/password/forgot: envía el enlace si la cuenta existe; siempre el mismo 202, y el correo sale tras la
 * respuesta, así que ni su tiempo ni sus fallos delatan la cuenta. Pasado AUTH_MAX_MAIL, responde igual sin enviar.
 */
final readonly class ForgotPassword
{
    public function __construct(private Db $db, private Env $env, private ClientIp $clientIp, private Mailer $mailer) {}

    /** @return array<string, string> */
    public static function rules(): array { return ['email' => 'required|trim|email|max:254']; }

    /** @param array{email: string} $in */
    public function __invoke(array $in, ?User $u, Request $r): Response
    {
        $send = new LoginThrottle($this->db, $this->env)->mail('forgot', ($this->clientIp)($r), $in['email']);
        $message = 'Si la cuenta existe, te enviamos un correo para cambiar la contraseña';
        $response = Response::json(['message' => $message], 202);
        $account = new Users($this->db)->byEmailWithHash($in['email']);
        new Audit($this->env, $this->clientIp)->log('forgot', $r, $account['id'] ?? null, $in['email']);
        if (!$send || $account === null) {
            return $response;
        }
        $ttl = OneTimeTokens::ttl($this->env, OneTimeTokens::RESET);
        $token = new OneTimeTokens($this->db)->issue($account['id'], OneTimeTokens::RESET, $ttl);
        return $response->after(new AuthMail($this->mailer, $this->env)->reset(Users::normalize($in['email']), $token));
    }
}
