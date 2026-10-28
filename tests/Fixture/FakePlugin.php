<?php

declare(strict_types=1);

namespace Dot\Tests\Fixture;

use Dot\Env;
use Dot\Plugin;

/**
 * Plugin configurable para los tests.
 *
 * @phpstan-import-type Stage from \Dot\Kernel
 */
final class FakePlugin extends Plugin
{
    /**
     * @param array<string, object> $services
     * @param list<Stage> $stages
     * @param array<string, \Closure> $rules
     * @param list<object> $commands
     */
    public function __construct(
        private readonly string $name,
        private readonly array $services = [],
        private readonly array $stages = [],
        private readonly array $rules = [],
        private readonly ?string $endpoints = null,
        private readonly ?string $migrations = null,
        private readonly array $commands = [],
    ) {}

    public function name(): string { return $this->name; }

    public function services(Env $env, array $services, string $root): array { return $this->services; }

    public function stages(array $services): array { return $this->stages; }

    public function rules(): array { return $this->rules; }

    public function endpoints(): ?string { return $this->endpoints; }

    public function migrations(): ?string { return $this->migrations; }

    public function commands(): array { return $this->commands; }
}
