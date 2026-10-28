# API con usuarios (dot new --auth)

```bash
vendor/bin/dot migrate
echo "$ADMIN_PASSWORD" | php bin/admin.php admin@example.com "Admin"   # crea un admin
echo "$NUEVA" | php bin/admin.php ana@example.com --promote           # admin + contraseña nueva + cierra sesiones
vendor/bin/dot test
```

Para desarrollar en local pon `APP_DEBUG=1` en `.env` (el ejemplo trae `0`).

| Ruta | Grupo | Qué hace |
|---|---|---|
| `POST /auth/register` | public | `{email, name, password}` → 202 genérico (201 `{user, token}` con `AUTH_REQUIRE_VERIFIED=0`); 403 si `AUTH_REGISTRATION=0` |
| `POST /auth/verify/request` | public | `{email}` → 202 genérico; reenvía el enlace si la cuenta existe y no está verificada |
| `POST /auth/verify` | public | `{token, password}` → `{user}` verificado; 400 `invalid_token` |
| `POST /auth/email/confirm` | public | `{token}` → `{user}` con el email nuevo; cierra las sesiones; 400 o 409 |
| `POST /auth/password/forgot` | public | `{email}` → 202 genérico; envía el enlace si la cuenta existe |
| `POST /auth/password/reset` | public | `{token, password}` → 200 sin token, cierra todas las sesiones; 400 `invalid_token` o 422 |
| `POST /auth/login` | public | `{email, password}` → `{token, token_type, expires_in, user}`; 401, 403 `email_not_verified` o 429 |
| `POST /auth/logout` | protected | cierra todas las sesiones del usuario; 204 |
| `GET /me`, `PATCH /me` | protected | `{user}`; cambiar `password` o `email` pide `current_password`; con `password`, token nuevo |
| `GET /users?page=&per=&email=` | admin | lista paginada; `email` filtra por igualdad exacta, no por prefijo |
| `GET\|PATCH\|DELETE /users/{id}` | admin | ver, editar (`name`, `email`, `roles`) o borrar; nunca el último admin |
| `POST /users/{id}/revoke` | admin | cierra todas las sesiones de ese usuario; 204 |

**Sesiones.** El token (JWT, `Authorization: Bearer`) dura `AUTH_TTL` segundos (1 h) y no hay refresh: al caducar,
login otra vez. Lleva el claim `tv`; `config/auth.php` lo compara con `users.token_version` y lee los roles de la DB
en cada petición, así que logout, revoke, cambiar contraseña o email, degradar o borrar cortan las sesiones al momento.

**Contraseñas.** argon2id (bcrypt si PHP no lo trae), mínimo 12 caracteres, ni comunes ni con el email dentro
(`app/Auth/Passwords.php`).

**Límites** (en la DB, por ventana de `AUTH_WINDOW`): fallos por email+IP, por email (solo frena a quien ya falló
desde esa IP: nadie bloquea tu cuenta desde fuera) y por IP; registros por IP antes de calcular el hash.

**Flujo con verificación** (`AUTH_REQUIRE_VERIFIED=1`, por defecto; el correo lo envía el plugin `dot/mail`
**después** de responder, con `Response::after()`: ni su tiempo ni sus fallos cambian la respuesta, y un fallo se
registra en `error_log` sin el token):

1. `POST /auth/register` responde siempre el mismo 202 («Si el email es nuevo, revisa tu correo. Si ya tenías
   cuenta, inicia sesión o usa "olvidé mi contraseña"»). Un email nuevo crea el usuario sin verificar y recibe el
   enlace; uno ya registrado no crea ni envía nada. El hash se calcula en los dos casos: no hay 409 ni enumeración.
