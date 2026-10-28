# Dot — plan de acción

Miniframework PHP 8.5 para APIs listas para IA. Sucesor ligero de Point: lo que Point hace bien,
en una fracción del código, sin dependencias y sin estado estático.

> Nombre provisional: **Dot** (un punto más pequeño que *Point*). Se cambia renombrando la carpeta
> y el namespace `Dot\` antes de la fase 1.

## 1. Punto de partida (Point hoy)

| Medida | Point |
|---|---|
| Core (`core/`) | 5.084 líneas en 25 archivos |
| CLI (`point`) | 2.379 líneas en un solo archivo |
| Proyecto total | ~11.300 líneas PHP |
| Dependencias | `vlucas/phpdotenv`, `firebase/php-jwt` |
| Estado | estático global (`Auth`, `DB`, `Container`…): impide el modo worker |
| Archivos más pesados | `Endpoint` 789, `Validator` 760, `QueryBuilder` 628, `Testing` 417, `Mcp` 354 |

## 2. Objetivos medibles

| Objetivo | Meta |
|---|---|
| Core | **≤ 2.000 líneas de lógica** (subido desde 1.500 el 2026-10-24) (sin vacías, comentarios ni llaves solas, de apertura o de cierre), ningún archivo > 250 líneas físicas, ancho ≤ 120 (lo vigila un test) |
| CLI | ≤ 670 líneas de lógica (subido desde 500; a 670 el 2026-10-28), comandos en archivos separados |
| Dependencias en producción | **cero** (`.env` y JWT HS256 nativos) |
| Estado | nada estático mutable: todo cuelga de un `App` por petición (listo para FrankenPHP worker) |
| Calidad | PHPStan nivel máximo sin baseline; cada módulo con su test |
| Rendimiento | arranque + ruta resuelta < 1 ms con rutas compiladas en caché |
| Primer endpoint | de `composer create-project` a respuesta 200 en < 2 minutos |

## 3. Qué entra, qué sale

**Núcleo (se queda y se reescribe):** endpoints por archivo con forma corta, validación declarativa,
grupos/middleware, JWT, PDO fino con query builder pequeño (Postgres y SQLite), errores JSON
uniformes (`Fail`), MCP, OpenAPI, idempotencia, `Rules::transition()`, CLI `call`/`routes`/`test`.

**Fuera del núcleo (plugins opcionales, después):** colas y jobs, scheduler, caché, eventos,
connector, asíncrono, scribe, deploy, rate limit avanzado.

**Se elimina:** MySQL, `phpdotenv`, `firebase/php-jwt`, contenedor de servicios genérico, estado estático.

## 4. Arquitectura propuesta

```
dot/
├── src/                 núcleo (namespace Dot\)
│   ├── App.php          contenedor por petición: config, db, auth, rutas
│   ├── Kernel.php       pipeline: Request → middleware → handler → Response
│   ├── Http/            Request y Response inmutables, Fail
│   ├── Routing/         Router compilado (array en caché), Endpoint (builder)
│   ├── Validation/      reglas compiladas una vez por ruta
│   ├── Db/              Db (PDO) y Query
│   ├── Auth/            Jwt (HS256) y guardas por rol
│   └── Ai/              Mcp y OpenApi, derivados de la misma definición de ruta
├── cli/                 bin/dot y un archivo por comando
├── skeleton/            proyecto de ejemplo (endpoints/, config/, public/index.php)
└── tests/               runner propio sin PHPUnit, en proceso (sin servidor HTTP)
```

Principios: una sola definición de ruta alimenta HTTP, validación, MCP, OpenAPI y tests;
funciones puras donde se pueda; sin reflexión en el camino caliente; errores en tiempo de carga,
no en la petición.

PHP 8.5 aprovechado: operador pipe `|>`, `clone()` con propiedades (`with…` inmutables),
`#[\NoDiscard]`, `array_first()`/`array_last()`, extensión `Uri`; de 8.4, property hooks,
visibilidad asimétrica y `new` sin paréntesis.

## 5. Los tres agentes

