<?php

declare(strict_types=1);

namespace App\Actions;

use App\Auth\Audit;
use App\Auth\AuthMail;
use App\Auth\LoginThrottle;
use App\Auth\OneTimeTokens;
use App\Auth\Passwords;
use App\Auth\Tokens;
use App\Auth\Users;
use Dot\Auth\Jwt;
use Dot\Auth\User;
use Dot\Db\Db;
use Dot\Env;
use Dot\Fail;
use Dot\Http\ClientIp;
use Dot\Http\Request;
use Dot\Http\Response;
use Dot\Mail\Mailer;

/**
 * Cambiar la contraseña o el email exige current_password (con el mismo límite de intentos que el login).
 * - La contraseña nueva cierra las demás sesiones, devuelve un token nuevo y avisa al email de la cuenta.
 * - El email nuevo no se aplica: queda en pending_email y recibe un enlace (POST /auth/email/confirm); el actual
 *   recibe un aviso y sigue valiendo hasta confirmar, así una errata no bloquea la cuenta. Sin token nuevo.
 * Los correos salen tras la respuesta.
 */
final readonly class UpdateMe
{
    public function __construct(
        private Db $db, private Jwt $jwt, private Env $env, private ClientIp $clientIp, private Mailer $mailer,
    ) {}

    /** @return array<string, string> */
    public static function rules(): array
    {
        return ['name' => 'trim|string|max:100', 'email' => 'trim|email|max:254',
            'password' => 'string|min:' . Passwords::MIN . '|max:256', 'current_password' => 'string|max:1024'];
    }

    /** @param array{name?: string, email?: string, password?: string, current_password?: string} $in */
    public function __invoke(array $in, ?User $u, Request $r): Response
    {
        $u ?? throw Fail::unauthorized();
        $users = new Users($this->db);
        $account = $users->account($u->id) ?? throw Fail::unauthorized();
        $email = $users->find($u->id)['email'] ?? null;
        $email = is_string($email) ? $email : '';
        $newEmail = isset($in['email']) && Users::normalize($in['email']) !== $email ? $in['email'] : null;
        $password = $in['password'] ?? null;
        $sensitive = $password !== null || $newEmail !== null;
        $sensitive && $this->confirm($in['current_password'] ?? null, $account['hash'], $email, $r);
        $password === null || Passwords::check($password, $email);
        $changes = array_filter(['name' => $in['name'] ?? null, 'password' => $password], fn ($v) => $v !== null);
        $tx = function () use ($users, $u, $changes, $newEmail, $account): array {
            ($changes === [] ? $users->find($u->id) : $users->update($u->id, $changes)) ?? throw Fail::unauthorized();
            $pending = $newEmail === null ? null : $users->requestEmail($u->id, $newEmail);
            $tokens = new OneTimeTokens($this->db);
            $token = $pending === null ? null : $tokens->fresh($u->id, OneTimeTokens::EMAIL, $this->env);
            $session = isset($changes['password'])
                ? new Tokens($this->jwt, $this->env)->issue($u->id, $account['roles'], $users->bump($u->id)) : [];
            return [['user' => $users->find($u->id), ...$session], $pending, $token];
        };
        [$out, $pending, $token] = $this->db->transaction($tx);
        $audit = new Audit($this->env, $this->clientIp);
        $mail = new AuthMail($this->mailer, $this->env);
        $response = Response::json($out);
        if ($password !== null) {
            $audit->log('password.change', $r, $u->id);
            $response = $response->after($mail->passwordChanged($email));
        }
        if ($pending === null || $token === null) {
            return $response;
        }
        $audit->log('email.change', $r, $u->id, $pending);
        return $response->after($mail->emailChange($pending, $token))->after($mail->emailNotice($email));
    }

    /** 422 sin current_password o si no es la buena; los fallos cuentan como intentos de login */
    private function confirm(?string $current, string $hash, string $email, Request $r): void
    {
        $missing = ['current_password' => ['Hace falta current_password para cambiar la contraseña o el email']];
        $current ?? throw Fail::invalid($missing);
        $throttle = new LoginThrottle($this->db, $this->env);
        $ip = ($this->clientIp)($r);
        $attempt = $throttle->begin($email, $ip);
        Passwords::verify($current, $hash)
            || throw Fail::invalid(['current_password' => ['La contraseña actual no es correcta']]);
        $throttle->succeed($attempt, $email, $ip);
    }
}
