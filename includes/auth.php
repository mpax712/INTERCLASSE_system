<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';

function start_app_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        enforce_session_timeout();
        return;
    }

    $secure = (bool) config()['app']['secure_cookies'];
    if(getenv('VERCEL')==='1'||getenv('APP_SESSION_DRIVER')==='database'){
        require_once __DIR__.'/DatabaseSessionHandler.php';
        session_set_save_handler(new DatabaseSessionHandler(db()),true);
    }
    $sessionPath = session_save_path();
    if ($sessionPath && !is_writable($sessionPath) && is_writable(sys_get_temp_dir())) {
        session_save_path(sys_get_temp_dir());
    }

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    enforce_session_timeout();
}

function enforce_session_timeout(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['user_id'])) {
        return;
    }

    $now = time();
    $lastActivity = (int) ($_SESSION['last_activity_at'] ?? $now);

    if (($now - $lastActivity) > 3600) {
        $_SESSION = [];
        session_regenerate_id(true);
        return;
    }

    $_SESSION['last_activity_at'] = $now;
}

function current_user(): ?array
{
    static $cachedUser = null;
    static $cachedUserId = null;

    if (!has_app_session()) {
        return null;
    }

    start_app_session();

    if (empty($_SESSION['user_id'])) {
        $cachedUser = null;
        $cachedUserId = null;
        return null;
    }

    $userId = (int) $_SESSION['user_id'];
    if ($cachedUserId === $userId) {
        return $cachedUser;
    }

    $stmt = db()->prepare('SELECT id, name, email, role FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if ($user) {
        $user['modalities'] = [];
        if ($user['role'] === 'professor') {
            try {
                if (function_exists('ensure_interclasse_schema_updates')) {
                    ensure_interclasse_schema_updates();
                }
                $modalitiesStmt = db()->prepare('SELECT modality FROM user_modalities WHERE user_id = ? ORDER BY modality');
                $modalitiesStmt->execute([(int) $user['id']]);
                $user['modalities'] = array_column($modalitiesStmt->fetchAll(), 'modality');
            } catch (Throwable $exception) {
                $user['modalities'] = [];
            }
        }

        $user['role_label'] = [
            'admin' => 'Administrador',
            'professor' => 'Mesário',
            'representante' => 'Representante',
        ][$user['role']] ?? ucfirst($user['role']);
    }

    $cachedUser = $user ?: null;
    $cachedUserId = $userId;
    return $cachedUser;
}

function has_app_session(): bool
{
    return session_status() === PHP_SESSION_ACTIVE || session_id() !== ''
        || !empty($_COOKIE[session_name()]);
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function has_role(array $roles): bool
{
    $user = current_user();
    return $user !== null && in_array($user['role'], $roles, true);
}

function require_login(): void
{
    if (!is_logged_in()) {
        redirect('index.php?page=login');
    }
}

function require_roles(array $roles): void
{
    require_login();

    if (!has_role($roles)) {
        http_response_code(403);
        exit('<div class="container py-4"><div class="alert alert-warning border"><strong>Acesso restrito.</strong><div>Seu perfil não tem permissão para abrir esta área.</div><a class="btn btn-sm btn-outline-secondary mt-3" href="index.php">Voltar ao início</a></div></div>');
    }
}

function login_user(string $email, string $password): bool
{
    start_app_session();
    $email = trim($email);

    // Rate limiting check
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    if (!check_rate_limit('login_' . $ip, 5, 300)) {
        sleep(2); // Slow down brute force attempts
        return false;
    }

    // Input validation
    if (!validate_email($email)) {
        return false;
    }

    if (!validate_length($password, 6, 128)) {
        return false;
    }

    $stmt = db()->prepare('SELECT id, password_hash FROM users WHERE lower(email) = lower(?)');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user) {
        return false;
    }

    $storedHash = $user['password_hash'];
    $validPassword = false;

    if (password_verify($password, $storedHash)) {
        $validPassword = true;
    }

    if (!$validPassword) {
        return false;
    }

    if (password_needs_rehash($storedHash, PASSWORD_DEFAULT)) {
        $storedHash = password_hash($password, PASSWORD_DEFAULT);
        $updateStmt = db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $updateStmt->execute([$storedHash, $user['id']]);
    }

    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Não foi possível renovar a sessão de login.');
    }
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['last_activity_at'] = time();

    return true;
}

function logout_user(): void
{
    start_app_session();
    $_SESSION = [];
    session_destroy();
}