2. El enlace (`AUTH_VERIFY_URL`) apunta al **frontend**: su página de verificación lee el token y **pide la
   contraseña**, y llama a `POST /auth/verify {token, password}`. Así quien registró el email de otro no puede
   activar la cuenta (el enlace llega a la víctima, que no conoce esa contraseña); si el usuario no la recuerda,
   que use «olvidé mi contraseña»: el reset deja la cuenta verificada y con la contraseña nueva. El token (32 bytes,
   base64url) solo viaja en el correo; la DB guarda su sha256 en `auth_tokens`, es de un solo uso y caduca a las
   24 h. `POST /auth/verify/request` manda otro (el nuevo anula el anterior).
3. `POST /auth/login` con la contraseña buena y el email sin verificar da 403 `email_not_verified` (con la mala, 401).
   Una sesión de un usuario sin verificar tampoco pasa (`config/auth.php`).
4. `POST /auth/password/forgot` responde siempre 202 y, si la cuenta existe, envía `AUTH_RESET_URL` (30 min).
   `POST /auth/password/reset` aplica las reglas de contraseña, cierra todas las sesiones, anula los demás enlaces y
   el email pendiente, marca el email como verificado y avisa al email de la cuenta. Con una contraseña débil da 422
   y el enlace sigue valiendo; usado una vez, 400.
5. Cambiar el email (`PATCH /me`, o un admin en `PATCH /users/{id}`) no lo aplica: queda en `pending_email`, el nuevo
   recibe un enlace (`AUTH_EMAIL_URL` → el frontend llama a `POST /auth/email/confirm`) y el actual, un aviso. El email
   actual sigue valiendo hasta confirmar, así una errata no bloquea la cuenta. Confirmar lo aplica verificado y
   cierra las sesiones; 409 si otro lo registró entretanto. Cambiar la contraseña también avisa por correo.
6. `bin/admin.php` deja verificado al admin que crea o promueve. La migración 0002 marca como verificados a los
   usuarios que ya existían.

Límites: por IP (`AUTH_MAX_MAIL_IP`, 429) en los endpoints de correo y de token; por email (`AUTH_MAX_MAIL`), pasado el
límite responde el mismo 202 sin enviar, para que un tercero no pueda bloquear la recuperación de la víctima.
Cualquier fallo de token da el mismo 400 `invalid_token`.

Con `AUTH_REQUIRE_VERIFIED=0` el registro da 201 con token y un email repetido 409 (revela qué emails existen), y el
login no exige verificación; el enlace se envía igual.

**Frontend.** Pon el token en el fragmento (`…/verify-email#token={token}`): no viaja al servidor del frontend ni
en el `Referer`. Sirve esas páginas con `Referrer-Policy: no-referrer` y borra el token de la barra con
`history.replaceState` nada más leerlo. Las URL se validan al arrancar: https (http solo en localhost o 127.0.0.1)
y con `{token}`.

**Correo.** `config/plugins.php` activa `Dot\Mail\MailPlugin` (servicio `mailer`). `MAIL_DRIVER=log` escribe los
correos, con los enlaces en claro, en `var/mail/sent.jsonl`: solo para desarrollo. En producción, `resend` o `smtp`
con un `MAIL_FROM` de un dominio verificado. En Railway con Resend: verifica el dominio en Resend y publica sus
registros SPF, DKIM y DMARC en tu DNS; luego, en las variables del servicio, `MAIL_DRIVER=resend`,
`MAIL_URL=resend://TU_CLAVE@` y `MAIL_FROM=no-reply@tudominio.com`. Pendiente: plantillas HTML y correos en otros
idiomas (hoy, texto plano en español en `app/Auth/AuthMail.php`).

**Limpieza.** `php bin/prune.php` borra los enlaces caducados, los intentos viejos y las cuentas que nunca
verificaron con más de `AUTH_PRUNE_DAYS` días (nunca un admin). Una vez al día: en cron
`0 4 * * * cd /app && php bin/prune.php`; en Railway, un servicio aparte con el mismo repo, *Cron Schedule*
`0 4 * * *` y comando de arranque `php bin/prune.php`.

