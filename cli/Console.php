<?php

declare(strict_types=1);

namespace Dot\Cli;

/** Despacha `dot <comando> [args]`: ayuda, sugerencias ante erratas y errores sin traza (salvo -v). */
final readonly class Console
{
    /** @param array<string, Command> $commands nombre => comando */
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
        if ($name === null || $name === '--help' || $name === '-h') {
            $io->line('Uso: dot <comando> [argumentos] [--help]');
            foreach ($this->commands as $n => $c) {
                $io->line(sprintf('  %-15s %s', $n, self::usage($c)[2]));
            }
            return 0;
        }
        $command = $this->commands[$name] ?? null;
        if ($command === null) {
            return $this->unknown($io, 'Comando desconocido', $name, array_keys($this->commands));
        }
        $args = Args::parse($argv);
        [, $usage, $what, $known] = self::usage($command);
        if ($args->flag('help')) {
            $io->line("Uso: dot $usage\n$what");
            return 0;
        }
        foreach (array_keys($args->options) as $opt) {
            if (!in_array($opt, [...$known, 'v'], true)) {
                $flags = array_map(fn (string $k) => "--$k", $known);
                return $this->unknown($io, 'Opción desconocida', "--$opt", $flags);
            }
        }
        try {
            return $command->run($args, $io, Project::locate($cwd ?? (getcwd() ?: '.')));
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
