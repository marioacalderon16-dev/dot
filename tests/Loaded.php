<?php

declare(strict_types=1);

namespace Dot\Tests;

/** Registro de los archivos de endpoints requeridos, para comprobar la carga perezosa. */
final class Loaded
{
    /** @var list<string> */
    public static array $files = [];
}
