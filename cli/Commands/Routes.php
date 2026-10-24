<?php

declare(strict_types=1);

namespace Dot\Cli\Commands;

use Dot\Cli\Args;
use Dot\Cli\Command;
use Dot\Cli\Io;
use Dot\Cli\Project;

/** Tabla de rutas compilada en fresco: método, ruta, grupo, roles, archivo y herramienta MCP. */
final readonly class Routes implements Command
{
    public function summary(): string { return 'routes [--json] [--mcp]  Lista las rutas (--mcp: solo herramientas)'; }

    public function run(Args $args, Io $io, Project $project): int
    {
        $routes = $project->routes();
        if ($args->flag('mcp')) {
            $routes = array_values(array_filter($routes, fn (array $r) => $r['tool'] !== null));
        }
        if ($args->flag('json')) {
            $io->json($routes);
            return 0;
        }
        $rows = [['Método', 'Ruta', 'Grupo', 'Roles', 'Archivo', 'MCP']];
        foreach ($routes as $r) {
            $roles = $r['roles'] === null ? 'público' : ($r['roles'] === [] ? 'token' : implode(',', $r['roles']));
            $rows[] = [$r['method'], $r['path'], $r['group'] ?? '-', $roles, $r['file'], $r['tool']['name'] ?? ''];
        }
        $io->table($rows);
        return 0;
    }
}
