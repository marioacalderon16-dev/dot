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
| `POST /auth/register` | public | `{email, name, password}` → 201 `{user, token}`; 403 si `AUTH_REGISTRATION=0` |
| `POST /auth/login` | public | `{email, password}` → `{token, token_type, expires_in, user}`; 401 o 429 |
| `POST /auth/logout` | protected | cierra todas las sesiones del usuario; 204 |
| `GET /me`, `PATCH /me` | protected | `{user}`; cambiar `password` o `email` pide `current_password`; token nuevo |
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

**Registro y enumeración.** Un email ya registrado da 409, con el mismo coste de hash que un alta. Eso revela qué
emails existen; se mantiene hasta que haya verificación de email (pendiente: necesita un proveedor de correo).

**Auditoría.** Una línea en `error_log` por evento: `dot.auth evento=login.ok user=<id> ip=<ip>`. Eventos: `register`,
`login.ok`, `login.fail`, `login.throttled`, `logout`, `password.change`, `email.change`, `roles.change`,
`user.delete`, `revoke`. El email va como HMAC corto con `APP_KEY`; nunca contraseñas.

| Variable | Por defecto | |
|---|---|---|
| `AUTH_REGISTRATION` | 1 | 0 cierra el registro público |
| `AUTH_TTL` | 3600 | vida del token en segundos |
| `AUTH_WINDOW` | 900 | ventana de los límites |
| `AUTH_MAX_PAIR`, `AUTH_MAX_EMAIL`, `AUTH_MAX_IP` | 5, 20, 50 | fallos por email+IP, por email y por IP |
| `AUTH_MAX_REGISTER` | 10 | registros por IP |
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
