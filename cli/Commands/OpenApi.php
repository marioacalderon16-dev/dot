<?php

declare(strict_types=1);

namespace Dot\Cli\Commands;

use Dot\Cli\Args;
use Dot\Cli\Command;
use Dot\Cli\Io;
use Dot\Cli\Project;
use Dot\Validation\JsonSchema;
use Dot\Validation\Schema;

/** Documento OpenAPI 3.1 de la tabla de rutas; en GET los campos van en la query, en el resto en el cuerpo. */
final readonly class OpenApi implements Command
{
    public function summary(): string
    {
        return 'openapi [--out=public/openapi.json]  Genera OpenAPI 3.1 (a stdout o a --out)';
    }

    public function run(Args $args, Io $io, Project $project): int
    {
        $env = $project->env();
        $router = $project->kernel(fresh: true, cache: false)->router();
        $paths = [];
        foreach ($router->routes() as $idx => $r) {
            $fields = $router->endpoint($idx)->schema->fields ?? [];
            $params = array_map(fn (string $p) => ['name' => $p, 'in' => 'path', 'required' => true,
                'schema' => isset($fields[$p]) ? JsonSchema::field($fields[$p]) : ['type' => 'string']], $r['params']);
            $rest = array_diff_key($fields, array_flip($r['params']));
            $get = $r['method'] === 'GET';
            foreach ($get ? $rest : [] as $name => $f) {
                $params[] = ['name' => $name, 'in' => 'query', 'required' => $f->required,
                    'schema' => JsonSchema::field($f)];
            }
            $op = ['operationId' => $r['tool']['name'] ?? self::operationId($r['method'], $r['path']),
                'tags' => [$r['group'] ?? 'default'], 'x-roles' => $r['roles'] ?? [],
                'security' => $r['roles'] === null ? [] : [['bearer' => []]]];
            $op += $params === [] ? [] : ['parameters' => $params];
            $op += $get || $rest === [] ? [] : ['requestBody' => ['required' => true,
                'content' => ['application/json' => ['schema' => JsonSchema::object(new Schema($rest))]]]];
            $op['responses'] = ['200' => ['description' => 'OK']]
                + ($r['roles'] === null ? [] : ['401' => ['description' => 'Sin token válido'],
                    '403' => ['description' => 'Sin permiso']])
                + ($fields === [] ? [] : ['422' => ['description' => 'Datos no válidos']]);
            $paths[$r['path']][strtolower($r['method'])] = $op;
        }
        ksort($paths);
        $doc = ['openapi' => '3.1.0',
            'info' => ['title' => $env->get('APP_NAME') ?: 'dot', 'version' => $env->get('APP_VERSION') ?: '1.0.0'],
            'paths' => $paths === [] ? new \stdClass() : $paths,
            'components' => ['securitySchemes' => [
                'bearer' => ['type' => 'http', 'scheme' => 'bearer', 'bearerFormat' => 'JWT'],
            ]]];
        $json = json_encode($doc, Io::FLAGS);
        if (($out = $args->opt('out')) === null) {
            $io->line($json);
            return 0;
        }
        $project->write($out, "$json\n");
        $io->line("OpenAPI escrito en $out");
        return 0;
    }

    private static function operationId(string $method, string $path): string
    {
        return strtolower($method) . (rtrim((string) preg_replace('~[^A-Za-z0-9]+~', '_', $path), '_') ?: '_root');
    }
}
