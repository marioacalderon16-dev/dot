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
 * AUTH_REGISTRATION=0 lo corta antes (middleware RegistrationOpen); el límite por IP va antes del hash.
 * Con AUTH_REQUIRE_VERIFIED=1 responde siempre el mismo 202: un email nuevo crea el usuario sin verificar y el enlace
 * sale tras la respuesta; uno ya registrado no crea ni envía nada (el registro no manda correo a buzones ajenos) y
 * el hash, que se calcula en los dos casos, iguala el tiempo. Con 0, 201 con token.
 */
final readonly class Register
{
    public const string CHECK_MAIL = 'Si el email es nuevo, revisa tu correo. '
        . 'Si ya tenías cuenta, inicia sesión o usa "olvidé mi contraseña".';

    public function __construct(
        private Db $db, private Jwt $jwt, private Env $env, private ClientIp $clientIp, private Mailer $mailer,
    ) {}

    /** @return array<string, string> */
    public static function rules(): array
    {
        return ['email' => 'required|trim|email|max:254', 'name' => 'required|trim|string|max:100',
            'password' => 'required|string|min:' . Passwords::MIN . '|max:256'];
    }

    /** @param array{email: string, name: string, password: string} $in */
    public function __invoke(array $in, ?User $u, Request $r): Response
    {
        new LoginThrottle($this->db, $this->env)->register(($this->clientIp)($r));
        Passwords::check($in['password'], $in['email']);
        $users = new Users($this->db);
        $create = fn (): array => $this->db->transaction(function () use ($users, $in): array {
            $id = $users->create($in['email'], $in['name'], $in['password']);
            $kind = OneTimeTokens::VERIFY;
            return [$id, new OneTimeTokens($this->db)->issue($id, $kind, OneTimeTokens::ttl($this->env, $kind))];
        });
        if (!Users::requireVerified($this->env)) {
            [$id, $token] = $create();
            $this->audit($id, $in['email'], $r);
            $tokens = new Tokens($this->jwt, $this->env)->issue($id, ['user'], 1);
            $body = ['user' => $users->find($id), ...$tokens];
            return Response::created($body)->after($this->mail($in['email'], $token));
        }
        $response = Response::json(['message' => self::CHECK_MAIL], 202);
        try {
            [$id, $token] = $create();
        } catch (Fail $e) {
            $e->status === 409 || throw $e;
            return $response;
        }
        $this->audit($id, $in['email'], $r);
        return $response->after($this->mail($in['email'], $token));
    }

    private function audit(string $id, string $email, Request $r): void
    {
        new Audit($this->env, $this->clientIp)->log('register', $r, $id, $email);
    }

    /** @return \Closure(): void */
    private function mail(string $email, #[\SensitiveParameter] string $token): \Closure
    {
        return new AuthMail($this->mailer, $this->env)->verify(Users::normalize($email), $token);
    }
}
