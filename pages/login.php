<?php
$loginError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if (login_user($email, $password)) {
        flash('Login realizado com sucesso.');
        redirect(has_role(['admin']) ? 'index.php?page=dashboard' : 'index.php?page=events');
    }

    $loginError = 'E-mail ou senha inválidos.';
}
?>
<div class="row justify-content-center">
    <div class="col-md-5">
        <div class="card shadow-sm">
            <div class="card-body">
                <h1 class="h4 mb-3">Entrar</h1>
                <?php if ($loginError !== null): ?>
                    <div class="alert alert-danger" role="alert"><?= e($loginError) ?></div>
                <?php endif; ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <div class="mb-3">
                        <label class="form-label">E-mail</label>
                        <input class="form-control" type="email" name="email" value="<?= e($email ?? '') ?>" autocomplete="username" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Senha</label>
                        <div class="input-group">
                            <input class="form-control" type="password" name="password" id="login-password" autocomplete="current-password" required>
                            <button class="btn btn-outline-secondary" type="button" id="toggle-password" aria-label="Mostrar senha">Mostrar</button>
                        </div>
                    </div>
                    <button class="btn btn-primary w-100" type="submit">Entrar</button>
                </form>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
    const password = document.getElementById('login-password');
    const toggle = document.getElementById('toggle-password');
    if (!password || !toggle) return;

    toggle.addEventListener('click', () => {
        const shouldShow = password.type === 'password';
        password.type = shouldShow ? 'text' : 'password';
        toggle.textContent = shouldShow ? 'Ocultar' : 'Mostrar';
        toggle.setAttribute('aria-label', shouldShow ? 'Ocultar senha' : 'Mostrar senha');
    });
})();
</script>
