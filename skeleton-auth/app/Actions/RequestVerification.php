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
 * POST /auth/verify/request: reenvía el enlace si la cuenta existe y no está verificada; siempre el mismo 202, y el
 * correo sale tras la respuesta. Pasado AUTH_MAX_MAIL para ese email, responde igual sin enviar.
 */
final readonly class RequestVerification
{
    public function __construct(private Db $db, private Env $env, private ClientIp $clientIp, private Mailer $mailer) {}

    /** @return array<string, string> */
    public static function rules(): array { return ['email' => 'required|trim|email|max:254']; }

    /** @param array{email: string} $in */
    public function __invoke(array $in, ?User $u, Request $r): Response
    {
        $send = new LoginThrottle($this->db, $this->env)->mail('verify', ($this->clientIp)($r), $in['email']);
        $message = 'Si la cuenta existe y no está verificada, te enviamos un correo';
        $response = Response::json(['message' => $message], 202);
        $account = new Users($this->db)->byEmailWithHash($in['email']);
        new Audit($this->env, $this->clientIp)->log('verify_request', $r, $account['id'] ?? null, $in['email']);
        if (!$send || $account === null || $account['verified']) {
            return $response;
        }
        $ttl = OneTimeTokens::ttl($this->env, OneTimeTokens::VERIFY);
        $token = new OneTimeTokens($this->db)->issue($account['id'], OneTimeTokens::VERIFY, $ttl);
        $mail = new AuthMail($this->mailer, $this->env);
        return $response->after($mail->verify(Users::normalize($in['email']), $token));
    }
}
