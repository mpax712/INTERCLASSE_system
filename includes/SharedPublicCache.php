<?php

final class SharedPublicCache
{
    private static array $generations = [];
    private static bool $unavailable = false;

    public static function read(string $key): ?array
    {
        if (self::$unavailable) {
            return null;
        }

        $key = self::key($key);
        try {
            $statement = db()->prepare(
                "SELECT state.generation, entry.payload
                   FROM app_public_cache_state state
                   LEFT JOIN app_public_cache entry
                     ON entry.cache_key = ? AND entry.generation = state.generation
                    AND entry.expires_at > CURRENT_TIMESTAMP
                  WHERE state.id = 1"
            );
            $statement->execute([$key]);
            $entry = $statement->fetch();
            if (!$entry) {
                return null;
            }

            self::$generations[$key] = $entry['generation'];
            $payload = json_decode($entry['payload'] ?? 'null', true, 512, JSON_THROW_ON_ERROR);
            if (!headers_sent()) {
                header('X-Interclasse-Cache: ' . ($payload === null ? 'MISS' : 'HIT'));
            }
            return $payload;
        } catch (Throwable $error) {
            self::disable($error);
            return null;
        }
    }

    public static function write(string $key, array $data, int $ttl): void
    {
        $key = self::key($key);
        if (self::$unavailable || !isset(self::$generations[$key])) {
            return;
        }

        try {
            $payload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            if (strlen($payload) > 512 * 1024) {
                return;
            }

            $statement = db()->prepare(
                "INSERT INTO app_public_cache (cache_key, generation, payload, expires_at)
                SELECT ?, generation, CAST(? AS jsonb), CURRENT_TIMESTAMP + make_interval(secs => ?)
                  FROM app_public_cache_state
                 WHERE id = 1 AND generation = ?
                ON CONFLICT (cache_key) DO UPDATE SET generation = EXCLUDED.generation,
                    payload = EXCLUDED.payload, expires_at = EXCLUDED.expires_at
                WHERE app_public_cache.generation <= EXCLUDED.generation"
            );
            $statement->execute([$key, $payload, min(120, max(1, $ttl)), self::$generations[$key]]);
            if (random_int(1, 32) === 1) {
                db()->exec('DELETE FROM app_public_cache WHERE expires_at <= CURRENT_TIMESTAMP');
            }
        } catch (Throwable $error) {
            self::disable($error);
        }
    }

    public static function invalidate(): void
    {
        if (self::$unavailable) {
            return;
        }

        try {
            db()->exec('UPDATE app_public_cache_state SET generation = generation + 1 WHERE id = 1');
            self::$generations = [];
        } catch (Throwable $error) {
            self::disable($error);
        }
    }

    private static function key(string $key): string
    {
        return hash('sha256', (getenv('VERCEL_URL') ?: 'local') . ':' . $key);
    }

    private static function disable(Throwable $error): void
    {
        self::$unavailable = true;
        error_log('[cache público] indisponível nesta requisição: ' . get_class($error) . ' (' . $error->getCode() . ')');
    }
}
