CREATE TABLE users (
    id TEXT PRIMARY KEY,
    email TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    password_hash TEXT NOT NULL,
    roles TEXT NOT NULL DEFAULT '["user"]',
    token_version BIGINT NOT NULL DEFAULT 1,
    created_at BIGINT NOT NULL,
    updated_at BIGINT NOT NULL
);

-- Un intento de login deja una fila por clave (p:, e:, i:) con el mismo attempt; un registro, una fila r:.
CREATE TABLE auth_attempts (
    k TEXT NOT NULL,
    at BIGINT NOT NULL,
    attempt TEXT NOT NULL
);

CREATE INDEX auth_attempts_k_at ON auth_attempts (k, at);
CREATE INDEX auth_attempts_attempt ON auth_attempts (attempt);
