<?php

declare(strict_types=1);

namespace Dot\Cli;

/** Un comando de `dot`. La Console deriva de summary() el nombre (primera palabra) y las opciones (--x). */
interface Command
{
    /** uso, dos espacios y descripción, p. ej. "routes [--json] [--mcp]  Lista las rutas" */
    public function summary(): string;

    /** @return int código de salida (0 bien, 1 error, 2 uso incorrecto) */
    public function run(Args $args, Io $io, Project $project): int;
}
