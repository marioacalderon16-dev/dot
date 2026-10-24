# Migrar desde Point

Dot conserva la idea de Point con un núcleo más pequeño y sin estado estático.

## Equivalencias

| Point | Dot |
|---|---|
| `Endpoint::from(__FILE__)->at(...)->handle(...)` | `Endpoint::post('/ruta', fn (array $input) => ...)` |
| `DB::table('users')` | `$db->table('users')` |
| `Auth::id($in)`, `Auth::hasRole('admin')` | `$req->user()?->id`, `$req->user()?->hasRole('admin')` |
| `$input['_user']` | `Request $req` → `$req->user()` |
| `Response::created($x)` | `Response::created($x)` (201); devolver el array da 200 |
| `config/middleware.php` (groups) | `config/groups.php` (nombre => roles) |
| `->guard(fn ($in) => ...)` | `->guard(fn (User $u, Request $r) => ...)` |
| `Validator::extend(...)` / `Rules::custom()` | `config/rules.php` |
| `Rules::transition(...)` | `Rules::transition(...)` |
| `->idempotent()` | `->idempotent()` |
| `->mcp('...')` + `php point mcp` | `->mcp('...')` + `vendor/bin/dot mcp` o `POST /mcp` |
| `DB_DSN`, `DB_USER`, `DB_PASS` | `DATABASE_URL` |
| `php point X` | `vendor/bin/dot X` |

## Diferencias que rompen código

### Forma del endpoint

Point construía el endpoint desde el archivo. Dot usa una fábrica por método y la ruta va en el archivo:

```php
return Endpoint::get('/orders/{id}', fn (array $in) => ['id' => $in['id']])->group('public');
```

Los `{params}` del path llegan dentro de `$input`.

### Base de datos: `$db` en lugar de `DB::`

No hay fachada estática. Dot inyecta `$db` en el ámbito del archivo; la anotación es para PHPStan y el IDE:

```php
/** @var \Dot\Db\Db $db */
return Endpoint::get('/users', fn () => $db->table('users')->orderBy('id')->limit(20)->get());
```

Dentro de un closure con llaves, captúralo con `use ($db)`. En una acción, pídelo por constructor:

```php
final class CreatePost
{
    public function __construct(private Db $db) {}
    public function __invoke(array $data, ?User $user): array
    {
        return $this->db->table('posts')->insertReturning($data, 'id, title');
    }
}
```

### Usuario: `Auth::` y `_user` desaparecen

- `$input['_user']` ya no existe: `$input` solo contiene datos del cliente.
- En un closure, pide `Request $req` como segundo argumento y usa `$req->user()` (`?User`).
- En una acción, el usuario llega como 2.º argumento: `__invoke(array $data, ?User $user)`.
- `User::$id` es siempre `string` (el `sub` del JWT). Si comparabas con enteros, convierte o usa `===`
  con strings.
- `User` también expone `$roles`, `hasRole(...$any)` y `claim($key, $default)`.

### Formato de respuesta

Point envolvía la respuesta en `{"status", "message", "data"}`. Dot devuelve el dato tal cual: lo que
retorna el handler se serializa con `Response::json($data)` sin envoltorio.

```
Point:  {"status": 200, "message": "OK", "data": {"id": 7}}
Dot:    {"id": 7}
```

Impacto en clientes: quien leía `body.data` debe leer `body`, y el estado se toma del código HTTP, no del
cuerpo. Si necesitas compatibilidad temporal, devuelve el envoltorio desde el handler o versiona la API.

### Errores con `Fail`

Los errores se lanzan como excepción y salen siempre así:

```json
{"error": {"status": 409, "code": "conflict", "message": "Ya existe", "details": {}}}
```

`details` solo aparece si tiene contenido. Fábricas disponibles: `Fail::notFound()`,
`Fail::badRequest($reason)`, `Fail::unauthorized()`, `Fail::forbidden($message)`,
`Fail::conflict($message, $details)`, `Fail::invalid($errors)` (422), `Fail::methodNotAllowed($allow)` y
`Fail::with($status, $message, $details)` para el resto. Si tus clientes leían `message` en la raíz,
ahora está en `error.message`.

### Grupos: lista plana y protected por defecto

`config/groups.php` es un array `nombre => roles`; basta uno de los roles. Integrados: `public`,
`protected`, `authenticated`, `admin` y `staff`.

Una ruta sin `->group()` es `protected`: revisa
cada endpoint público y añádele `->group('public')`. Si alguna ruta exige autenticación y falta
`JWT_SECRET`, el kernel no arranca.

