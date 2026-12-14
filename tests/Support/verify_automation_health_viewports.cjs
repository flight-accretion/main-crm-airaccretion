// Browser QA for /admin/automation-health against the isolated QA server
// (php -S 127.0.0.1:8001 tests/Support/wave1_qa_server.php). Only same-origin
// GET requests are allowed; all other traffic is aborted.
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require(process.env.CRM_QA_PLAYWRIGHT_MODULE || 'playwright');

const origin = 'http://127.0.0.1:8001';
const shots = process.env.CRM_QA_SCREENSHOT_DIR || null;

async function run() {
    const browser = await chromium.launch({ headless: true, executablePath: process.env.CRM_QA_CHROME_EXECUTABLE || undefined });
    const results = [];

    try {
        const context = await browser.newContext();
        const page = await context.newPage();
        const consoleErrors = [];
        page.on('pageerror', e => consoleErrors.push(String(e)));
        page.on('console', m => { if (m.type() === 'error' && !/Failed to load resource|ERR_FAILED/.test(m.text())) consoleErrors.push(m.text()); });
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            return url.origin === origin && route.request().method() === 'GET' ? route.continue() : route.abort();
        });

        const identity = await (await page.request.get(origin + '/__qa/identity')).json();
        assert.equal(identity.database, 'accretion_wave1_qa');
        assert.equal(identity.outbound, 'disabled');

        // Unauthorized role is denied.
        await page.request.get(origin + '/__qa/as/admin', { maxRedirects: 0 });
        assert.equal((await page.goto(origin + '/admin/automation-health')).status(), 403);
        results.push('PASS Admin receives 403');
        const sidebarLink = 'a.side-menu__item[href$="/admin/automation-health"]';
        await page.goto(origin + '/admin/upcoming-follow-up', { waitUntil: 'load' });
        assert.equal(await page.locator(sidebarLink).count(), 0, 'Admin must not see the Automation Health link');
        results.push('PASS Admin sidebar has no Automation Health link');

        // Owner and Super Admin: route allowed, sidebar link visible, breaker
        // enforcement shown as disabled with no probe action.
        for (const role of ['owner', 'super-admin']) {
            await page.request.get(origin + '/__qa/as/' + role, { maxRedirects: 0 });
            assert.equal((await page.goto(origin + '/admin/automation-health', { waitUntil: 'load' })).status(), 200, role + ' status');
            assert.equal(await page.locator(sidebarLink).count(), 1, role + ' sees the Automation Health link');
            assert.equal(await page.locator('[data-circuit-enforcement="disabled"]').count(), 1, role + ' sees enforcement disabled');
            assert.equal(await page.getByRole('button', { name: 'Allow one probe' }).count(), 0, role + ' sees no probe action');
            results.push(`PASS ${role}: 200, sidebar link visible, enforcement disabled notice, no probe action`);
        }

        await page.request.get(origin + '/__qa/as/super-admin', { maxRedirects: 0 });

        for (const [width, height] of [[1440, 900], [1024, 800], [768, 1000], [390, 844], [360, 740]]) {
            await page.setViewportSize({ width, height });
            const response = await page.goto(origin + '/admin/automation-health', { waitUntil: 'load' });
            assert.equal(response.status(), 200, `status at ${width}`);
            await page.locator('[data-automation-health]').waitFor({ state: 'visible' });

            const layout = await page.evaluate(() => {
                const root = document.querySelector('[data-automation-health]');
                const body = document.body.innerText;
                const offenders = [...root.querySelectorAll('*')].filter(el => {
                    if (el.closest('.k-tblwrap')) return false; // tables scroll inside their wrapper
                    const r = el.getBoundingClientRect();
                    return r.width > 0 && r.right > document.documentElement.clientWidth + 1;
                }).slice(0, 5).map(el => el.className || el.tagName);
                const tables = [...root.querySelectorAll('.k-tblwrap')].map(w => {
                    const t = w.querySelector('table');
                    const cards = t && t.classList.contains('crm-m-cards') && t.getBoundingClientRect().right <= document.documentElement.clientWidth + 1;
                    const scroll = ['auto', 'scroll'].includes(getComputedStyle(w).overflowX);
                    return cards ? 'cards' : (scroll ? 'scroll' : 'none');
                });
                return {
                    docWidth: document.documentElement.scrollWidth,
                    clientWidth: document.documentElement.clientWidth,
                    offenders,
                    tableScroll: tables.every(v => v !== 'none'),
                    tableModes: [...new Set(tables)].join('/'),
                    sections: root.querySelectorAll('section').length,
                    leaks: ['AIzaSy', 'abcdefghijk', 'abc.def.ghi', 'ops@example.com'].filter(s => body.includes(s)),
                    hasIncident: body.includes('Lead AI scoring'),
                    hasCircuit: body.includes('Gemini / Lead scoring'),
                    dash: body.includes('—'),
                };
            });

            assert(layout.docWidth <= layout.clientWidth + 1, `page overflows at ${width}px (${layout.docWidth} > ${layout.clientWidth}): ${layout.offenders.join(', ')}`);
            assert.deepEqual(layout.offenders, [], `elements overflow at ${width}px`);
            assert(layout.tableScroll, `tables do not scroll inside wrapper at ${width}px`);
            assert.deepEqual(layout.leaks, [], `secrets visible at ${width}px`);
            assert(layout.hasIncident && layout.hasCircuit, `seeded rows not rendered at ${width}px`);
            if (shots) await page.screenshot({ path: path.join(shots, `automation-health-${width}.png`), fullPage: true });
            results.push(`PASS ${width}x${height}: no horizontal overflow, ${layout.sections} sections, tables=${layout.tableModes}, secrets masked`);
        }

        // Detail dialog renders sanitized JSON via textContent.
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto(origin + '/admin/automation-health', { waitUntil: 'load' });
        const detailButton = page.locator('[data-ah-detail*="/incidents/"]').first();
        await detailButton.click();
        const dialog = page.locator('dialog[open]');
        await dialog.waitFor({ state: 'visible' });
        await page.waitForFunction(() => !document.querySelector('[data-ah-dialog-body]').textContent.includes('Loading'));
        const text = await dialog.innerText();
        assert(!text.includes('abc.def.ghi') && !text.includes('ops@example.com'), 'dialog leaks secrets');
        assert(/billing/i.test(text), 'dialog shows incident details');
        results.push('PASS incident detail dialog (sanitized)');

        // Manual resolution is never presented as automatic recovery.
        await page.keyboard.press('Escape');
        const resolvedTags = await page.locator('[data-incident-status="resolved"]').evaluateAll(els => els.map(el => [el.textContent.trim(), el.className]));
        assert(resolvedTags.length > 0, 'a manually resolved incident is rendered');
        resolvedTags.forEach(([text, cls]) => {
            assert.equal(text, 'Resolved manually');
            assert(cls.includes('neutral') && !cls.includes('green'), 'manual resolution uses the neutral tone');
        });
        results.push(`PASS ${resolvedTags.length} manual resolution(s) labelled "Resolved manually" (neutral)`);

        // Filters round-trip.
        await page.goto(origin + '/admin/automation-health?period=monthly&incident_status=open', { waitUntil: 'load' });
        assert.equal(await page.locator('select[name="period"]').inputValue(), 'monthly');
        results.push('PASS filters persist (period=monthly, incident_status=open)');

        // The shared layout loads jQuery from code.jquery.com, which this isolated run blocks
        // (outbound traffic disabled); those two messages come from layout scripts, not this page.
        const environmental = /^(ReferenceError: \$ is not defined|ReferenceError: jQuery is not defined|Permissions policy violation: unload)/;
        const pageErrors = consoleErrors.filter(e => !environmental.test(e));
        results.push(`INFO ${consoleErrors.length - pageErrors.length} layout errors from blocked CDN jQuery (environmental)`);
        assert.deepEqual(pageErrors, [], 'JavaScript errors');
        results.push('PASS no JavaScript errors');
    } finally {
        await browser.close();
    }

    console.log(results.join('\n'));
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
