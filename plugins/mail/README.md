# dot/mail

Plugin de correo para Dot: servicio `mailer` y comando `dot mail:test <email>`. Sin dependencias.

## Activarlo

```bash
composer require dot/mail
```

Desde un checkout local de Dot, con un repositorio path:

```bash
composer config repositories.mail path ../dot/plugins/mail
composer require "dot/mail:*@dev"
```

```php
<?php // config/plugins.php (solo el return)
return [new Dot\Mail\MailPlugin()];
```

## Configuración (.env)

| Variable | Valor |
|---|---|
| `MAIL_FROM` | obligatorio, un email sin nombre visible (de momento): `no-reply@example.com` |
| `MAIL_DRIVER` | `log`, `smtp` o `resend`. Si falta, `log` solo con `APP_DEBUG=1`; si no, falla al arrancar |
| `MAIL_URL` | `smtp://usuario:clave@host:587` (STARTTLS), `smtps://usuario:clave@host:465` o `resend://CLAVE@` |

Usuario y clave van codificados en URL (`@` → `%40`). Errores, volcados (`var_dump`, `var_export`, `json_encode`)
y el propio `Env` nunca muestran claves.

- `log`: una línea JSON por envío en `var/mail/sent.jsonl`. **Es el driver para desarrollo.**
- `smtp`: una conexión por envío, 10 s por lectura y 30 s en total. Fuera de localhost exige STARTTLS (o smtps),
  verifica el certificado y usa TLS 1.2 o más; nunca manda AUTH en claro. Por eso Mailpit o un SMTP en Docker
  (otro host, sin STARTTLS) fallan a propósito: en desarrollo usa `log`.
- `resend`: API HTTPS de Resend; el dominio de `MAIL_FROM` tiene que estar verificado en Resend. **Railway
  bloquea el SMTP saliente en los planes Free, Trial y Hobby**: ahí usa `MAIL_DRIVER=resend`.

## Uso

```php
use Dot\Mail\Message;

return Endpoint::post('/invite', function (array $input) use ($mailer) {
    $mailer->send(new Message($input['email'], 'Te invitamos', 'Hola…', '<p>Hola…</p>'));
    return ['ok' => true];
});
```

`Message` rechaza CR, LF y NUL en `to` y `subject` (no los limpia) y valida `to`. Un fallo lanza `MailError`.
En los tests, inyecta tu propio `mailer` (por ejemplo `new LogMailer($file)`, con `sent()`): el plugin no crea
otro ni exige `MAIL_*`.

```bash
vendor/bin/dot mail:test tu@example.com   # enviado vía smtp smtp://smtp.example.com:587
```
