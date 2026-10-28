-- NULL = email sin verificar. Los usuarios que ya existían cuentan como verificados: los proyectos en marcha no se
-- quedan fuera al activar AUTH_REQUIRE_VERIFIED.
ALTER TABLE users ADD COLUMN email_verified_at BIGINT;
UPDATE users SET email_verified_at = created_at WHERE email_verified_at IS NULL;

-- Email pedido en PATCH /me o /users/{id}; pasa a email al confirmar (POST /auth/email/confirm).
ALTER TABLE users ADD COLUMN pending_email TEXT;

-- Tokens de un solo uso (verify, reset, email_change). id = sha256 hex del token: el token en claro solo viaja en
-- el correo.
CREATE TABLE IF NOT EXISTS auth_tokens (
    id TEXT PRIMARY KEY,
    user_id TEXT NOT NULL,
    kind TEXT NOT NULL,
    expires_at BIGINT NOT NULL,
    created_at BIGINT NOT NULL
);

CREATE INDEX IF NOT EXISTS auth_tokens_user_kind ON auth_tokens (user_id, kind);
CREATE INDEX IF NOT EXISTS auth_tokens_expires_at ON auth_tokens (expires_at);
