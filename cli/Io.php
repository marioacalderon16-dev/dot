<?php

declare(strict_types=1);

namespace Dot\Cli;

/** Entrada y salida de la consola sobre streams (php://memory en los tests). */
final readonly class Io
{
    public const int FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * @param resource $out
     * @param resource $err
     * @param resource $in
     */
    public function __construct(private mixed $out, private mixed $err, private mixed $in) {}

    public static function std(): self { return new self(STDOUT, STDERR, STDIN); }

    public function line(string $text = ''): void { $this->write($this->out, $text); }

    public function err(string $text): void { $this->write($this->err, $text); }

    /** @param list<list<string>> $rows la primera fila es la cabecera */
    public function table(array $rows): void
    {
        $widths = [];
        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $widths[$i] = max($widths[$i] ?? 0, mb_strlen($cell));
            }
        }
        foreach ($rows as $row) {
            $pad = fn (string $c, int $i) => $c . str_repeat(' ', $widths[$i] - mb_strlen($c));
            $this->line(rtrim(implode('  ', array_map($pad, $row, array_keys($row)))));
        }
    }

    public function json(mixed $data): void
    {
        $this->line(json_encode($data, self::FLAGS));
    }

    /** una línea de la entrada (sin el salto) o todo lo que quede con $all; null al final */
    public function read(bool $all = false): ?string
    {
        $data = $all ? stream_get_contents($this->in) : fgets($this->in);
        return $data === false || ($data === '' && feof($this->in)) ? null : ($all ? $data : rtrim($data, "\r\n"));
    }

    /** @param resource $stream */
    private function write(mixed $stream, string $text): void
    {
        fwrite($stream, "$text\n");
        fflush($stream);
    }
}
