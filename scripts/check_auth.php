<?php
declare(strict_types=1);

// Read-only diagnostic: never log credentials, change users or create sessions.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/db.php';

$checks = [];
$record = static function (string $name, bool $ok, string $message) use (&$checks): void {
    $checks[$name] = ['ok' => $ok, 'message' => $message];
};

try {
    $config = config();
    $driver = $config['db']['driver'];
    $hasDriver = in_array($driver, PDO::getAvailableDrivers(), true);
    $record('pdo_driver', $hasDriver, $hasDriver ? 'Driver PDO disponível.' : 'Habilite pdo_' . $driver . ' no PHP.');
    $hasPassword = ($config['db']['password'] ?? '') !== '' && $config['db']['password'] !== '[YOUR-PASSWORD]';
    $record('database_configuration', $driver !== 'pgsql' || $hasPassword,
        $driver !== 'pgsql' || $hasPassword ? 'Conexão configurada.' : 'Configure DATABASE_URL ou DB_PASSWORD, ou includes/config.local.php. O arquivo .env não é carregado automaticamente.');

    if ($hasDriver && ($driver !== 'pgsql' || $hasPassword)) {
        try {
            $pdo = db();
            $record('database_connection', true, 'Conexão com o banco estabelecida.');
        } catch (Throwable $exception) {
            $record('database_connection', false, 'Não foi possível conectar. Confira host, porta, usuário, senha e SSL do banco.');
        }
    }

    if (isset($pdo)) {
        try {
            $users = $pdo->query('SELECT id, name, email, role, password_hash FROM users')->fetchAll();
            $record('users_query', true, 'Os campos necessários ao login podem ser consultados.');
            $record('registered_users', count($users) > 0, count($users) . ' usuário(s) cadastrado(s).');
            $invalidHashes = count(array_filter($users, static fn(array $user): bool => password_get_info($user['password_hash'])['algo'] === null));
            $record('password_hashes', $invalidHashes === 0,
                $invalidHashes === 0 ? 'Hashes compatíveis com password_verify.' : $invalidHashes . ' usuário(s) com hash de senha não reconhecido pelo PHP.');
            $options = getopt('', ['email:']);
            if (isset($options['email'])) {
                $email = trim((string) $options['email']);
                $stmt = $pdo->prepare('SELECT id FROM users WHERE lower(email) = lower(?)');
                $stmt->execute([$email]);
                $found = $stmt->fetchColumn() !== false;
                $record('requested_account', $found, $found ? 'Conta encontrada pelo e-mail informado.' : 'E-mail não encontrado neste banco.');
            }
        } catch (Throwable $exception) {
            $record('users_query', false, 'Não foi possível consultar os campos de autenticação em users. Confira o esquema e as permissões do usuário do banco.');
        }

        if (getenv('VERCEL') === '1' || getenv('APP_SESSION_DRIVER') === 'database') {
            try {
                $pdo->query('SELECT id, payload, expires_at FROM app_sessions LIMIT 0');
                $record('session_table', true, 'Tabela de sessões disponível para leitura.');
            } catch (Throwable $exception) {
                $record('session_table', false, 'Tabela app_sessions indisponível. Execute a migração administrativa antes de usar sessões no banco.');
            }
        }
    }
} catch (Throwable $exception) {
    $record('configuration', false, 'Configuração inválida. Confira DATABASE_URL e includes/config.local.php.');
}

$ok = !in_array(false, array_column($checks, 'ok'), true);
echo json_encode(['ok' => $ok, 'checks' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
exit($ok ? 0 : 1);
