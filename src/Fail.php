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
    public static function badRequest(string $reason): self { return new self(400, 'bad_request', 'Bad Request', ['reason' => $reason]); }

    /** @param list<string> $allow */
    public static function methodNotAllowed(array $allow): self
    {
        return new self(405, 'method_not_allowed', 'Method Not Allowed', ['allow' => $allow], ['allow' => implode(', ', $allow)]);
    }

    public function toResponse(): Response
    {
        return Response::error($this->status, $this->error, $this->getMessage(), $this->details, $this->headers);
    }
}
