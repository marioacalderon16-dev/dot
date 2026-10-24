<?php

declare(strict_types=1);

namespace Dot\Cli\Commands;

use Dot\Auth\Groups;
use Dot\Cli\Args;
use Dot\Cli\Command;
use Dot\Cli\Io;
use Dot\Cli\Project;

/** Crea endpoints/<nombre>.php (y, con --action, app/Actions/X.php si no existe); nunca sobrescribe. */
final readonly class MakeEndpoint implements Command
{
    private const array METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
    private const string NAME = '~^[a-z][a-z0-9_-]*(/[a-z][a-z0-9_-]*)*$~';
    /** palabras reservadas de PHP que no pueden ser nombre de clase (sin distinguir mayúsculas) */
    private const array RESERVED = ['abstract', 'and', 'array', 'as', 'bool', 'break', 'callable', 'case', 'catch',
        'class', 'clone', 'const', 'continue', 'declare', 'default', 'do', 'echo', 'else', 'elseif', 'empty',
        'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile', 'enum', 'eval', 'exit', 'extends',
        'false', 'final', 'finally', 'float', 'fn', 'for', 'foreach', 'function', 'global', 'goto', 'if', 'implements',
        'include', 'instanceof', 'insteadof', 'int', 'interface', 'isset', 'iterable', 'list', 'match', 'mixed',
        'namespace', 'never', 'new', 'null', 'object', 'or', 'parent', 'print', 'private', 'protected', 'public',
        'readonly', 'require', 'return', 'self', 'static', 'string', 'switch', 'throw', 'trait', 'true', 'try',
        'unset', 'use', 'var', 'void', 'while', 'xor', 'yield'];

    public function summary(): string
    {
        return 'make:endpoint <nombre> --method= --path= --group= [--action=X] [--mcp="descripción"]'
            . '  Crea un endpoint (y la acción, si no existe)';
    }

    public function run(Args $args, Io $io, Project $project): int
    {
        $name = $args->arg(0) ?? '';
        $method = strtoupper($args->opt('method') ?? '');
        [$path, $group, $action] = [$args->opt('path') ?? '', $args->opt('group') ?? '', $args->opt('action')];
        $errors = array_filter([
            preg_match(self::NAME, $name) === 1 ? null : "nombre «{$name}» no válido (p. ej. users/show)",
            in_array($method, self::METHODS, true) ? null : '--method: ' . implode(', ', self::METHODS),
            str_starts_with($path, '/') ? null : '--path debe empezar por /',
            $group !== '' ? null : '--group es obligatorio (p. ej. --group=public)',
            $action === null ? null : self::invalidAction($action),
        ]);
        $errors === [] || throw new \InvalidArgumentException(implode('; ', $errors));
        try {
            Groups::fromFile($project->path('config/groups.php'))->roles($group);
        } catch (\LogicException $e) {
            throw new \InvalidArgumentException($e->getMessage(), previous: $e);
        }
        $handler = $action === null ? "fn (array \$input) => ['ok' => true]" : "\\App\\Actions\\$action::class";
        $mcp = ($d = $args->opt('mcp')) === null ? '' : "\n    ->mcp(" . var_export($d, true) . ')';
        $code = "<?php\n\ndeclare(strict_types=1);\n\nuse Dot\\Endpoint;\n\n/** @var \\Dot\\Db\\Db \$db */\n\n"
            . 'return Endpoint::' . strtolower($method) . '(' . var_export($path, true) . ", $handler)\n"
            . '    ->group(' . var_export($group, true) . ")$mcp;\n";
        $project->create("endpoints/$name.php", $code);
        $io->line("Creado endpoints/$name.php");
        if ($action !== null && !is_file($project->path("app/Actions/$action.php"))) {
            $project->create("app/Actions/$action.php", self::action($action));
            $io->line("Creado app/Actions/$action.php");
        }
        return 0;
    }

    private static function invalidAction(string $action): ?string
    {
        return match (true) {
            preg_match('~^[A-Z][A-Za-z0-9]*$~', $action) !== 1 => "--action «{$action}» no válida (StudlyCase)",
            in_array(strtolower($action), self::RESERVED, true) => "--action «{$action}» es palabra reservada de PHP",
            default => null,
        };
    }

    /** clase final con rules() estático y __invoke($data, $user) */
    private static function action(string $name): string
    {
        return <<<PHP
            <?php

            declare(strict_types=1);

            namespace App\\Actions;

            use Dot\\Auth\\User;

            final class $name
            {
                /** @return array<string, string> reglas del Validator, p. ej. ['email' => 'required|email'] */
                public static function rules(): array
                {
                    return [];
                }

                /** @param array<string, mixed> \$data entrada ya validada */
                public function __invoke(array \$data, ?User \$user): mixed
                {
                    return ['ok' => true];
                }
            }

            PHP;
    }
}
