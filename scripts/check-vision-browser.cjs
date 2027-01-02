// Read-only browser check for a seeded, local JavaScript practice workspace.
// The test never grants workspace trust, runs a task or sends a prompt.
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

async function main() {
    const { VISION_TEST_EMAIL, VISION_TEST_PASSWORD, VISION_TEST_SLUG, CHROMIUM_PATH } = process.env;
    assert(VISION_TEST_EMAIL && VISION_TEST_PASSWORD && /^[a-z0-9_-]+$/i.test(VISION_TEST_SLUG || ''),
        'Set VISION_TEST_EMAIL, VISION_TEST_PASSWORD and VISION_TEST_SLUG for an isolated practice lab.');
    const base = 'http://127.0.0.1:3000';
    const browser = await chromium.launch({ executablePath: CHROMIUM_PATH || undefined });
    try {
        const page = await browser.newPage();
        page.setDefaultTimeout(25000);
        let aiRequests = 0;
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.pathname === '/editor-ai/chat') {
                aiRequests++;
                return route.abort();
            }
            return url.origin === base || !url.protocol.startsWith('http') ? route.continue() : route.abort();
        });
        await page.goto(base + '/login');
        await page.fill('#email', VISION_TEST_EMAIL);
        await page.fill('#password', VISION_TEST_PASSWORD);
        await page.locator('button[type=submit]').click();
        await page.waitForURL('**/dashboard');
        // The TypeScript browser service issues HEAD before it loads its
        // declaration library. Use the real build path, including the revision.
        const assetResponse = page.waitForResponse(response =>
            /\/ide\/9\d{3}\/stable-[a-f0-9]+\/static\/.*workbench\.js(?:\?|$)/.test(response.url()),
            { timeout:120000 });
        await page.goto(base + '/workspace/' + VISION_TEST_SLUG);
        await page.locator('#vscode-frame').waitFor({timeout:100000});
        const frame = page.frameLocator('#vscode-frame');
        const panel = frame.locator('.vision-studio').first();
        const nav = page.getByRole('navigation', {name:'Studio tools'});
        async function open(name, selector) {
            await nav.getByRole('button', {name, exact:true}).click();
            await panel.getByRole('button', { name, exact:true, pressed:true }).waitFor();
            await panel.locator(selector).first().waitFor();
            console.log(name, 'opened');
        }
        // The status entry and portal navigation listener are registered together
        // once the workbench has restored its views.
        await frame.locator('[aria-label="Open the vision.dev environment"]').first().waitFor({timeout:45000});
        const bundle = await assetResponse;
        const editorBase = bundle.url().split('/static/')[0];
        const asset = editorBase + '/static/extensions/typescript-language-features/dist/browser/typescript/lib.es2024.full.d.ts';
        const metadata = await page.request.head(asset);
        const contents = await page.request.get(asset);
        assert.equal(metadata.status(), 200);
        assert.equal(contents.status(), 200);
        assert.equal((await metadata.body()).length, 0);
        assert.equal(Number(metadata.headers()['content-length']), (await contents.body()).length);
        assert.equal(metadata.headers()['content-type'], contents.headers()['content-type']);
        assert.equal((await page.request.head(asset + '.missing')).status(), 404);
        assert.equal((await page.request.head(editorBase + '/version')).status(), 405);
        const guest = await browser.newContext();
        try {
            assert.equal((await guest.request.head(asset)).status(), 403);
        } finally {
            await guest.close();
        }
        console.log('Passed static metadata checks and guest denial.');
        const file = frame.getByText('main.js', {exact:true}).first();
        await file.dblclick({timeout:45000});
        await frame.locator('.monaco-editor .view-lines').first().waitFor();
        await open('Nix', 'pre.task');
        assert.equal(await panel.locator('pre.task').innerText(), 'node main.js');

        const draft = panel.locator('textarea');
        await open('Chat', 'textarea');
        await draft.fill('Unsent workspace question');
        await open('Cloud', '.file');
        assert.ok((await panel.innerText()).includes('main.js'));
        await open('Chat', 'textarea');
        assert.equal(await draft.inputValue(), 'Unsent workspace question');

        await open('Vision AI', 'select');
        await panel.locator('select').selectOption({label:'Plan'});
        await draft.fill('Describe the example');
        await panel.getByRole('button', {name:'Attach file', exact:true}).click();
        const attached = await draft.inputValue();
        assert.ok(attached.includes('main.js') && attached.includes('console.log'), 'Check the attached JavaScript starter');
        await open('Nix', 'pre.task');
        await open('Vision AI', 'select');
        assert.equal(await draft.inputValue(), attached);
        assert.equal(await panel.locator('select').inputValue(), 'Plan');
        await panel.getByRole('button', {name:'Clear draft'}).click();
        assert.equal(await draft.inputValue(), '');
        assert.equal(aiRequests, 0);
        console.log('Passed workspace navigation, Nix task, cloud listing, draft preservation, attachment and clear.');
    } finally {
        await browser.close();
    }
}
main().catch(error => { console.error(error.message); process.exitCode = 1; });
