<?php

declare(strict_types=1);

// Uso: php bin/prune.php   (una vez al día: cron o un servicio cron de Railway)
// Borra los tokens de un solo uso caducados, los intentos fuera de AUTH_WINDOW y las cuentas que nunca verificaron
// su email con más de AUTH_PRUNE_DAYS días (7); nunca un admin.

use Dot\Db\Db;
use Dot\Env;

$root = dirname(__DIR__);
require "$root/vendor/autoload.php";

try {
    $env = new Env([...Env::read("$root/.env"), ...getenv()]);
    $db = Db::fromUrl($env->get('DATABASE_URL'), $root);
    $int = static function (string $key, int $default) use ($env): int {
        $v = filter_var($env->get($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return is_int($v) ? $v : $default;
    };
    $now = time();
    $done = $db->transaction(function () use ($db, $int, $now): array {
        $tokens = $db->table('auth_tokens')->where('expires_at', '<=', $now)->delete();
        $attempts = $db->table('auth_attempts')->where('at', '<=', $now - $int('AUTH_WINDOW', 900))->delete();
        $stale = $db->table('users')->whereNull('email_verified_at')
            ->where('created_at', '<', $now - $int('AUTH_PRUNE_DAYS', 7) * 86400)
            ->where('roles', 'not like', '%"admin"%');
        $ids = array_column($stale->get('id'), 'id');
        $ids === [] || $db->table('auth_tokens')->whereIn('user_id', $ids)->delete();
        $users = $ids === [] ? 0 : $db->table('users')->whereIn('id', $ids)->whereNull('email_verified_at')->delete();
        return [$tokens, $attempts, $users];
    });
    fwrite(STDOUT, vsprintf("Borrados: %d tokens caducados, %d intentos viejos, %d cuentas sin verificar\n", $done));
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
