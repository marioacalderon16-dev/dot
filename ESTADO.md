# Dot

## Ahora
Fases 0–8 del PLAN cerradas: la 8 (plugins con config/plugins.php y plugin de correo dot/mail) ya la usa --auth para verificación de email y recuperación de contraseña.
Siguiente paso: publicar el paquete para que `composer create-project dot/skeleton` funcione (hoy no está publicado).

## Pendientes
- Publicar el paquete: `composer create-project dot/skeleton` todavía no funciona.
- README: dice que el tope de la CLI es 650 líneas de lógica; el test y el PLAN usan 670.
- skeleton-auth: plantillas HTML y correos en otros idiomas (hoy, texto plano en español en `app/Auth/AuthMail.php`).

## Ideas
- Plugins fuera del núcleo según el PLAN: colas y jobs, scheduler, caché, eventos, connector, asíncrono, scribe, deploy, rate limit avanzado.

## Cambios
- 2026-10-28 --auth: verificación de email, recuperación de contraseña y cambio de email confirmado, con dot/mail
- 2026-10-28 fase 8: plugins (config/plugins.php) y plugin de correo dot/mail (log, smtp, resend); tope de la CLI a 670
- 2026-10-27 dot mcp lee DOT_TOKEN también de .env; --auth trae .mcp.json para Claude Code
- 2026-10-27 --auth: rutas de usuarios como herramientas MCP y token de asistente (bin/admin.php --token)
- 2026-10-24 dot new: APP_NAME toma el nombre de la carpeta del proyecto
- 2026-10-24 dot new --auth: usuarios con autenticación, CORS, IP del cliente tras proxy y hook verify
- 2026-10-24 FrankenPHP probado en modo clásico y worker; php.ini de producción en el Dockerfile
- 2026-10-24 transition atómico ($flow->apply) y correcciones de lo recortado; Db y Validator partidos
- 2026-10-24 fase 7: README, guía de migración desde Point y reglas propias en config/rules.php
- 2026-10-24 fase 6: CLI dot y esqueleto
- 2026-10-24 fase 5: IA (POST /mcp, idempotent, Rules::transition, JsonSchema); tope del núcleo a 2.000 líneas
- 2026-10-24 fase 4: JWT HS256 nativo, grupos y roles, guard
- 2026-10-24 fase 3: base de datos (Db perezosa, Query, Migrator, Env, unique/exists)

## Uso
- Framework: `composer test` (incluye presupuesto de líneas y `plugins/*/tests`), `composer stan` (PHPStan máximo).
- Tests de Postgres opcionales con `DATABASE_URL_TEST`.
- Proyecto nuevo: `php bin/dot new mi-api [--auth]`; luego `vendor/bin/dot serve`, `call`, `migrate`, `test`.
- Configuración del proyecto: `.env`, `config/` (groups, rules, plugins, auth). Detalle en README.md y docs/MIGRAR_DESDE_POINT.md.
