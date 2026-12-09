<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/helpers.php';

$config = config()['db'];
if ($config['host'] !== '127.0.0.1' || !str_starts_with($config['database'], 'interclasse_demo_')) {
    throw new RuntimeException('Use somente uma restauração local descartável interclasse_demo_*.');
}
$accounts = json_decode(file_get_contents(getenv('DEMO_CREDENTIALS_FILE')), true, 512, JSON_THROW_ON_ERROR);
$account = $accounts[0];
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// A page header can query the user before the login handler runs.
$assert(current_user() === null, 'A sessão deve começar anônima.');
$assert(login_user($account['email'], $account['password']), 'Login recusado.');
$assert((int) current_user()['id'] === $account['id'], 'Cache anônimo persistiu após login.');
logout_user();
$assert(current_user() === null, 'Cache autenticado persistiu após logout.');
$assert(login_user($account['email'], $account['password']), 'Segundo login recusado.');
$_SESSION['last_activity_at'] = time() - 3601;
$assert(current_user() === null, 'Sessão expirada permaneceu autenticada.');
$assert(session_status() === PHP_SESSION_ACTIVE, 'A expiração impediu a criação de novos tokens CSRF.');
$assert(csrf_token() !== '', 'Token CSRF indisponível após expiração.');
session_write_close();
echo "PASS: cache de login/logout, expiração e CSRF.\n";
