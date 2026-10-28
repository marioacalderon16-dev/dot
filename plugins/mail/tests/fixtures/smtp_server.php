<?php

declare(strict_types=1);

/*
 * Servidor SMTP falso para los tests: escucha en 127.0.0.1 (puerto libre, que escribe en stdout), atiende una
 * sesión con guion y, al cerrarse, vuelca la transcripción (lo que envió el cliente) en stdout.
 * Opciones: --no-starttls (no lo anuncia), --fail=550 (código para RCPT), --mute (no saluda en 1 s),
 * --slow (gotea el saludo: una línea 220- cada 0,1 s), --long (saludo de 2000 bytes) y --extra (bytes tras el 220
 * de STARTTLS).
 */
$opts = getopt('', ['no-starttls', 'fail:', 'slow', 'mute', 'long', 'extra']);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "$errstr\n");
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
echo substr($name, (int) strrpos($name, ':') + 1), "\n";
fflush(STDOUT);
$client = @stream_socket_accept($server, 5);
if ($client === false) {
    exit(1);
}
stream_set_timeout($client, 5);
$say = static fn (string $reply): int|false => fwrite($client, "$reply\r\n");
$transcript = [];
isset($opts['mute']) && sleep(1);
for ($i = 0; isset($opts['slow']) && $i < 20; $i++) {
    $say('220-espera');
    usleep(100_000);
}
$say(isset($opts['long']) ? '220 ' . str_repeat('x', 2000) : '220 falso ESMTP');
$ehlo = "250-falso\r\n250-AUTH PLAIN LOGIN\r\n" . (isset($opts['no-starttls']) ? '' : "250-STARTTLS\r\n") . '250 8BITMIME';
$fail = is_string($opts['fail'] ?? null) ? "{$opts['fail']} no existe" : '250 ok';
$data = false;
while (($line = fgets($client)) !== false) {
    $line = rtrim($line, "\r\n");
    $transcript[] = $line;
    if ($data) {
        if ($line === '.') {
            $data = false;
            $say('250 aceptado');
        }
        continue;
    }
    $verb = strtoupper(explode(' ', $line)[0]);
    if ($verb === 'QUIT') {
        $say('221 adiós');
        break;
    }
    $data = $verb === 'DATA';
    $say(match (true) {
        $verb === 'EHLO' => $ehlo,
        $verb === 'AUTH' => '235 ok',
        $verb === 'STARTTLS' => isset($opts['extra']) ? "220 adelante\r\n250 inyectado" : '220 adelante',
        str_starts_with($verb, 'MAIL') => '250 ok',
        str_starts_with($verb, 'RCPT') => $fail,
        $data => '354 adelante',
        default => '502 no implementado',
    });
}
fclose($client);
echo implode("\n", $transcript), "\n";
