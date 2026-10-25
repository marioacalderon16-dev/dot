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
use Dot\Http\ClientIp;
use Dot\Http\Request;
use Dot\Http\Response;

/** AUTH_REGISTRATION=0 lo corta antes (middleware RegistrationOpen); el límite por IP va antes del hash. */
final readonly class Register
{
    public function __construct(private Db $db, private Jwt $jwt, private Env $env, private ClientIp $clientIp) {}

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
        $id = $users->create($in['email'], $in['name'], $in['password']);
        new Audit($this->env, $this->clientIp)->log('register', $r, $id, $in['email']);
        $tokens = new Tokens($this->jwt, $this->env)->issue($id, ['user'], 1);
        return Response::created(['user' => $users->find($id), ...$tokens]);
    }
}
