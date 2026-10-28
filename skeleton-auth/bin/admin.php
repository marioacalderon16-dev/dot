<?php

declare(strict_types=1);

// Uso: php bin/admin.php <email> [nombre] [--promote]
//      php bin/admin.php <email> --token [--days=30]
// Crea un admin; si el email ya existe, solo con --promote: lo hace admin, le pone la contraseña nueva y cierra
// sus sesiones. En los dos casos el email queda verificado.
// La contraseña se lee de STDIN, sin eco si es una terminal: echo "$PASS" | php bin/admin.php …
// --token emite un token de larga duración (1-90 días) para un asistente de IA (dot mcp, DOT_TOKEN) con los roles
// del usuario; se revoca como cualquier sesión: logout, POST /users/{id}/revoke o cambio de contraseña.

use App\Auth\Passwords;
use App\Auth\Users;
use Dot\Auth\Jwt;
use Dot\Db\Db;
use Dot\Env;
use Dot\Fail;

$root = dirname(__DIR__);
require "$root/vendor/autoload.php";

/** @var list<string> $argv */
$args = array_values(array_filter(array_slice($argv, 1), fn (string $a) => !str_starts_with($a, '--')));
$promote = in_array('--promote', $argv, true);
$email = $args[0] ?? '';
$fail = static function (string $message, int $code = 1): never {
    fwrite(STDERR, "$message\n");
    exit($code);
};
filter_var($email, FILTER_VALIDATE_EMAIL) !== false
    || $fail('Uso: php bin/admin.php <email> [nombre] [--promote]  (contraseña por STDIN)', 2);

/** lee una línea de STDIN; en una terminal sin eco, que se restaura aunque el proceso muera por una señal */
$secret = static function (): string {
    if (!stream_isatty(STDIN)) {
        return rtrim((string) fgets(STDIN), "\r\n");
    }
    fwrite(STDERR, 'Contraseña (mín. ' . Passwords::MIN . '): ');
    shell_exec('stty -echo');
    register_shutdown_function(static fn () => shell_exec('stty echo'));
    if (function_exists('pcntl_signal')) {
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            pcntl_signal($signal, static fn () => exit(130));
        }
    }
    $line = rtrim((string) fgets(STDIN), "\r\n");
    shell_exec('stty echo');
    fwrite(STDERR, "\n");
    return $line;
};

try {
    $env = new Env([...Env::read("$root/.env"), ...getenv()]);
    $db = Db::fromUrl($env->get('DATABASE_URL'), $root);
    $users = new Users($db);
    $account = $users->byEmailWithHash($email);
    if (in_array('--token', $argv, true)) {
        $account !== null || $fail("$email no existe: crea el usuario antes de emitirle un token");
        $days = 30;
        foreach ($argv as $arg) {
            if (str_starts_with($arg, '--days=')) {
                $days = filter_var(substr($arg, 7), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            }
        }
        is_int($days) && $days <= 90 || $fail('--days debe ser un entero entre 1 y 90', 2);
        $claims = ['tv' => $account['tv'], 'agent' => true];
        $token = Jwt::fromEnv($env)->issue($account['id'], $account['roles'], $claims, $days * 86400);
        error_log(sprintf('dot.auth evento=token_asistente user=%s origen=cli dias=%d', $account['id'], $days));
        fwrite(STDERR, "Token de asistente para $email, válido $days días; revócalo con logout o "
            . "POST /users/{$account['id']}/revoke\n");
        fwrite(STDOUT, "$token\n");
        exit(0);
    }
    if ($account !== null && !$promote) {
        $fail("$email ya existe: usa --promote para hacerlo admin (pedirá una contraseña nueva)");
    }
    $password = $secret();
    Passwords::check($password, $email);
    if ($account !== null) {
        $db->transaction(function () use ($users, $account, $password): void {
            $users->update($account['id'], ['roles' => [...$account['roles'], 'admin'], 'password' => $password]);
            $users->bump($account['id']);
            $users->markVerified($account['id']);
        });
        fwrite(STDOUT, "$email ahora es admin; contraseña nueva y sesiones cerradas\n");
        exit(0);
    }
    $users->create($email, $args[1] ?? explode('@', $email)[0], $password, ['user', 'admin'], verified: true);
    fwrite(STDOUT, "Admin $email creado\n");
} catch (Fail $e) {
    $details = array_merge(...array_values(array_filter($e->details, is_array(...))));
    $fail(implode('; ', array_filter([$e->getMessage(), ...array_filter($details, is_string(...))])));
} catch (Throwable $e) {
    $fail('Error: ' . $e->getMessage());
}
