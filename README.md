# Dot

Miniframework PHP 8.5 para APIs JSON listas para IA: un archivo por endpoint, sin dependencias de producción.

```php
<?php

use Dot\Endpoint;

/** @var \Dot\Db\Db $db */
return Endpoint::post('/posts', fn (array $input) => ['inserted' => $db->table('posts')->insert($input)])
    ->expects(['user_id' => 'required|integer|exists:users,id', 'title' => 'required|string'])
    ->group('authenticated');
```

Cada endpoint es un archivo que declara su ruta, qué datos espera y quién puede usarlo. Dot valida la
entrada, exige el token, responde los errores con un formato único y genera la documentación OpenAPI y las
herramientas MCP (para que una IA use la API) a partir de esas mismas declaraciones. Todo el código, los
comentarios y los mensajes están en español.

Es un proyecto personal y joven: funciona y tiene pruebas, pero no está publicado en Packagist ni tiene
versiones estables todavía.

## Qué necesitas

- PHP 8.5 con PDO (`pdo_sqlite` y, para Postgres, `pdo_pgsql`). Compruébalo con `php -v` y `php -m`.
- [Composer](https://getcomposer.org) 2.
- git.

## Inicio rápido

Descarga Dot una vez, en cualquier carpeta:

```bash
git clone https://github.com/marioacalderon16-dev/dot.git
cd dot && composer install --no-dev && cd ..
```

Y crea tu proyecto (al lado, por ejemplo):

```bash
php dot/bin/dot new mi-api
cd mi-api
vendor/bin/dot call GET /health   # {"ok":true}
vendor/bin/dot serve              # http://127.0.0.1:8000
```

`dot new` copia el esqueleto, genera los secretos en `.env` e instala Dot con Composer **desde GitHub**: el
proyecto no depende de la carpeta `dot/` que clonaste, y funciona en otra máquina o en Docker.
Para desarrollar Dot mismo, `--local` enlaza tu copia en lugar de descargarla.

`.env.example` trae `APP_DEBUG=0`; para desarrollo local pon `APP_DEBUG=1` en tu `.env` (errores con causa y traza).

### Con usuarios y login: `--auth`

```bash
php dot/bin/dot new mi-api --auth
cd mi-api && vendor/bin/dot migrate
echo "$ADMIN_PASSWORD" | php bin/admin.php admin@example.com             # crea el admin
echo "$NUEVA" | php bin/admin.php ana@example.com --promote               # promueve a uno existente
```

Copia `skeleton-auth/` encima del esqueleto: register, login, logout, `GET|PATCH /me` y `/users` (grupo admin,
con revoke) con argon2id, límite de intentos en la DB, auditoría en `error_log` y tests; su `README.md` lo
detalla. Cada token lleva `tv` y `config/auth.php` lo contrasta con la DB en cada petición: logout, cambiar la
contraseña o el email, degradar, revocar o borrar a un usuario corta sus sesiones al instante. Los tokens duran
`AUTH_TTL` (1 h) y no hay refresh. Variables: `AUTH_REGISTRATION`, `AUTH_TTL`, `AUTH_WINDOW`, `AUTH_MAX_PAIR`,
`AUTH_MAX_EMAIL`, `AUTH_MAX_IP`, `AUTH_MAX_REGISTER` y `TRUST_PROXY_HOPS`.

### Detrás de un proxy: `TRUST_PROXY_HOPS`

El servicio `clientIp` (`($clientIp)($request)`) da la IP del cliente. Con `0` usa `REMOTE_ADDR` y avisa una vez
por proceso si llega `X-Forwarded-For`. En Railway pon `1`: la IP sale de `X-Forwarded-For`, contando desde la
derecha. **Con hops ≥ 1 la app no debe ser accesible sin pasar por el proxy**: quien llegue directo puede
inventarse la cabecera y elegir su IP (y saltarse los límites por IP).

### CORS: `CORS_ORIGINS`

Lista explícita separada por comas (`https://app.example.com,http://localhost:5173`); `*` no arranca. El kernel
responde el preflight `OPTIONS` con 204 antes de rutas y auth (Allow-Methods, Allow-Headers `Authorization,
Content-Type, Idempotency-Key`, Max-Age 600) y añade `Access-Control-Allow-Origin` solo a los orígenes de la
lista, más `Vary: Origin`. Sin credenciales: la auth va por `Authorization: Bearer`. Vacía, CORS no se activa.

`composer create-project dot/skeleton` todavía no funciona: el paquete no está publicado en Packagist.

## Qué incluye

- **Endpoints por archivo.** Cada archivo de `endpoints/` devuelve un `Endpoint::get|post|put|patch|delete()`.
  El handler recibe `array $input` (cuerpo, query y `{params}` del path) y, si lo pide, `Request $req`.
  Una acción recibe `(array $data, ?User $user, Request $req)`; el tercero es opcional.
- **Validación** declarativa con `->expects([...])`: cadena (`'required|string|max:20'`) o lista de reglas.
  Las reglas `exists` y `unique` consultan la base de datos. Las reglas propias van en `config/rules.php`:
  `return ['slug' => fn ($valor, $args, $campo, $datos) => /* null o el mensaje de error */];`.
- **Acciones**: una clase invocable en lugar del closure, con reglas propias.

  ```php
  final class CreateUser
  {
      public static function rules(): array { return ['name' => 'required|string|trim']; }
      public function __invoke(array $data, ?User $user): array { /* ... */ }
  }
  // endpoints/users_create.php
  return Endpoint::post('/users', CreateUser::class)->group('authenticated');
  ```

- **Base de datos perezosa** (PDO) para Postgres y SQLite con `DATABASE_URL`: no conecta hasta la primera
  consulta. `Query` con `where`, `whereIn`, `whereNull`, `orderBy`, `limit`, `paginate`, `insertReturning`,
  `update`, `delete`…; `transaction()`, `raw()` y migraciones en `database/migrations` (`dot migrate`).
- **JWT, grupos y guard.** `Jwt::issue($sub, $roles, $extra)`, `$req->user()` devuelve `?User`, grupos en
  `config/groups.php` y `->guard(fn (User $u, Request $r) => ...)` para reglas por recurso.
- **MCP**: `->mcp('Crea un pedido')` expone la ruta como herramienta en `POST /mcp` (remoto) y en
  `dot mcp` (stdio). Las herramientas pasan por la misma pipeline que HTTP.
- **Idempotencia**: `->idempotent()` en POST y PATCH repite la respuesta guardada para la misma
  `Idempotency-Key`.
- **Máquina de estados**: `$flow = Rules::transition('orders', $steps)` (columna `status` por defecto),
  `$flow` en `expects` y
  `$flow->apply($db, $id, $to)` en el handler: UPDATE atómico, 409 si otra petición cambió el estado.
- **OpenAPI 3.1** generado desde las rutas y sus reglas (`dot openapi`).
- **Modo worker de FrankenPHP**: `public/index.php` lo detecta y mantiene kernel y rutas entre peticiones.
- **Dockerfile** en el esqueleto.

## La pipeline

Cada petición, HTTP o MCP, recorre el mismo orden:

```
auth (JWT, roles y guard) → idempotencia → through (middleware) → validación → handler
```

Un fallo en cualquier paso corta la cadena con una respuesta de error.

## Comandos

| Comando | Qué hace |
|---|---|
| `new <dir> [--auth] [--local] [--no-install]` | Crea un proyecto nuevo (`--auth`: usuarios, login y admin; `--local`: enlaza esta copia de Dot en vez de descargarla) |
| `serve [--host=] [--port=]` | Arranca el servidor de desarrollo |
| `call METHOD /ruta [json\|-] [--token=] [--as=ID --roles=a,b]` | Llama a una ruta en proceso |
| `routes [--json] [--mcp]` | Lista las rutas (o solo las herramientas MCP) |
| `make:endpoint <nombre> --method= --path= --group= [--action=X] [--mcp=]` | Crea un endpoint y su acción |
| `migrate [--status] [--json]` | Aplica las migraciones pendientes o muestra su estado |
| `key:generate [--key=JWT_SECRET\|APP_KEY] [--force]` | Genera un secreto en `.env` |
| `openapi [--out=public/openapi.json]` | Genera OpenAPI 3.1 |
| `mcp` | Servidor MCP por stdio (token en `DOT_TOKEN`) |
| `test [filtro] [--smoke [--db=env]]` | Ejecuta los tests del proyecto |
| `cache [--clear]` | Reconstruye o borra la caché de rutas |

Se ejecutan con `vendor/bin/dot <comando>`.

## Plugins

Un plugin es un paquete Composer con una clase que extiende `Dot\Plugin`. Se activa en `config/plugins.php`, que
devuelve la lista en orden y no debe hacer nada más (se carga una vez por arranque y por proceso de CLI); si no
existe, no hay plugins:

```php
<?php // config/plugins.php
return [new Dot\Mail\MailPlugin()];
```

| Método | Qué aporta |
|---|---|
| `name()` | nombre estable `~^[a-z][a-z0-9-]{0,31}$~` (`app` y `core` reservados) |
| `services($env, $services, $root)` | servicios nuevos; ve los del núcleo, los de plugins anteriores y los inyectados |
| `stages($services)` | stages tras auth y antes de Idempotency, en el orden de la lista |
| `rules()` | reglas de validación |
| `endpoints()` | directorio de endpoints: protected por defecto, como los de la app |
| `migrations()` | directorio de migraciones, anotadas como `mail:001_x.sql` y aplicadas antes de las de la app |
| `commands()` | comandos de la CLI (`Dot\Cli\Command`), listados en `dot --help` |

Un nombre repetido (servicio, regla, ruta o comando) falla al arrancar nombrando los dos orígenes. Los servicios
inyectados en `Kernel::boot(services: …)` ganan a los de los plugins (útil en tests: un plugin no debería crear el
suyo si ya viene), y los tests pueden pasar la lista con `Kernel::boot(…, plugins: [...])`. Si `plugins.php` está
roto, `dot --help` lista los comandos integrados y muestra el error; los demás comandos fallan.

Escribir uno:

```php
final class AuditPlugin extends Dot\Plugin
{
    public function name(): string { return 'audit'; }

    public function services(Dot\Env $env, array $services, string $root): array
    {
        return isset($services['audit']) ? [] : ['audit' => new Audit($services['db'])];
    }

    /** Stage: fn (Request $r, Endpoint $e, Closure $next): Response */
    public function stages(array $services): array
    {
        return [fn (Request $r, Endpoint $e, Closure $next): Response => $next($r)->withHeader('x-audit', '1')];
    }

    public function endpoints(): ?string { return __DIR__ . '/../endpoints'; }
    public function migrations(): ?string { return __DIR__ . '/../migrations'; }
    public function commands(): array { return [new AuditPurge()]; } // implements Dot\Cli\Command
}

final readonly class AuditPurge implements Dot\Cli\Command
{
    public function summary(): string { return 'audit:purge [--days=30]  Borra auditoría antigua'; }
    public function run(Args $args, Io $io, Project $project): int { /* … */ return 0; }
}
```

- Un endpoint del plugin ve las mismas variables que los de la app: todos los servicios (`$db`, `$env`, los suyos…).
- Servicios y stages sin estado por petición: en modo worker se crean una vez y atienden muchas peticiones.
- Sus tablas llevan el prefijo del plugin (`audit_*`, `mail_*`) y no dependen de las tablas de la app.
- El nombre es estable: renombrarlo vuelve a aplicar sus migraciones (se anotan como `audit:001_x.sql`).
- Al desplegar, ejecuta `vendor/bin/dot cache` (o no versiones `var/cache`): si un plugin cambia de versión sin
  cambiar la lista, la caché de rutas no se entera (solo se recompila sola si cambia la lista de orígenes).

El primero es [`plugins/mail`](plugins/mail/README.md) (correo por log, SMTP o Resend), incluido en `dot/dot`. Sus tests se ejecutan
con los del framework (`composer test` incluye `plugins/*/tests`).

## Seguridad por defecto

- Una ruta sin `->group()` es `protected`: exige un JWT válido. Lo público se declara con `->group('public')`.
- El secreto se exige al arrancar: si alguna ruta requiere autenticación y falta `JWT_SECRET`, el kernel
  no arranca. Fuera de debug, el secreto debe medir al menos 32 bytes.
- Los errores siguen un formato único: `{"error": {"status", "code", "message", "details"}}`.
- Regla del proyecto: la seguridad y la corrección nunca se pagan con recortes de tamaño o rendimiento.

## Tamaño y rendimiento

Líneas medidas con la misma métrica (sin vacías, comentarios ni llaves solas):

| | archivos | físicas | lógica |
|---|---|---|---|
| Point core | 36 | 6.295 | 3.525 |
| Point CLI (archivo `point`) | 1 | 2.379 | 1.440 |
| Dot src/ | 22 | 2.493 | 1.368 |
| Dot cli/ | 21 | 1.099 | 653 |

`tests/budget_test.php` vigila los topes: núcleo 2.000 y CLI 670 líneas de lógica, 250 físicas por archivo
y 120 caracteres de ancho.

Dependencias de producción: Point usa php ^8.4, vlucas/phpdotenv y firebase/php-jwt. Dot usa solo
php ^8.5 (con PDO).

Rendimiento con `php -S`, opcache activado, 3.000 peticiones, concurrencia 1, misma máquina y
endpoints equivalentes:

| | Point | Dot |
|---|---|---|
| GET /bench/ping | 1.589 req/s | 4.677 req/s |
| POST con validación (3 reglas) | 1.528 req/s | 4.319 req/s |
| Memoria pico por petición | ~0,49 MB | ~0,48–0,53 MB |

Es una sola pasada con el servidor de desarrollo: sirve como orientación, no es un benchmark de producción.

## Límites

Dot no incluye MySQL, colas, scheduler, caché HTTP, eventos, `asyncable`, `Endpoint::resource`, ni
`join`/`orWhere` en `Query`. Para las consultas que falten, `$db->raw($sql, $bindings)` y
`$db->rawFirst()`.

## Desarrollo del framework

```bash
composer test   # 249 tests, incluido el presupuesto de líneas
composer stan   # PHPStan al nivel máximo
```

Los tests de Postgres son opcionales: se activan definiendo `DATABASE_URL_TEST` con una base desechable.

Si vienes de Point, lee [Migrar desde Point](docs/MIGRAR_DESDE_POINT.md).
