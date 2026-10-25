<?php

declare(strict_types=1);

namespace Dot\Http;

use Dot\Env;

/**
 * Servicio `clientIp`: la IP del cliente según TRUST_PROXY_HOPS (Railway: 1). Con 0, si llega X-Forwarded-For
 * avisa una sola vez por proceso: o falta configurar el proxy o alguien intenta suplantar su IP.
 */
final class ClientIp
{
    private bool $warned = false;

    public function __construct(public readonly int $hops = 0) {}

    public static function fromEnv(Env $env): self
    {
        $hops = $env->get('TRUST_PROXY_HOPS') ?: '0';
        $hops = filter_var($hops, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return is_int($hops) ? new self($hops) : throw new \LogicException('TRUST_PROXY_HOPS debe ser un entero >= 0');
    }

    public function __invoke(Request $r): string
    {
        if ($this->hops === 0 && !$this->warned && $r->header('x-forwarded-for') !== null) {
            $this->warned = true;
            error_log('Dot\Http\ClientIp: llega X-Forwarded-For con TRUST_PROXY_HOPS=0; se usa REMOTE_ADDR '
                . '(detrás de un proxy, pon TRUST_PROXY_HOPS=1)');
        }
        return $r->ip($this->hops);
    }
}
