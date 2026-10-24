<?php

declare(strict_types=1);

namespace Dot\Http;

/**
 * Respuesta HTTP inmutable; las cabeceras se guardan con claves en minúsculas.
 *
 * @phpstan-type Headers array<string, string>
 */
final readonly class Response
{
    public const string JSON = 'application/json; charset=utf-8';
    private const int FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** @var Headers */
    public array $headers;

    /** @param Headers $headers */
    public function __construct(public int $status = 200, array $headers = [], public string $body = '')
    {
        $this->headers = array_change_key_case($headers);
    }

    /** @param Headers $headers */
    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        return new self($status, ['content-type' => self::JSON, ...$headers], json_encode($data, self::FLAGS));
    }

    /** @param Headers $headers */
    public static function created(mixed $data, array $headers = []): self { return self::json($data, 201, $headers); }
    public static function noContent(): self { return new self(204); }

    /**
     * @param array<string, mixed> $details
     * @param Headers $headers
     */
    public static function error(
        int $status, string $error, string $message, array $details = [], array $headers = [],
    ): self {
        $body = ['status' => $status, 'code' => $error, 'message' => $message];
        $body += $details === [] ? [] : ['details' => $details];
        return self::json(['error' => $body], $status, $headers);
    }

    #[\NoDiscard] public function withHeader(string $name, string $value): self
    {
        return clone($this, ['headers' => [...$this->headers, strtolower($name) => $value]]);
    }

    #[\NoDiscard] public function withStatus(int $status): self { return clone($this, ['status' => $status]); }
    public function header(string $name): ?string { return $this->headers[strtolower($name)] ?? null; }
    public function data(): mixed
    {
        return $this->body === '' ? null : json_decode($this->body, true, flags: JSON_THROW_ON_ERROR);
    }

    public function emit(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header("$name: $value");
            }
        }
        echo $this->body;
    }
}
