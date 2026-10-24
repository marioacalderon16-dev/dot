<?php

declare(strict_types=1);

namespace Dot\Cli\Commands;

use Dot\Auth\Jwt;
use Dot\Cli\Args;
use Dot\Cli\Command;
use Dot\Cli\Io;
use Dot\Cli\Project;

/** Reescribe var/cache/routes.php para producción (comprobando JWT_SECRET) o, con --clear, la borra. */
final readonly class Cache implements Command
{
    private const string FILE = 'var/cache/routes.php';

    public function summary(): string { return 'cache [--clear]  Reconstruye la caché de rutas (o la borra)'; }

    public function run(Args $args, Io $io, Project $project): int
    {
        $file = $project->path(self::FILE);
        if ($args->flag('clear')) {
            if (!is_file($file)) {
                $io->line('No había caché de rutas');
                return 0;
            }
            unlink($file) || throw new \RuntimeException('No se pudo borrar ' . self::FILE);
            function_exists('opcache_invalidate') && opcache_invalidate($file, true);
            $io->line('Caché de rutas borrada');
            return 0;
        }
        $env = $project->env();
        // Kernel::boot falla si una ruta tiene roles sin JWT_SECRET; si lo hay, se exige el mínimo de producción.
        ($env->get('JWT_SECRET') ?? '') === '' || Jwt::fromEnv($env);
        $project->routes(); // valida sin escribir: una caché inválida no llega a disco
        $routes = $project->kernel(fresh: true)->router()->routes();
        $io->line('Caché de rutas escrita en ' . self::FILE . ' (' . count($routes) . ' rutas)');
        return 0;
    }
}
