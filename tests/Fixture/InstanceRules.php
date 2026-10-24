<?php

declare(strict_types=1);

namespace Dot\Tests\Fixture;

/** Acción inválida: rules() de instancia. */
final class InstanceRules
{
    /** @return array<string, string> */
    public function rules(): array { return ['name' => 'required']; }

    public function __invoke(): null { return null; }
}
