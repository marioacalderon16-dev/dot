<?php

declare(strict_types=1);

namespace App\Actions;

use App\Auth\Audit;
use App\Auth\LoginThrottle;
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

final readonly class Login
{
    public function __construct(private Db $db, private Jwt $jwt, private Env $env, private ClientIp $clientIp) {}

    /** @return array<string, string> */
    public static function rules(): array
    {
        return ['email' => 'required|trim|string|max:254', 'password' => 'required|string|max:1024'];
    }

    /**
     * @param array{email: string, password: string} $in
     * @return array<string, mixed>
     */
    public function __invoke(array $in, ?User $u, Request $r): array
    {
        [$ip, $audit] = [($this->clientIp)($r), new Audit($this->env, $this->clientIp)];
        $throttle = new LoginThrottle($this->db, $this->env);
        try {
            $attempt = $throttle->begin($in['email'], $ip);
        } catch (Fail $e) {
            $audit->log('login.throttled', $r, null, $in['email']);
            throw $e;
        }
        $users = new Users($this->db);
        $account = $users->byEmailWithHash($in['email']);
        // verify() gasta lo mismo si el usuario no existe; los dos casos responden igual
        if (!Passwords::verify($in['password'], $account['hash'] ?? null) || $account === null) {
            $audit->log('login.fail', $r, $account['id'] ?? null, $in['email']);
            throw new Fail(401, 'invalid_credentials', 'Email o contraseña incorrectos');
        }
        $throttle->succeed($attempt, $in['email'], $ip);
        try {
            Passwords::needsRehash($account['hash']) && $users->update($account['id'], ['password' => $in['password']]);
        } catch (\Throwable $e) {
            error_log("dot.auth rehash falló para {$account['id']}: {$e->getMessage()}");
        }
        // solo quien sabe la contraseña llega aquí: el 403 no revela nada a quien no la sabe
        if (!$account['verified'] && Users::requireVerified($this->env)) {
            $audit->log('login.unverified', $r, $account['id']);
            throw new Fail(403, 'email_not_verified', 'Confirma tu email antes de entrar: revisa tu correo');
        }
        $audit->log('login.ok', $r, $account['id']);
        $tokens = new Tokens($this->jwt, $this->env)->issue($account['id'], $account['roles'], $account['tv']);
        return [...$tokens, 'user' => $users->find($account['id'])];
    }
}
