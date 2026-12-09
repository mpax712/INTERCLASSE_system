// Read-only account checks against a disposable local restoration.
const fs = require('node:fs');
const assert = require('node:assert/strict');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const base = process.env.BASE_URL;
assert.equal(new URL(base).hostname, '127.0.0.1');
const accounts = JSON.parse(fs.readFileSync(process.env.DEMO_CREDENTIALS_FILE, 'utf8'));

(async () => {
    const browser = await chromium.launch({headless: true,
        ...(process.env.BROWSER_EXECUTABLE ? {executablePath: process.env.BROWSER_EXECUTABLE} : {})});
    const checks = [];
    const url = path => new URL(path, base).href;
    const login = (context, account, password = account.password) => context.request.post(url('api/auth.php'), {
        data: {email: `  ${account.email.toUpperCase()}  `, password},
    });
    try {
        for (const role of ['admin', 'professor', 'representante']) {
            const account = accounts.find(item => item.role === role);
            const context = await browser.newContext();
            const signedIn = await login(context, account);
            assert.equal(signedIn.status(), 200, `API login ${role}`);
            const body = await signedIn.json();
            assert.equal(body.ok, true);
            assert.equal(body.user.role, role);
            assert.equal('password_hash' in body.user, false);
            const persisted = await context.request.get(url('api/auth.php'));
            assert.equal((await persisted.json()).user.id, account.id);
            assert.equal((await context.request.post(url('api/auth.php'), {data: {action: 'logout'}})).status(), 200);
            assert.equal((await (await context.request.get(url('api/auth.php'))).json()).user, null);
            assert.equal((await context.request.get(url('api/admin_operations.php'))).status(), 401);
            checks.push(`api_login_persistence_logout_${role}`);

            const page = await context.newPage();
            await page.route('https://**/*', route => route.abort());
            await page.goto(url('index.php?page=login'));
            await page.locator('[name=email]').fill(account.email.toUpperCase());
            await page.locator('[name=password]').fill('incorrect-password');
            await Promise.all([page.waitForNavigation(), page.locator('button[type=submit]').click()]);
            assert.match(await page.locator('[role=alert]').innerText(), /E-mail ou senha inválidos/);
            await page.locator('[name=password]').fill(account.password);
            await Promise.all([
                page.waitForURL(role === 'admin' ? /page=dashboard/ : /page=events/),
                page.locator('button[type=submit]').click(),
            ]);
            assert.doesNotMatch(await page.locator('body').innerText(), /Acesso restrito|erro interno|SQLSTATE/i);
            assert.equal((await (await context.request.get(url('api/auth.php'))).json()).user.role, role);
            if (role !== 'admin') {
                assert.equal((await context.request.get(url('api/admin_operations.php'))).status(), 403);
            }
            checks.push(`form_login_error_redirect_${role}`);
            await context.close();
        }

        const context = await browser.newContext();
        for (const payload of [null, [], 'text', 1]) {
            const response = await context.request.post(url('api/auth.php'), {
                headers: {'Content-Type': 'application/json'}, data: JSON.stringify(payload),
            });
            assert.equal(response.status(), 400);
        }
        const malformed = await context.request.post(url('api/auth.php'), {
            headers: {'Content-Type': 'application/json'}, data: '{invalid',
        });
        assert.equal(malformed.status(), 400);
        for (const data of [{}, {email: [] , password: 'example'}, {email: 'user@demo.invalid', password: 123456}]) {
            assert.equal((await context.request.post(url('api/auth.php'), {data})).status(), 422);
        }
        assert.equal((await context.request.put(url('api/auth.php'), {data: {}})).status(), 405);
        assert.equal((await context.request.post(url('api/auth.php'), {data: {action: 'unknown'}})).status(), 422);
        checks.push('api_input_validation');
        await context.close();

        const limited = await browser.newContext();
        for (let attempt = 0; attempt < 5; attempt++) {
            assert.equal((await login(limited, accounts[0], 'incorrect-password')).status(), 401);
        }
        assert.equal((await login(limited, accounts[0])).status(), 401, 'rate limit must persist from first POST');
        checks.push('api_rate_limit_persistence');
        await limited.close();
        console.log(JSON.stringify({passed: true, session_driver: process.env.APP_SESSION_DRIVER || 'files', checks}));
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
