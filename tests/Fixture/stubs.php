<?php

declare(strict_types=1);

namespace Dot\Tests\Fixture;

/** PHPStan la ve, pero el autoload no la encuentra: sirve para probar una acción que no existe en ejecución. */
final class Missing
{
    public function __invoke(): null { return null; }
}
