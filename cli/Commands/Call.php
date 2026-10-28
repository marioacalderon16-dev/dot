<?php

declare(strict_types=1);

namespace Dot\Cli\Commands;

use Dot\Auth\Jwt;
use Dot\Cli\Args;
use Dot\Cli\Command;
use Dot\Cli\Io;
use Dot\Cli\Project;
use Dot\Http\Request;

/** Llama a una ruta en proceso (Kernel::handle): estado en stderr, JSON en stdout, salida 1 si status ≥ 400. */
final readonly class Call implements Command
{
    public function summary(): string
    {
        return 'call METHOD /ruta [json|-] [--token=] [--as=ID --roles=a,b] [--json]'
            . '  Llama a una ruta en proceso (token: DOT_TOKEN)';
    }

    public function run(Args $args, Io $io, Project $project): int
    {
        [$method, $uri] = [$args->arg(0), $args->arg(1)];
        if ($method === null || $uri === null || !str_starts_with($uri, '/')) {
            throw new \InvalidArgumentException('Uso: dot call METHOD /ruta [json|-]');
        }
        $body = $args->arg(2);
        $body = $body === '-' ? $io->read(true) : $body;
        $json = $body === null || trim($body) === '' ? null : json_decode($body, true);
        $json === null || is_array($json) || throw new \InvalidArgumentException('El cuerpo debe ser un objeto JSON');
        if ($json === null && $body !== null && trim($body) !== '') {
            throw new \InvalidArgumentException('El cuerpo no es JSON válido');
        }
        $headers = Project::bearer(self::token($args, $io, $project));
        $response = $project->kernel()->handle(Request::create($method, $uri, $json, $headers));
        $io->err("HTTP $response->status");
        if ($args->flag('json')) {
            $io->json(['status' => $response->status, 'body' => $response->data()]);
        } elseif ($response->body !== '') {
            $io->line($response->body);
        }
        $response->runAfter();
        return $response->status < 400 ? 0 : 1;
    }

    private static function token(Args $args, Io $io, Project $project): ?string
    {
        if (($as = $args->opt('as')) !== null) {
            $project->debug() || throw new \RuntimeException('--as solo funciona con APP_DEBUG=1');
            $roles = array_values(array_filter(explode(',', $args->opt('roles') ?? '')));
            return Jwt::fromEnv($project->env(), true)->issue($as, $roles);
        }
        $args->flag('roles') && $io->err('Aviso: --roles no tiene efecto sin --as');
        $env = getenv('DOT_TOKEN');
        $token = $args->opt('token');
        $token === null || $io->err('Aviso: --token queda visible en ps y en el historial; mejor DOT_TOKEN');
        if (is_string($env) && $env !== '') {
            $token === null || $io->err('Aviso: DOT_TOKEN y --token a la vez; se usa DOT_TOKEN');
            return $env;
        }
        return $token;
    }
}
