const assert = require('node:assert/strict');
const { chromium } = require(process.env.CRM_QA_PLAYWRIGHT_MODULE || 'playwright');

async function verifyOwnerDashboard() {
    const origin = 'http://127.0.0.1:8001';
    const browser = await chromium.launch({
        headless: true,
        executablePath: process.env.CRM_QA_CHROME_EXECUTABLE || undefined,
    });

    try {
        const page = await browser.newPage();
        await page.route('**/*', route => {
            const request = route.request();
            const url = new URL(request.url());
            return request.method() === 'GET' && url.origin === origin ? route.continue() : route.abort();
        });

        const identity = await page.request.get(origin + '/__qa/identity');
        assert.equal(identity.status(), 200);
        const qa = await identity.json();
        assert.equal(qa.database, 'accretion_wave1_qa');
        assert.equal(qa.role, 'accretion_wave1_qa_role');
        assert.equal(qa.outbound, 'disabled');

        const auth = await page.request.get(origin + '/__qa/as/owner', { maxRedirects: 0 });
        assert.equal(auth.status(), 302);

        for (const width of [1440, 1024, 768, 375]) {
            await page.setViewportSize({ width, height: 900 });
            const response = await page.goto(origin + '/owner/dashboard', { waitUntil: 'domcontentloaded' });
            assert.equal(response.status(), 200);
            await page.locator('.ow-team-pct').first().waitFor({ state: 'visible' });

            const layout = await page.locator('.ow-team-pct').evaluateAll(amounts => ({
                documentWidth: document.documentElement.scrollWidth,
                withinRows: amounts.every(amount =>
                    amount.getBoundingClientRect().right <= amount.closest('.ow-team-row').getBoundingClientRect().right + 1),
            }));
            assert(layout.documentWidth <= width + 1, `Owner Dashboard overflows at ${width}px`);
            assert(layout.withinRows, `Manager target amounts overflow their rows at ${width}px`);
            console.log(`PASS Owner Dashboard manager attainment at ${width}px`);
        }
    } finally {
        await browser.close();
    }
}

verifyOwnerDashboard().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
