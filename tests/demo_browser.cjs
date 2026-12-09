// Read-only interface checks on a restored local demo database; logins use file sessions.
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
    try {
        for (const role of ['admin', 'professor', 'representante']) {
            const account = accounts.find(a => a.role === role);
            const context = await browser.newContext();
            const page = await context.newPage();
            await page.route('https://**/*', route => route.abort());
            async function visit(query) {
                const response = await page.goto(base + 'index.php?' + query, {waitUntil: 'domcontentloaded'});
                assert.equal(response.status(), 200, query);
                assert.doesNotMatch(await page.locator('body').innerText(), /erro interno|Fatal error|Warning:|SQLSTATE/i);
            }
            await visit('page=login');
            await page.locator('[name=email]').fill(account.email);
            await page.locator('[name=password]').fill(account.password);
            await Promise.all([page.waitForURL(role === 'admin' ? /page=dashboard/ : /page=events/), page.locator('button[type=submit]').click()]);
            assert.match(await page.locator('body').innerText(), /Demo|demonstração/);
            checks.push('login_' + role);
            await visit('page=events');
            checks.push('listagem_' + role);
            if (role === 'admin') {
                assert.equal(await page.locator('.event-card').count(), 5);
                await visit('page=events&status=em_andamento');
                assert.equal(await page.locator('.event-card').count(), 2);
                await visit('page=events&q=Inscri');
                assert.equal(await page.locator('.event-card').count(), 1);
                await visit('page=archived_events');
                assert.match(await page.locator('main').innerText(), /Edição arquivada/);
                checks.push('filtros_e_arquivo');
                const modalities = ['handbol', 'handbol', 'futsal', 'handbol', 'queimada', 'futsal'];
                for (let id = 1; id <= 6; id++) {
                    await visit(`page=event&id=${id}&modality=${modalities[id - 1]}&gender=${id === 2 || id === 3 ? 'feminino' : 'masculino'}`);
                    assert.match(await page.locator('main h1').first().innerText(), /Festival Demo/);
                }
                checks.push('seis_eventos');
                await visit('page=event&id=3&modality=futsal&gender=feminino&match_page=1');
                const firstPage = await page.locator('.match-board-card').allTextContents();
                assert(firstPage.length > 0);
                await visit('page=event&id=3&modality=futsal&gender=feminino&match_page=2');
                const secondPage = await page.locator('.match-board-card').allTextContents();
                assert(secondPage.length > 0);
                assert.notDeepEqual(firstPage, secondPage);
                checks.push('paginacao_de_jogos');
                for (const modality of ['cubo_magico', 'xadrez', 'quiz']) {
                    await visit(`page=event&id=5&modality=${modality}`);
                }
                for (const modality of ['fifa', 'clash_royale']) {
                    await visit(`page=event&id=4&modality=${modality}`);
                }
                for (const pageName of ['class_standings', 'standings']) {
                    await visit(`page=${pageName}&event_id=5&modality=queimada`);
                }
                checks.push('modalidades_e_classificacoes');
                for (const name of [process.env.DEMO_CREDENTIALS_FILE.split('/').pop(), 'backup_original_fake.dump']) {
                    const denied = await context.request.get(base + name);
                    assert.equal(denied.status(), 404);
                }
                checks.push('backups_nao_servidos');
            }
            await context.close();
        }
        fs.writeFileSync(process.env.DEMO_BROWSER_REPORT, JSON.stringify({passed: true, checks}, null, 2), {mode: 0o600});
        console.log(JSON.stringify({passed: true, checks}));
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error.message); process.exit(1); });
