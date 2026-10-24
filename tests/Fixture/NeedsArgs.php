<?php

declare(strict_types=1);

namespace Dot\Tests\Fixture;

/** Acción inválida: su constructor exige argumentos. */
final class NeedsArgs
{
    public function __construct(public string $dep) {}

    public function __invoke(): null { return null; }
}
