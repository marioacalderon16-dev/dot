<?php

declare(strict_types=1);

namespace Dot\Cli\Commands;

use Dot\Cli\Args;
use Dot\Cli\Command;
use Dot\Cli\Io;
use Dot\Cli\Project;
use Dot\Cli\Testing\Runner;
use Dot\Db\Db;
use Dot\Http\Request;

/** tests/*_test.php del proyecto; con --smoke, cada GET público sin {param} debe responder < 500. */
final readonly class Test implements Command
{
    public function summary(): string { return 'test [filtro] [--smoke [--db=env]]  Ejecuta los tests'; }

    public function run(Args $args, Io $io, Project $project): int
    {
        if (!$args->flag('smoke')) {
            return Runner::run(glob($project->path('tests/*_test.php')) ?: [], $args->arg(0) ?? '', $io);
        }
        $db = $args->opt('db') === 'env' ? $project->db() : Db::memory();
        $project->migrator($db)->run();
        $kernel = $project->kernel(['db' => $db], fresh: true, cache: false);
        $failed = 0;
        foreach ($kernel->router()->routes() as $r) {
            if ($r['method'] !== 'GET' || $r['roles'] !== null || $r['params'] !== []) {
                continue;
            }
            $status = $kernel->handle(Request::create('GET', $r['path']))->status;
            if ($status >= 500) {
                $failed++;
                $io->line("✗ GET {$r['path']} → $status ({$r['file']})");
            }
        }
        $io->line($failed === 0 ? '✓ smoke sin errores 5xx' : "✗ smoke: $failed rutas con 5xx");
        return $failed === 0 ? 0 : 1;
    }
}
