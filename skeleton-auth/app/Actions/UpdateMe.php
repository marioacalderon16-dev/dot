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

/**
 * Cambiar la contraseña o el email exige current_password (con el mismo límite de intentos que el login),
 * cierra las demás sesiones y devuelve un token nuevo.
 */
final readonly class UpdateMe
{
    public function __construct(private Db $db, private Jwt $jwt, private Env $env, private ClientIp $clientIp) {}

    /** @return array<string, string> */
    public static function rules(): array
    {
        return ['name' => 'trim|string|max:100', 'email' => 'trim|email|max:254',
            'password' => 'string|min:' . Passwords::MIN . '|max:256', 'current_password' => 'string|max:1024'];
    }

    /**
     * @param array{name?: string, email?: string, password?: string, current_password?: string} $in
     * @return array<string, mixed>
     */
    public function __invoke(array $in, ?User $u, Request $r): array
    {
        $u ?? throw Fail::unauthorized();
        $users = new Users($this->db);
        $account = $users->account($u->id) ?? throw Fail::unauthorized();
        $email = $users->find($u->id)['email'] ?? null;
        $email = is_string($email) ? $email : '';
        $newEmail = isset($in['email']) && Users::normalize($in['email']) !== $email ? $in['email'] : null;
        $sensitive = isset($in['password']) || $newEmail !== null;
        $sensitive && $this->confirm($in['current_password'] ?? null, $account['hash'], $email, $r);
        isset($in['password']) && Passwords::check($in['password'], $newEmail ?? $email);
        $changes = array_filter(['name' => $in['name'] ?? null, 'email' => $newEmail,
            'password' => $in['password'] ?? null], fn ($v) => $v !== null);
        $out = $this->db->transaction(function () use ($users, $u, $changes, $sensitive, $account): array {
            $user = $changes === [] ? $users->find($u->id) : $users->update($u->id, $changes);
            $user ?? throw Fail::unauthorized();
            $tokens = new Tokens($this->jwt, $this->env);
            return $sensitive ? ['user' => $user, ...$tokens->issue($u->id, $account['roles'], $users->bump($u->id))]
                : ['user' => $user];
        });
        $audit = new Audit($this->env, $this->clientIp);
        isset($in['password']) && $audit->log('password.change', $r, $u->id);
        $newEmail === null || $audit->log('email.change', $r, $u->id, $newEmail);
        return $out;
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
