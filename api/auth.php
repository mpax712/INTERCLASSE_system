<?php

require __DIR__ . '/_bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    json_response(['user' => current_user()]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: GET, POST');
    json_response(['error' => 'Método não permitido.'], 405);
}

try {
    $data = json_decode(file_get_contents('php://input'), false, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    json_response(['error' => 'Envie um objeto JSON válido.'], 400);
}
if (!$data instanceof stdClass) {
    json_response(['error' => 'Envie um objeto JSON válido.'], 400);
}
$data = (array) $data;
$action = $data['action'] ?? 'login';

if ($action === 'logout') {
    logout_user();
    json_response(['ok' => true]);
}

if ($action === 'login') {
    if (!is_string($data['email'] ?? null) || !is_string($data['password'] ?? null)
        || trim($data['email']) === '' || $data['password'] === '') {
        json_response(['error' => 'Informe e-mail e senha em campos de texto.'], 422);
    }
    $email = trim($data['email']);
    $password = $data['password'];

    if (login_user($email, $password)) {
        json_response(['ok' => true, 'user' => current_user()]);
    }

    json_response(['error' => 'E-mail ou senha inválidos.'], 401);
}

json_response(['error' => 'Ação inválida.'], 422);
