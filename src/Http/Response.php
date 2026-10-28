<?php

declare(strict_types=1);

namespace Dot\Http;

/**
 * Respuesta HTTP inmutable; las cabeceras se guardan con claves en minúsculas.
 * after() añade tareas que emit() ejecuta tras enviar la respuesta (correo, avisos): no cambian ni el cuerpo ni el
 * tiempo de respuesta. handle() no las ejecuta; los tests y la CLI llaman a runAfter().
 *
 * @phpstan-type Headers array<string, string>
 */
final readonly class Response
{
    public const string JSON = 'application/json; charset=utf-8';
    private const int FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** @var Headers */
    public array $headers;

    /**
     * @param Headers $headers
     * @param list<\Closure(): mixed> $after tareas tras enviar; mejor con after()
     */
    public function __construct(
        public int $status = 200, array $headers = [], public string $body = '', private array $after = [],
    ) {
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
    #[\NoDiscard] public function withoutBody(): self { return clone($this, ['body' => '']); }

    /** @param \Closure(): mixed $task se ejecuta después de enviar la respuesta */
    #[\NoDiscard] public function after(\Closure $task): self
    {
        return clone($this, ['after' => [...$this->after, $task]]);
    }

    /** ejecuta las tareas de after(); un fallo se registra (clase y línea, sin el mensaje) y no para las demás */
    public function runAfter(): void
    {
        foreach ($this->after as $task) {
            try {
                $task();
            } catch (\Throwable $e) {
                error_log(sprintf('dot: tarea after() falló: %s en %s:%d', $e::class, $e->getFile(), $e->getLine()));
            }
        }
    }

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
        if ($this->after === []) {
            return;
        }
        // cierra la conexión con el cliente antes de las tareas (FrankenPHP, también en worker, o PHP-FPM)
        function_exists('frankenphp_finish_request') ? frankenphp_finish_request()
            : (function_exists('fastcgi_finish_request') ? fastcgi_finish_request() : flush());
        $this->runAfter();
    }
}