### `guard`

El guard recibe el usuario ya autenticado y la petición, y devuelve un booleano:

```php
->guard(fn (User $u, Request $r) => $u->hasRole('admin') || $u->id === $r->input()['owner_id'])
```

### Reglas de validación

Los nombres de las reglas son los mismos (`required`, `string`, `integer`, `email`, `min`, `max`,
`exists`, `unique`, `confirmed`, `regex`…). `Validator::extend()` estático no existe: las reglas propias
van en `config/rules.php`, que devuelve `['slug' => fn ($value, $args, $field, $data) => ...]`; cada una
devuelve el mensaje de error o `null`. Un nombre que choque con una regla predefinida lanza `LogicException`
al arrancar.

`Rules::transition($tabla, $pasos)` (columna `status` por defecto, como en Point) funciona igual dentro de
`expects`; en el handler, `$flow->apply($db, $id, $to)` hace el cambio atómico (409 si el estado cambió). `->idempotent()` también, pero
solo se acepta en POST y PATCH y en rutas con auth.

### MCP

`->mcp($description, $title, $name)` marca la ruta como herramienta. Se sirve por stdio con
`vendor/bin/dot mcp` (token en `DOT_TOKEN`) y en remoto en `POST /mcp`, con la misma pipeline que HTTP.
Define `APP_KEY` para que la auditoría del log incluya el HMAC de los argumentos y `MCP_ORIGINS` para
restringir orígenes.

### Configuración

`DB_DSN`, `DB_USER` y `DB_PASS` se sustituyen por una sola `DATABASE_URL` (por ejemplo
`sqlite:var/app.sqlite` o la URL de Postgres); `JWT_SECRET` se genera con `vendor/bin/dot key:generate`.
MySQL no está soportado: solo Postgres y SQLite.

### JWT

`$jwt->issue($sub, $roles, $extra, $ttl)` firma un token; `$sub` acepta `int|string` pero llega al
`User` como string. Se configura con `JWT_SECRET` (32 bytes o más), `JWT_ISSUER`, `JWT_AUDIENCE` y
`JWT_TTL`.

## Comandos

`php point X` pasa a ser `vendor/bin/dot X` para `serve`, `call`, `routes`, `migrate`, `openapi`,
`mcp`, `test` y `make:endpoint`. Nuevos: `new`, `key:generate` y `cache`.

No existen: `make:action` (usa `make:endpoint --action=X`), `make:http`, `openapi --serve` (genera el
archivo con `--out` y sírvelo aparte), seeds, colas, scheduler y logs.

## Lo que no se migra

| Point | Alternativa en Dot |
|---|---|
| MySQL | Postgres o SQLite |
| `->cache(60)` | caché en un proxy o CDN, o `through` propio |
| `->asyncable()`, jobs en cola | un worker externo que lea una tabla con `$db` |
| scheduler | cron del sistema con `vendor/bin/dot call` |
| `Endpoint::resource` | un archivo por operación (`make:endpoint`) |
| `connectTo`, `uses` | acciones con dependencias por constructor |
| eventos y plugins | middleware con `->through(...)` |
| `join`, `orWhere` | `$db->raw($sql, $bindings)` o `$db->rawFirst()` |
| seeds | una migración o un script con `vendor/bin/dot call` |

## Pasos de migración

1. Crea el proyecto con `php bin/dot new mi-api` y copia tus migraciones a `database/migrations`.
2. Cambia `DB_DSN`/`DB_USER`/`DB_PASS` por `DATABASE_URL` y ejecuta `vendor/bin/dot key:generate`.
3. Reescribe cada endpoint con `Endpoint::get|post|...('/ruta', ...)`.
4. Sustituye `DB::table()` por `$db->table()` y `Auth::` por `$req->user()` o el 2.º argumento de la acción.
5. Añade `->group('public')` a todo lo que deba ser público.
6. Pasa los grupos a `config/groups.php`, las reglas propias a `config/rules.php` y los guards a
   `fn (User $u, Request $r)`.
7. Cambia los errores de negocio a `Fail::...`.
8. Actualiza los clientes: sin envoltorio `data` y errores en `error.*`.
9. Comprueba con `vendor/bin/dot routes` y `vendor/bin/dot call`, y ejecuta `vendor/bin/dot test --smoke`.
10. Genera la especificación con `vendor/bin/dot openapi --out=public/openapi.json`.
