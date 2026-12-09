-- Execute no schema da aplicação, usando a mesma conexão do Interclasse.
CREATE TABLE IF NOT EXISTS app_public_cache_state (
    id smallint PRIMARY KEY CHECK (id = 1),
    generation bigint NOT NULL DEFAULT 1
);

INSERT INTO app_public_cache_state (id) VALUES (1) ON CONFLICT DO NOTHING;

CREATE TABLE IF NOT EXISTS app_public_cache (
    cache_key text PRIMARY KEY,
    generation bigint NOT NULL,
    payload jsonb NOT NULL,
    expires_at timestamptz NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_app_public_cache_expires ON app_public_cache (expires_at);

ALTER TABLE app_public_cache_state ENABLE ROW LEVEL SECURITY;
ALTER TABLE app_public_cache ENABLE ROW LEVEL SECURITY;
