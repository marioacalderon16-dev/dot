<?php

declare(strict_types=1);

namespace App\Auth;

use Dot\Db\Db;
use Dot\Env;
use Dot\Fail;

/**
 * Límite de intentos en la DB (vale con varios procesos o réplicas), por ventana de AUTH_WINDOW segundos:
 * - p: email+IP, AUTH_MAX_PAIR fallos;
 * - e: email desde cualquier IP, AUTH_MAX_EMAIL; solo frena a quien ya falló desde su IP, para que un tercero
 *   no pueda bloquear la cuenta: el dueño entra desde una IP limpia con su contraseña;
 * - i: IP con cualquier email, AUTH_MAX_IP;
 * - r: registros por IP, AUTH_MAX_REGISTER;
 * - <tipo>:i: y <tipo>:e: peticiones de correo o de token (verify, forgot, reset…) por IP (AUTH_MAX_MAIL_IP, 429)
 *   y por email (AUTH_MAX_MAIL: sin 429, solo deja de enviar, para que un tercero no bloquee a la víctima).
 * El intento se apunta ANTES de comprobar el hash y se cuenta después: N peticiones en paralelo no pasan del máximo.
 */
final readonly class LoginThrottle
{
    public function __construct(private Db $db, private Env $env) {}

    /** reserva un intento de login (429 si no cabe); devuelve su id para succeed() */
    public function begin(string $email, string $ip): string
    {
        [$pair, $mail, $addr] = $this->keys($email, $ip);
        $maxPair = $this->int('AUTH_MAX_PAIR', 5);
        $maxIp = $this->int('AUTH_MAX_IP', 50);
        $this->deny($pair, $maxPair);
        $this->deny($addr, $maxIp);
        $this->count($pair) > 0 && $this->deny($mail, $this->int('AUTH_MAX_EMAIL', 20));
        $attempt = $this->record([$pair, $mail, $addr]);
        if ($this->count($pair) > $maxPair || $this->count($addr) > $maxIp) {
            $this->db->table('auth_attempts')->where('attempt', $attempt)->delete();
            $over = $this->count($pair) >= $maxPair;
            $this->deny($over ? $pair : $addr, $over ? $maxPair : $maxIp, force: true);
        }
        return $attempt;
    }

    /** login correcto: retira el intento y los fallos de email+IP; los de email e IP siguen contando */
    public function succeed(string $attempt, string $email, string $ip): void
    {
        $this->db->table('auth_attempts')->where('attempt', $attempt)->delete();
        $this->db->table('auth_attempts')->where('k', $this->keys($email, $ip)[0])->delete();
    }

    /** registro: cuenta antes de calcular el hash; 429 a partir de AUTH_MAX_REGISTER por IP */
    public function register(string $ip): void { $this->limit("r:$ip", $this->int('AUTH_MAX_REGISTER', 10)); }

    /**
     * $kind (verify, forgot…): 429 por IP; se cuenta antes de hacer nada. Devuelve false si $email pasó su límite:
     * quien llama responde lo mismo sin enviar el correo.
     */
    public function mail(string $kind, string $ip, ?string $email = null): bool
    {
        $this->limit("$kind:i:$ip", $this->int('AUTH_MAX_MAIL_IP', 20));
        try {
            $key = $email === null ? null : "$kind:e:" . hash('sha256', Users::normalize($email));
            $key === null || $this->limit($key, $this->int('AUTH_MAX_MAIL', 3));
            return true;
        } catch (Fail $e) {
            $e->status === 429 || throw $e;
            return false;
        }
    }

    /** apunta un uso de $key; 429 si ya hay $max en la ventana (también si pierde la carrera) */
    private function limit(string $key, int $max): void
    {
        $this->deny($key, $max);
        $attempt = $this->record([$key]);
        if ($this->count($key) > $max) {
            $this->db->table('auth_attempts')->where('attempt', $attempt)->delete();
            $this->deny($key, $max, force: true);
        }
    }

    /** @return array{string, string, string} claves p:, e: e i: */
    private function keys(string $email, string $ip): array
    {
        $email = Users::normalize($email);
        return ['p:' . hash('sha256', "$email|$ip"), 'e:' . hash('sha256', $email), "i:$ip"];
    }

    /** @param list<string> $keys */
    private function record(array $keys): string
    {
        $now = time();
        $this->db->table('auth_attempts')->where('at', '<=', $now - $this->window())->delete();
        $attempt = bin2hex(random_bytes(8));
        foreach ($keys as $k) {
            $this->db->table('auth_attempts')->insert(['k' => $k, 'at' => $now, 'attempt' => $attempt]);
        }
        return $attempt;
    }

    private function count(string $key): int
    {
        return $this->db->table('auth_attempts')->where('k', $key)->where('at', '>', time() - $this->window())->count();
    }

    /**
     * 429 con Retry-After: hasta que caduque el intento que deja la cuenta por debajo del máximo.
     * $force (perdió la carrera tras apuntarse) lanza aunque, ya retirado su intento, la cuenta quepa.
     */
    private function deny(string $key, int $max, bool $force = false): void
    {
        $now = time();
        $q = $this->db->table('auth_attempts')->where('k', $key)->where('at', '>', $now - $this->window());
        $n = $q->count();
        if ($n < $max && !$force) {
            return;
        }
        $at = $n >= $max ? $q->orderBy('at')->offset($n - $max)->value('at') : null;
        $retry = is_numeric($at) ? max(1, (int) $at + $this->window() - $now) : 1;
        throw new Fail(429, 'too_many_requests', 'Demasiados intentos: espera antes de volver a probar',
            ['retry_after' => $retry], ['retry-after' => (string) $retry]);
    }

    private function window(): int { return $this->int('AUTH_WINDOW', 900); }

    private function int(string $key, int $default): int
    {
        $v = filter_var($this->env->get($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return is_int($v) ? $v : $default;
    }
}
