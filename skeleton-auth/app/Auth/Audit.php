<?php

declare(strict_types=1);

namespace App\Auth;

use Dot\Env;
use Dot\Http\ClientIp;
use Dot\Http\Request;

/**
 * Una línea por evento en error_log: `dot.auth evento=login.ok user=<id> ip=<ip> email=<hmac corto>`.
 * Nunca contraseñas ni emails en claro: el email va como HMAC-SHA256 con APP_KEY (12 hex), comparable entre líneas.
 */
final readonly class Audit
{
    public function __construct(private Env $env, private ClientIp $clientIp) {}

    public function log(string $event, Request $r, ?string $user = null, ?string $email = null): void
    {
        $key = $this->env->get('APP_KEY') ?: $this->env->get('JWT_SECRET') ?: 'dot';
        $mail = $email === null ? '' : ' email=' . substr(hash_hmac('sha256', Users::normalize($email), $key), 0, 12);
        error_log(sprintf('dot.auth evento=%s user=%s ip=%s%s', $event, $user ?? '-', ($this->clientIp)($r), $mail));
    }
}
