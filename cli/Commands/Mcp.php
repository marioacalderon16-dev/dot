<?php

declare(strict_types=1);

namespace Dot\Cli\Commands;

use Dot\Cli\Args;
use Dot\Cli\Command;
use Dot\Cli\Io;
use Dot\Cli\Project;
use Dot\Http\Request;

/** Servidor MCP por stdio: una petición JSON-RPC por línea de stdin, una respuesta por línea de stdout. */
final readonly class Mcp implements Command
{
    private const string PARSE_ERROR = '{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Parse error"}}';

    public function summary(): string { return 'mcp  Servidor MCP por stdio (token: DOT_TOKEN, del entorno o de .env)'; }

    public function run(Args $args, Io $io, Project $project): int
    {
        ini_set('display_errors', 'stderr');
        $kernel = $project->kernel();
        $kernel->router()->tools() !== [] || throw new \RuntimeException('No hay herramientas MCP (->mcp())');
        // .env (0600, fuera de git) evita poner el token en la configuración del cliente MCP
        $headers = ['content-type' => 'application/json', ...Project::bearer($project->env()->get('DOT_TOKEN'))];
        while (($line = $io->read()) !== null) {
            if (trim($line) === '') {
                continue;
            }
            if (!json_validate($line)) {
                $io->line(self::PARSE_ERROR);
                continue;
            }
            ob_start(); // un echo del endpoint no debe colarse en el canal JSON-RPC
            try {
                $response = $kernel->handle(new Request('POST', '/mcp', headers: $headers, body: $line));
            } finally {
                $noise = (string) ob_get_clean();
                $noise === '' || $io->err(rtrim($noise, "\n"));
            }
            $response->status === 202 || $io->line($response->body);
        }
        return 0;
    }
}
