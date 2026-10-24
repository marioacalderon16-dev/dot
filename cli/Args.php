<?php

declare(strict_types=1);

namespace Dot\Cli;

/** Argumentos de la línea de órdenes: posicionales, --k=v, --flag y -v. */
final readonly class Args
{
    /**
     * @param list<string> $positional
     * @param array<string, string|true> $options
     */
    public function __construct(public array $positional = [], public array $options = []) {}

    /** @param list<string> $argv sin el nombre del programa */
    public static function parse(array $argv): self
    {
        $positional = $options = [];
        foreach ($argv as $a) {
            if (preg_match('~^--?([A-Za-z][\w:-]*)(?:=(.*))?$~s', $a, $m) === 1) {
                $options[$m[1]] = $m[2] ?? true;
            } else {
                $positional[] = $a;
            }
        }
        return new self($positional, $options);
    }

    public function arg(int $i, ?string $default = null): ?string { return $this->positional[$i] ?? $default; }

    /** valor de --k=v; un --k sin valor cuenta como vacío */
    public function opt(string $name, ?string $default = null): ?string
    {
        $v = $this->options[$name] ?? null;
        return $v === null ? $default : ($v === true ? '' : $v);
    }

    public function flag(string $name): bool { return isset($this->options[$name]); }
}
