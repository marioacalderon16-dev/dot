<?php

declare(strict_types=1);

namespace Dot;

use Dot\Http\Response;

/**
 * Única excepción HTTP: el kernel la convierte en la respuesta JSON de error.
 *
 * @phpstan-import-type Headers from Response
 */
class Fail extends \RuntimeException
{
    private const array CODES = [
        400 => 'bad_request',
        401 => 'unauthorized',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        409 => 'conflict',
        410 => 'gone',
        413 => 'payload_too_large',
        415 => 'unsupported_media_type',
        422 => 'invalid',
        429 => 'too_many_requests',
        503 => 'unavailable',
    ];

    /**
     * @param array<string, mixed> $details
     * @param Headers $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $error,
        string $message,
        public readonly array $details = [],
        public readonly array $headers = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public static function notFound(): self { return new self(404, 'not_found', 'Not Found'); }

    public static function badRequest(string $reason): self
    {
        return new self(400, 'bad_request', 'Bad Request', ['reason' => $reason]);
    }

    public static function unauthorized(?\Throwable $cause = null): self
    {
        return new self(401, 'unauthorized', 'Unauthorized', [], ['www-authenticate' => 'Bearer'], $cause);
    }

    public static function forbidden(string $message = 'Forbidden', ?\Throwable $cause = null): self
    {
        return new self(403, 'forbidden', $message, previous: $cause);
    }

    /** @param array<string, mixed> $details */
    public static function conflict(string $message = 'Conflict', array $details = []): self
    {
        return new self(409, 'conflict', $message, $details);
    }

    /** @param array<string, list<string>> $errors campo => mensajes */
    public static function invalid(array $errors): self
    {
        if ($errors === []) {
            throw new \InvalidArgumentException('Fail::invalid() necesita al menos un error');
        }
        return new self(422, 'invalid', 'Los datos enviados no son válidos', $errors);
    }

    /** @param array<string, mixed> $details */
    public static function with(int $status, string $message, array $details = []): self
    {
        return new self($status, self::CODES[$status] ?? "http_$status", $message, $details);
    }

    /** @param list<string> $allow */
    public static function methodNotAllowed(array $allow): self
    {
        $header = ['allow' => implode(', ', $allow)];
        return new self(405, 'method_not_allowed', 'Method Not Allowed', ['allow' => $allow], $header);
    }

    /** @param bool $debug añade la causa (previous) en details.cause */
    public function toResponse(bool $debug = false): Response
    {
        $cause = $debug ? $this->getPrevious()?->getMessage() : null;
        $details = $cause === null ? $this->details : [...$this->details, 'cause' => $cause];
        return Response::error($this->status, $this->error, $this->getMessage(), $details, $this->headers);
    }
}
