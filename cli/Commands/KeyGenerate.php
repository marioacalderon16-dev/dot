<?php

declare(strict_types=1);

namespace Dot\Cli\Commands;

use Dot\Cli\Args;
use Dot\Cli\Command;
use Dot\Cli\Io;
use Dot\Cli\Project;

/** Genera JWT_SECRET o APP_KEY (base64url de 32 bytes) en .env: con flock, atómico y con modo 0600. */
final readonly class KeyGenerate implements Command
{
    private const array KEYS = ['JWT_SECRET', 'APP_KEY'];

    public function summary(): string
    {
        return 'key:generate [--key=JWT_SECRET|APP_KEY] [--force]  Genera un secreto en .env';
    }

    public function run(Args $args, Io $io, Project $project): int
    {
        $key = $args->opt('key', 'JWT_SECRET');
        if (!in_array($key, self::KEYS, true)) {
            throw new \InvalidArgumentException('--key debe ser ' . implode(' o ', self::KEYS));
        }
        if (!self::put($project, $key, $args->flag('force'))) {
            throw new \RuntimeException("$key ya tiene valor en .env; usa --force para reemplazarlo");
        }
        $io->line("$key escrito en .env");
        return 0;
    }

    /** @return bool false si $key ya tenía valor y no se fuerza */
    public static function put(Project $project, string $key, bool $force = false): bool
    {
        $lock = self::lock($file = $project->path('.env'));
        try {
            $env = (string) stream_get_contents($lock);
            $line = "~^((?:export[ \\t]+)?{$key}[ \\t]*=)([^\\r\\n]*)~m";
            if (!$force && preg_match($line, $env, $m) === 1 && trim($m[2], " \t\"'") !== '') {
                return false;
            }
            $value = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $env = preg_match($line, $env) === 1 ? (string) preg_replace($line, '${1}' . $value, $env, 1)
                : rtrim($env, "\r\n") . ($env === '' ? '' : "\n") . "$key=$value\n";
            $project->write('.env', $env, 0o600);
            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * flock exclusivo sobre $file; si otro proceso lo reemplazó (rename) mientras esperábamos, se reabre.
     *
     * @return resource
     */
    private static function lock(string $file): mixed
    {
        while (true) {
            $h = fopen($file, 'c+');
            if ($h === false || !flock($h, LOCK_EX)) {
                throw new \RuntimeException("No se pudo bloquear $file");
            }
            clearstatcache(true, $file);
            [$open, $now] = [fstat($h), @stat($file)];
            if ($open !== false && $now !== false && $open['ino'] === $now['ino']) {
                return $h;
            }
            fclose($h);
        }
    }
}