**Auditoría.** Una línea en `error_log` por evento: `dot.auth evento=login.ok user=<id> ip=<ip>`. Eventos: `register`,
`login.ok`, `login.fail`, `login.throttled`, `login.unverified`, `logout`, `password.change`, `email.change`,
`roles.change`, `user.delete`, `revoke`, `verify_request`, `verified`, `forgot`, `reset`, `email.confirmed`. El email va como HMAC corto
con `APP_KEY`; nunca contraseñas ni tokens.

| Variable | Por defecto | |
|---|---|---|
| `AUTH_REGISTRATION` | 1 | 0 cierra el registro público |
| `AUTH_TTL` | 3600 | vida del token en segundos |
| `AUTH_WINDOW` | 900 | ventana de los límites |
| `AUTH_MAX_PAIR`, `AUTH_MAX_EMAIL`, `AUTH_MAX_IP` | 5, 20, 50 | fallos por email+IP, por email y por IP |
| `AUTH_MAX_REGISTER` | 10 | registros por IP |
| `AUTH_MAX_MAIL`, `AUTH_MAX_MAIL_IP` | 3, 20 | correos por email (luego 202 sin enviar); peticiones de correo o token por IP (429) |
| `AUTH_REQUIRE_VERIFIED` | 1 | 0 permite entrar sin verificar el email |
| `AUTH_VERIFY_URL`, `AUTH_RESET_URL`, `AUTH_EMAIL_URL` | obligatorias | páginas del frontend con `{token}`: `https://app.example.com/verify-email#token={token}` |
| `AUTH_VERIFY_TTL`, `AUTH_RESET_TTL` | 86400, 1800 | vida de los enlaces en segundos (el de cambio de email, como verify) |
| `AUTH_PRUNE_DAYS` | 7 | días que `bin/prune.php` deja a una cuenta sin verificar |
| `MAIL_DRIVER`, `MAIL_FROM`, `MAIL_URL` | log, no-reply@example.com | ver `dot/mail`; en producción `resend` o `smtp` |
| `TRUST_PROXY_HOPS` | 0 | proxies delante; en Railway `1`. Con ≥ 1 la app solo debe ser accesible a través del proxy |
| `CORS_ORIGINS` | vacía | orígenes del front separados por comas; `*` no se admite |

## Asistentes de IA (MCP)

Las rutas de administración de usuarios (listar, ver, actualizar y revocar sesiones) son herramientas MCP: un
asistente las usa con los permisos del token con el que se conecta. Borrar no lo es a propósito.

1. Guarda un token de asistente en `.env` (fuera de git, permisos 0600):

   ```bash
   echo "DOT_TOKEN=$(php bin/admin.php admin@example.com --token --days=30)" >> .env
   ```

2. Abre el proyecto en Claude Code: `.mcp.json` registra el servidor `vendor/bin/dot mcp`, que lee `DOT_TOKEN`
   de `.env`. Claude Code pide permiso la primera vez que lo usa.

El token vale hasta 90 días y se revoca como cualquier sesión: `POST /auth/logout`, `POST /users/{id}/revoke`
o cambiando la contraseña. Para desconectar al asistente, borra `DOT_TOKEN` de `.env` y revoca el token.

## Añadir un campo a users

1. Migración nueva, p. ej. `database/migrations/0002_users_phone.sql`: `ALTER TABLE users ADD COLUMN phone TEXT;`
2. `app/Auth/Users.php`: añádelo a `PUBLIC` si el cliente debe verlo y a `EDITABLE` si se puede cambiar.
3. Reglas: `'phone' => 'trim|string|max:30'` en `rules()` de `UpdateMe` y/o `UpdateUser`, y en `Register` si va en
   el alta (pásalo a `Users::create()` o haz un `update()` justo después).
4. Un test en `tests/` y `vendor/bin/dot migrate`.
