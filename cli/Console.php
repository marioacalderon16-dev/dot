<?php

declare(strict_types=1);

namespace Dot\Cli;

/** Despacha `dot <comando> [args]`: ayuda, sugerencias ante erratas y errores sin traza (salvo -v). */
final readonly class Console
{
    /** @param array<string, Command> $commands nombre => comando; run() añade los de los plugins del proyecto */
    public function __construct(private array $commands) {}

    public static function default(): self
    {
        $all = [new Commands\NewProject(), new Commands\Serve(), new Commands\Routes(), new Commands\Call(),
            new Commands\Test(), new Commands\MakeEndpoint(), new Commands\Migrate(), new Commands\OpenApi(),
            new Commands\Mcp(), new Commands\Cache(), new Commands\KeyGenerate()];
        return new self(array_combine(array_map(fn (Command $c) => self::usage($c)[0], $all), $all));
    }

    /**
     * @param list<string> $argv sin el nombre del programa
     * @return int 0 bien, 1 error, 2 uso incorrecto (también InvalidArgumentException)
     */
    public function run(array $argv, Io $io, ?string $cwd = null): int
    {
        $name = array_shift($argv);
        $args = Args::parse($argv);
        $project = Project::locate($cwd ?? (getcwd() ?: '.'));
        try {
            $all = $project->plugins()->commands(Command::class, $this->commands, fn ($c) => self::usage($c)[0]);
        } catch (\Throwable $broken) {
            $all = $this->commands;
        }
        try {
            if ($name === null || $name === '--help' || $name === '-h') {
                $io->line('Uso: dot <comando> [argumentos] [--help]');
                foreach ($all as $n => $c) {
                    $io->line(sprintf('  %-15s %s', $n, self::usage($c)[2]));
                }
                isset($broken) && $io->err("Error en los plugins: {$broken->getMessage()}");
                return isset($broken) ? 1 : 0;
            }
            isset($broken) && throw $broken;
            $command = $all[$name] ?? null;
            if ($command === null) {
                return $this->unknown($io, 'Comando desconocido', $name, array_keys($all));
            }
            [, $usage, $what, $known] = self::usage($command);
            if ($args->flag('help')) {
                $io->line("Uso: dot $usage\n$what");
                return 0;
            }
            $bad = array_find(array_keys($args->options), fn ($o) => !in_array($o, [...$known, 'v'], true));
            if ($bad !== null) {
                return $this->unknown($io, 'Opción desconocida', "--$bad", array_map(fn (string $k) => "--$k", $known));
            }
            return $command->run($args, $io, $project);
        } catch (\Throwable $e) {
            $io->err('Error: ' . $e->getMessage());
            $args->flag('v') && $io->err($e::class . " en {$e->getFile()}:{$e->getLine()}\n{$e->getTraceAsString()}");
            return $e instanceof \InvalidArgumentException ? 2 : 1;
        }
    }

    /** @return array{string, string, string, list<string>} nombre, uso, descripción y nombres de opción */
    private static function usage(Command $c): array
    {
        [$usage, $what] = explode('  ', $c->summary(), 2) + [1 => ''];
        preg_match_all('~--([\w:-]+)~', $usage, $m);
        return [explode(' ', $usage)[0], $usage, $what, array_values(array_unique($m[1]))];
    }

    /** @param list<string> $choices */
    private function unknown(Io $io, string $what, string $given, array $choices): int
    {
        $near = array_filter($choices, fn (string $c) => levenshtein($given, $c) <= 3 || str_starts_with($c, $given));
        usort($near, fn (string $a, string $b) => levenshtein($given, $a) <=> levenshtein($given, $b));
        $hint = $near === [] ? '' : " ¿Quisiste decir «{$near[0]}»?";
        $io->err("$what «{$given}».$hint");
        return 2;
    }
}
