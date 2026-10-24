<?php

declare(strict_types=1);

namespace Dot\Cli\Commands;

use Dot\Cli\Args;
use Dot\Cli\Command;
use Dot\Cli\Io;
use Dot\Cli\Project;

/** Servidor de desarrollo: FrankenPHP si está en el PATH; si no, php -S con cli/router.php. */
final readonly class Serve implements Command
{
    public function summary(): string
    {
        return 'serve [--host=127.0.0.1] [--port=8000]  Arranca el servidor de desarrollo';
    }

    public function run(Args $args, Io $io, Project $project): int
    {
        $host = $args->opt('host', '127.0.0.1') ?? '';
        $range = ['options' => ['min_range' => 1, 'max_range' => 65535]];
        $port = filter_var($args->opt('port', '8000'), FILTER_VALIDATE_INT, $range);
        if (preg_match('~^[\w.-]+$|^\[[\da-fA-F:]+\]$~', $host) !== 1 || $port === false) {
            throw new \InvalidArgumentException('--host o --port no válidos');
        }
        if (!in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true)) {
            $io->err("Aviso: el servidor queda expuesto a la red ($host)");
        }
        $franken = self::which('frankenphp');
        [$bin, $argv] = $franken !== null
            ? [$franken, ['php-server', '--listen', "$host:$port", '--root', 'public/']]
            : [PHP_BINARY, ['-S', "$host:$port", '-t', 'public', dirname(__DIR__) . '/router.php']];
        $io->line("Dot en http://$host:$port (Ctrl+C para parar)");
        chdir($project->root);
        if (function_exists('pcntl_exec')) {
            pcntl_exec($bin, $argv);
        }
        $proc = proc_open([$bin, ...$argv], [STDIN, STDOUT, STDERR], $pipes);
        return $proc === false ? 1 : proc_close($proc);
    }

    /** busca $bin en el PATH; ignora las entradas relativas, «.» y las vacías */
    private static function which(string $bin): ?string
    {
        foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '') as $dir) {
            if (str_starts_with($dir, '/') && is_file("$dir/$bin") && is_executable("$dir/$bin")) {
                return "$dir/$bin";
            }
        }
        return null;
    }
}
