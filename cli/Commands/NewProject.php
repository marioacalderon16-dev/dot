<?php

declare(strict_types=1);

namespace Dot\Cli\Commands;

use Dot\Cli\Args;
use Dot\Cli\Command;
use Dot\Cli\Io;
use Dot\Cli\Project;

/**
 * Crea un proyecto desde skeleton/ (+ skeleton-auth/ con --auth), .env con secretos nuevos y composer install.
 * Dot se descarga de GitHub; con --local se enlaza este checkout (para desarrollar Dot).
 */
final readonly class NewProject implements Command
{
    private const string REPO = 'https://github.com/marioacalderon16-dev/dot';

    public function summary(): string { return 'new <dir> [--auth] [--local] [--no-install]  Crea un proyecto'; }

    public function run(Args $args, Io $io, Project $project): int
    {
        $dir = $args->arg(0) ?? throw new \InvalidArgumentException('Falta el directorio: dot new <dir>');
        $target = str_starts_with($dir, '/') ? $dir : (getcwd() ?: '.') . "/$dir";
        $existed = file_exists($target);
        if ($existed && (!is_dir($target) || (scandir($target) ?: []) !== ['.', '..'])) {
            throw new \RuntimeException("El destino $dir no está vacío");
        }
        $dot = dirname(__DIR__, 2);
        try {
            self::copy("$dot/skeleton", $target);
            $args->flag('auth') && self::copy("$dot/skeleton-auth", $target);
            is_dir("$target/var") || mkdir("$target/var");
            $new = new Project($target);
            $new->write('composer.json', self::composer($new, $dot, $args->flag('local')));
            $name = 'APP_NAME=' . (preg_replace('~[^\w-]~', '-', basename($target)) ?? 'api');
            $env = preg_replace('~^APP_NAME=.*$~m', $name, (string) file_get_contents($new->path('.env.example')));
            $new->write('.env', (string) $env, 0o600);
            KeyGenerate::put($new, 'JWT_SECRET');
            KeyGenerate::put($new, 'APP_KEY');
        } catch (\Throwable $e) {
            self::remove($target, $existed);
            throw $e;
        }
        $io->line("Proyecto creado en $dir");
        if ($args->flag('no-install')) {
            return 0;
        }
        $proc = @proc_open(['composer', 'install', '--no-interaction'], [STDIN, STDOUT, STDERR], $pipes, $target);
        if ($proc === false || proc_close($proc) !== 0) {
            $io->err("composer no encontrado/falló: ejecuta composer install en $dir");
            return 1;
        }
        return 0;
    }

    /** copia el esqueleto sin seguir enlaces simbólicos */
    private static function copy(string $from, string $to): void
    {
        is_dir($to) || mkdir($to, 0o777, true);
        foreach (self::walk($from) as $file) {
            $dest = $to . substr($file->getPathname(), strlen($from));
            $ok = $file->isDir() ? is_dir($dest) || mkdir($dest) : copy($file->getPathname(), $dest);
            $ok || throw new \RuntimeException("No se pudo copiar {$file->getPathname()}");
        }
    }

    /** deshace un `new` a medias: vacía el destino y lo borra si lo creamos nosotros (sin seguir enlaces) */
    private static function remove(string $dir, bool $keep): void
    {
        foreach (is_dir($dir) ? self::walk($dir, true) : [] as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        $keep || !is_dir($dir) || rmdir($dir);
    }

    /** @return iterable<\SplFileInfo> padres antes que hijos sin enlaces o, para borrar, hijos primero y con enlaces */
    private static function walk(string $dir, bool $undo = false): iterable
    {
        $mode = $undo ? \RecursiveIteratorIterator::CHILD_FIRST : \RecursiveIteratorIterator::SELF_FIRST;
        $files = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
        $it = new \RecursiveIteratorIterator($files, $mode);
        foreach ($it as $file) {
            if ($file instanceof \SplFileInfo && ($undo || !$file->isLink())) {
                yield $file;
            }
        }
    }

    /** el del esqueleto + dot/dot (trae el plugin de correo): de GitHub, o de este checkout con --local */
    private static function composer(Project $new, string $dot, bool $local): string
    {
        $json = json_decode((string) file_get_contents($new->path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
        $json = is_array($json) ? $json : [];
        $json['require'] = ['php' => '^8.5', 'dot/dot' => $local ? '*' : 'dev-main'];
        $repo = $local ? ['type' => 'path', 'url' => $dot] : ['type' => 'vcs', 'url' => self::REPO];
        $json += ['repositories' => [$repo], 'minimum-stability' => 'dev'];
        $json['prefer-stable'] = true;
        return json_encode($json, Io::FLAGS) . "\n";
    }
}
