<?php

declare(strict_types=1);

namespace Dot\Http;

use Dot\Auth\User;
use Dot\Fail;

/**
 * Petición HTTP inmutable; fromGlobals() es el único punto que lee el entorno.
 *
 * @phpstan-import-type Headers from Response
 */
final readonly class Request
{
    /** @var array<mixed>|Fail cuerpo JSON decodificado una sola vez, o el 400 que dará al leerlo */
    private array|Fail $json;

    /**
     * @param array<mixed> $query
     * @param Headers $headers claves en minúsculas
     * @param array<string, string> $params
     * @param array<string, mixed> $attributes
     * @param string $remote REMOTE_ADDR, el par TCP; ip() decide si fiarse de X-Forwarded-For
     */
    public function __construct(
        public string $method, public string $path, public array $query = [], public array $headers = [],
        public string $body = '', public array $params = [], public array $attributes = [], public string $remote = '',
    ) {
        $this->json = self::decode($body, $headers['content-type'] ?? '');
    }

    /**
     * @param array<mixed>|null $json
     * @param Headers $headers
     */
    public static function create(string $method, string $uri, ?array $json = null, array $headers = []): self
    {
        [$path, $qs] = explode('?', $uri, 2) + [1 => ''];
        parse_str($qs, $query);
        $headers = array_change_key_case($headers) + ($json === null ? [] : ['content-type' => 'application/json']);
        $body = $json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR);
        return new self(strtoupper($method), $path, $query, $headers, $body);
    }

    public static function fromGlobals(): self
    {
        $server = array_filter($_SERVER, is_string(...));
        $headers = [];
        foreach ($server as $key => $value) {
            if (str_starts_with($key, 'HTTP_') || $key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtr(strtolower(str_starts_with($key, 'HTTP_') ? substr($key, 5) : $key), '_', '-')] = $value;
            }
        }
        $path = explode('?', $server['REQUEST_URI'] ?? '/', 2)[0];
        $body = file_get_contents('php://input') ?: '';
        $method = strtoupper($server['REQUEST_METHOD'] ?? 'GET');
        return new self($method, $path, $_GET, $headers, $body, remote: $server['REMOTE_ADDR'] ?? '');
    }

    /** IP del cliente: con $trustedHops > 0, la n-ésima de X-Forwarded-For por la derecha; si no vale, REMOTE_ADDR */
    public function ip(int $trustedHops = 0): string
    {
        $xff = array_map(trim(...), explode(',', $this->header('x-forwarded-for') ?? ''));
        $ip = $trustedHops > 0 ? ($xff[count($xff) - $trustedHops] ?? '') : $this->remote;
        foreach ([$ip, $this->remote] as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                return $candidate;
            }
        }
        return '0.0.0.0';
    }

    /** @return array<mixed> */
    public function json(): array { return $this->json instanceof Fail ? throw $this->json : $this->json; }
    public function header(string $name): ?string { return $this->headers[strtolower($name)] ?? null; }

    /** @return array<mixed> query + json + params (los params ganan) */
    public function input(): array
    {
        $json = $this->json();
        if ($json !== [] && array_is_list($json)) {
            throw Fail::badRequest('el cuerpo JSON debe ser un objeto, no una lista');
        }
        return $this->params + $json + $this->query;
    }

    /** @param array<string, string> $params */
    #[\NoDiscard] public function withParams(array $params): self { return clone($this, ['params' => $params]); }

    #[\NoDiscard] public function withAttribute(string $name, mixed $value): self
    {
        return clone($this, ['attributes' => [...$this->attributes, $name => $value]]);
    }

    public function attribute(string $name): mixed { return $this->attributes[$name] ?? null; }

    public function user(): ?User { return ($u = $this->attribute('user')) instanceof User ? $u : null; }

    /** @return array<mixed>|Fail */
    private static function decode(string $body, string $type): array|Fail
    {
        if ($body === '' || !str_contains(strtolower($type), 'json')) {
            return [];
        }
        $data = json_decode($body, true);
        return match (true) {
            json_last_error() !== JSON_ERROR_NONE => Fail::badRequest(json_last_error_msg()),
            is_array($data) => $data,
            default => Fail::badRequest('el cuerpo JSON debe ser un objeto'),
        };
    }
}