| Agente | Responsabilidad | Entrega por fase |
|---|---|---|
| **Arquitecto de estructura** | límites entre módulos, flujo de datos, presupuesto de líneas, que nada dependa de estado global | diseño de la fase (interfaces y firmas) antes de escribir código |
| **Experto PHP 8.5** | implementación idiomática, tipos estrictos, rendimiento, PHPStan máximo, seguridad (SQL, JWT, entrada) | código + tests de la fase |
| **Experto en experiencia de desarrollo** | API pública, nombres, mensajes de error, CLI, documentación, "primeros 5 minutos" | revisión con ejemplos reales y cambios de API antes de cerrar la fase |

Ciclo por fase: **diseña (arquitecto) → implementa (PHP) → revisa (DX) → ajusta → commit**.
Una fase no se cierra con tests rojos, PHPStan con errores o el presupuesto de líneas excedido.

### Regla obligatoria: la seguridad y la corrección nunca se pagan con recortes

El presupuesto de líneas frena funciones de más, no comprobaciones. Ningún recorte puede quitar una
validación, una comprobación de seguridad o un caso de error, ni comprimir el código hasta hacerlo
ilegible. Si una corrección no cabe, se aplica igual y se revisa el presupuesto con el usuario.

### Regla obligatoria: prohibido malgastar tokens

Vale para todos los agentes y para cada fase, sin excepción:

- Cada agente recibe un encargo corto con solo el contexto de su fase: nada de releer el proyecto entero.
- Lecturas acotadas (rangos de líneas, búsquedas puntuales); nunca releer lo que ya se leyó.
- Informes de los agentes breves: decisiones, firmas y resultados, sin repetir código ni explicaciones.
- Un agente solo se lanza cuando aporta algo que no se puede hacer directamente; si la tarea es
  pequeña, se hace sin agente.
- Sin trabajo especulativo: nada de alternativas que no se van a usar ni documentación que nadie pidió.
- Tests y comandos con salida filtrada (solo fallos y resumen).

## 6. Fases

| # | Fase | Contenido | Salida verificable |
|---|---|---|---|
| 0 | Fundaciones | composer sin dependencias, PHPStan, runner de tests, test del presupuesto de líneas | `composer test` y `composer stan` en verde |
| 1 | Núcleo HTTP | `App`, `Kernel`, Request/Response, Router compilado, errores JSON | 200/404/405/500 correctos, ~300 líneas |
| 2 | Endpoint y validación | forma corta, `expects`, acciones con `rules()`, `Fail` | ejemplos de la referencia de Point funcionando |
| 3 | Base de datos | `Db` + `Query` (Postgres y SQLite), migraciones simples | CRUD en SQLite en tests |
| 4 | Auth | JWT HS256 nativo, grupos `public`/`protected`/rol | tests de token válido, caducado y manipulado |
| 5 | IA | MCP (stdio y `POST /mcp`), OpenAPI, `idempotent`, `transition` | un asistente llama a una ruta real |
| 6 | CLI | `new`, `serve`, `routes`, `call`, `test`, `make:endpoint`, `mcp`, `openapi` | proyecto nuevo funcionando en < 2 min |
| 7 | Cierre | benchmark contra Point, guía de migración, README | cifras de líneas, memoria y req/s publicadas |
| 8 | Plugins | `config/plugins.php` con lista explícita: servicios, stages, reglas, endpoints, migraciones y comandos; primer plugin: correo (drivers log y SMTP) | un proyecto activa el plugin de correo y envía con `$mailer` |

Entre la fase 7 y la 8 (fuera del plan original): FrankenPHP probado en modo clásico y worker, `dot new --auth`,
piloto en `../dot-piloto` y MCP verificado con Claude Code.

## 7. Riesgos

- **Recortar de más:** cada función eliminada se anota con su alternativa (plugin o código de usuario).
- **Repetir Point:** se reescribe desde cero; de Point se copian ideas y tests, no archivos.
- **PHP 8.5 en hosting:** exige 8.5; el Dockerfile lo garantiza.

## 8. Decisiones (aprobadas el 2026-10-24)

1. Nombre: **Dot**.
2. Compatibilidad con la forma de endpoints de Point (`return Endpoint::post(...)`).
3. Sin MySQL: Postgres + SQLite.
4. Colas, scheduler y caché fuera del núcleo (plugins posteriores).
5. Prohibido malgastar tokens (sección 5).
6. Tope del núcleo: 2.000 líneas de lógica; la seguridad y la corrección nunca se pagan con recortes (sección 5).
