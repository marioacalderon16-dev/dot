<?php

declare(strict_types=1);

namespace Dot\Tests\Fixture;

use Dot\Auth\User;
use Dot\Http\ClientIp;
use Dot\Http\Request;

/** Acción que usa el tercer argumento (la Request) y el servicio clientIp. */
final readonly class WhoAsks
{
    public function __construct(private ClientIp $clientIp) {}

    /**
     * @param array<mixed> $in
     * @return array<string, string>
     */
    public function __invoke(array $in, ?User $u, Request $r): array
    {
        return ['path' => $r->path, 'ip' => ($this->clientIp)($r)];
    }
}
