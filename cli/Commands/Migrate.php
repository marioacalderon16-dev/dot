<?php

declare(strict_types=1);

namespace Dot\Cli\Commands;

use Dot\Cli\Args;
use Dot\Cli\Command;
use Dot\Cli\Io;
use Dot\Cli\Project;

/** Aplica las migraciones pendientes; con --status, lista ✓ aplicadas y · pendientes. */
final readonly class Migrate implements Command
{
    public function summary(): string
    {
        return 'migrate [--status] [--json]  Aplica las migraciones pendientes o muestra su estado';
    }

    public function run(Args $args, Io $io, Project $project): int
    {
        $migrator = $project->migrator();
        if ($args->flag('status')) {
            $pending = $migrator->pending();
            $files = array_map(basename(...), glob($project->path('database/migrations/*.sql')) ?: []);
            sort($files, SORT_NATURAL);
            $status = array_map(fn (string $f) => ['name' => $f, 'applied' => !in_array($f, $pending, true)], $files);
            if ($args->flag('json')) {
                $io->json($status);
                return 0;
            }
            array_map(fn (array $s) => $io->line(($s['applied'] ? '✓ ' : '· ') . $s['name']), $status);
            $files === [] && $io->line('No hay migraciones');
            return 0;
        }
        $ran = $migrator->run();
        if ($args->flag('json')) {
            $io->json(['ran' => $ran]);
            return 0;
        }
        array_map(fn (string $f) => $io->line("✓ $f"), $ran);
        $io->line($ran === [] ? 'Nada que migrar' : count($ran) . ' migraciones aplicadas');
        return 0;
    }
}
