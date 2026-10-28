<?php

declare(strict_types=1);

namespace Dot\Tests\Fixture;

use Dot\Cli\Args;
use Dot\Cli\Command;
use Dot\Cli\Io;
use Dot\Cli\Project;

/** Comando de plugin para los tests; su nombre es configurable para provocar choques. */
final readonly class HelloCommand implements Command
{
    public function __construct(private string $name = 'fake:hello') {}

    public function summary(): string { return "$this->name  Saluda desde un plugin"; }

    public function run(Args $args, Io $io, Project $project): int
    {
        $io->line('hola desde el plugin');
        return 0;
    }
}
