<?php

declare(strict_types=1);

namespace Dot\Http;

use Dot\Db\Db;
use Dot\Endpoint;
use Dot\Fail;

/**
 * Stage tras Authenticate para rutas ->idempotent(): la misma Idempotency-Key (por método, ruta, usuario)
 * repite la respuesta guardada; con otros datos da 422 y, mientras la primera sigue en curso, 409.
 */
final class Idempotency
{
    private const string TABLE = 'CREATE TABLE IF NOT EXISTS dot_idempotency ("key" TEXT PRIMARY KEY, fp TEXT, '
        . 'status INT NOT NULL, headers TEXT, body TEXT, created BIGINT NOT NULL, expires BIGINT NOT NULL); '
        . 'CREATE INDEX IF NOT EXISTS dot_idempotency_expires ON dot_idempotency (expires)';
    private const string RESERVE = 'INSERT INTO dot_idempotency ("key", fp, status, created, expires) '
        . 'VALUES (?, ?, 0, ?, ?) ON CONFLICT DO NOTHING';

    private bool $ready = false;

    public function __construct(private readonly Db $db) {}

    /** JSON con las claves ordenadas a cualquier profundidad */
    public static function canonical(mixed $v): string { return json_encode(self::sort($v), JSON_THROW_ON_ERROR); }

    /** @param \Closure(Request): Response $next */
    public function __invoke(Request $r, Endpoint $e, \Closure $next): Response
    {
        $key = $r->header('idempotency-key');
        if (!is_int($ttl = $e->meta['idempotent'] ?? null) || $key === null) {
            return $next($r);
        }
        if (preg_match('~^[\x20-\x7e]{1,255}$~D', $key) !== 1) {
            throw Fail::badRequest('Idempotency-Key debe tener de 1 a 255 caracteres ASCII imprimibles');
        }
        $id = hash('sha256', self::canonical([$r->method, $r->path, $r->user()->id ?? 'anon', $key]));
        $fp = hash('sha256', self::canonical($r->input()));
        $this->ready = $this->ready || $this->db->exec(self::TABLE) >= 0;
        $now = time();
        $this->db->run('DELETE FROM dot_idempotency WHERE expires < ?', [$now]);
        $hold = (int) ini_get('max_execution_time') ?: 60; // tras esto, una reserva sin respuesta se da por colgada
        $stale = 'UPDATE dot_idempotency SET created = ? WHERE "key" = ? AND fp = ? AND status = 0 AND created < ?';
        if ($this->db->run(self::RESERVE, [$id, $fp, $now, $now + $ttl])->rowCount() === 0
            && $this->db->run($stale, [$now, $id, $fp, $now - $hold])->rowCount() === 0) {
            return $this->replay($id, $fp);
        }
        try {
            $res = $next($r);
        } catch (\Throwable $x) {
            $this->forget($id);
            throw $x;
        }
        if ($res->status >= 400) { // solo se guardan los éxitos: un error se puede reintentar con la misma clave
            $this->forget($id);
            return $res;
        }
        $keep = array_filter(['content-type' => $res->header('content-type'), 'location' => $res->header('location')]);
        $save = 'UPDATE dot_idempotency SET status = ?, headers = ?, body = ? WHERE "key" = ?';
        $this->db->run($save, [$res->status, json_encode($keep, JSON_THROW_ON_ERROR), $res->body, $id]);
        return $res;
    }

    private function replay(string $id, string $fp): Response
    {
        $row = $this->db->rawFirst('SELECT fp, status, headers, body FROM dot_idempotency WHERE "key" = ?', [$id]);
        if (($row['fp'] ?? $fp) !== $fp) {
            $message = 'Esta Idempotency-Key ya se usó con otros datos; usa otra clave.';
            throw new Fail(422, 'idempotency_mismatch', $message);
        }
        if (!is_numeric($status = $row['status'] ?? 0) || $status < 100) {
            $message = 'Ya hay una petición en curso con esta Idempotency-Key.';
            throw new Fail(409, 'in_progress', $message, headers: ['retry-after' => '1']);
        }
        $saved = json_decode(is_string($row['headers'] ?? null) ? $row['headers'] : '', true);
        $saved = is_array($saved) ? $saved : [];
        $headers = ['content-type' => $saved['content-type'] ?? null, 'location' => $saved['location'] ?? null];
        $headers = [...array_filter($headers, is_string(...)), 'idempotent-replayed' => 'true'];
        return new Response((int) $status, $headers, is_string($row['body'] ?? null) ? $row['body'] : '');
    }

    /** Libera la reserva para que el cliente pueda reintentar. */
    private function forget(string $id): void { $this->db->run('DELETE FROM dot_idempotency WHERE "key" = ?', [$id]); }

    private static function sort(mixed $v): mixed
    {
        is_array($v) && !array_is_list($v) && ksort($v);
        return is_array($v) ? array_map(self::sort(...), $v) : $v;
    }
}
