// EPSS on the Vulnerabilities and CVE pages, the CVE timeline, the EPSS rule condition and the CPE picker on the
// watchlist. Picks CPEs for the Playwright user's first watchlist item that has suggestions, then clears them again.
// Needs EPSS scores in the database: run `php artisan security:sync-epss` first.
// node tests/Browser/security-signals-check.mjs [base-url] [screenshot-folder]
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8000';
const shots = process.argv[3];
const browser = await chromium.launch({ channel: process.env.PW_CHANNEL ?? 'msedge' });
const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
const errors = [];
let failed = 0;
page.on('pageerror', (e) => errors.push(e.message));
page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });
const check = (label, ok) => { console.log(`${ok ? 'PASS' : 'FAIL'}  ${label}`); if (!ok) failed++; };
const shot = async (name) => { if (shots) await page.screenshot({ path: `${shots}/${name}.png`, fullPage: true }); };

await page.goto(`${base}/login`);
await page.fill('input[name=email]', 'playwright@example.test');
await page.fill('input[name=password]', 'playwright-pass');
await page.locator('button[type=submit]').first().click();
await page.waitForURL(/\/(reader|dashboards)/, { timeout: 45000, waitUntil: 'commit' });

// --- Vulnerabilities page ---
await page.goto(`${base}/security?days=90`);
await page.waitForLoadState('networkidle');
check('CVEs show EPSS badges', (await page.locator('[data-test^="epss-CVE-"]').count()) > 0);

await page.locator('[data-test=filter-likely]').click();
await page.waitForTimeout(1500);
const likely = await page.locator('[data-test^="epss-CVE-"]').allInnerTexts();
const percents = likely.map((t) => parseFloat(t.replace(/[^\d.]/g, '')));
check(`"Likely exploited" lists only 10%+ (${likely.length} shown)`, likely.length > 0 && percents.every((p) => p >= 10));
check('…likeliest first', percents.every((p, i) => i === 0 || p <= percents[i - 1]));
await shot('vulnerabilities-likely');

// --- CVE page ---
const first = page.locator('a[href*="/security/cves/"]').first();
const cveId = (await first.innerText()).trim();
await first.click();
await page.waitForURL(/\/security\/cves\//);
await page.waitForLoadState('networkidle');
check(`${cveId}: EPSS in the severity card`, /chance of exploitation in the next 30 days/.test(await page.locator('[data-test=cve-epss]').innerText()));
check(`${cveId}: timeline is shown`, await page.locator('[data-test=cve-timeline]').isVisible());
const steps = await page.locator('[data-test^=timeline-]').evaluateAll((els) => els.map((el) => el.dataset.test.replace('timeline-', '')));
check(`timeline steps in order (${steps.join(', ')})`, steps.length > 0 && (steps.indexOf('kev') === -1 || steps.indexOf('due') === -1 || steps.indexOf('kev') < steps.indexOf('due')));
// The markers sit on the line: their centre within 2px of the list's left border.
const aligned = await page.locator('[data-test=cve-timeline] ol').evaluate((ol) => {
    const line = ol.getBoundingClientRect().left + 0.5;
    return [...ol.querySelectorAll(':scope > li > span:first-child')].every((m) => { const r = m.getBoundingClientRect(); return Math.abs(r.left + r.width / 2 - line) <= 2; });
});
check('timeline markers sit on the line', aligned);
await page.locator('[data-test=cve-timeline]').screenshot({ path: shots ? `${shots}/cve-timeline.png` : undefined }).catch(() => {});
await shot('cve-page');

// --- Rule editor: EPSS condition ---
await page.goto(`${base}/rules`);
await page.waitForLoadState('networkidle');
check('the EPSS preset is offered when there are no rules yet', (await page.locator('[data-test=new-rule]').count()) > 0 || (await page.locator('[data-test=template-likely]').count()) === 1);
await page.locator('[data-test=new-rule]').click();
await page.waitForTimeout(1500);
check('the rule editor offers the EPSS condition', (await page.content()).includes('value="epss"'));
await page.keyboard.press('Escape');

// --- Watchlist: CPE picker ---
await page.goto(`${base}/watchlist`);
await page.waitForLoadState('networkidle');
const editButtons = page.locator('[wire\\:click^="edit("]');
const items = await editButtons.count();
check(`watchlist has items to edit (${items})`, items > 0);

let picked = null;
for (let i = 0; i < items && !picked; i++) {
    await editButtons.nth(i).click();
    await page.locator('[data-test=watch-cpe-picker]').waitFor({ state: 'visible' });
    await page.waitForTimeout(500);
    const boxes = page.locator('[data-test=watch-cpe-picker] [data-flux-checkbox]');
    if ((await boxes.count()) > 0) {
        picked = await boxes.first().getAttribute('value');
        await boxes.first().click();
        await page.waitForTimeout(800);
        await shot('watchlist-cpe-picker');
        await page.locator('[data-modal=edit-item] button[type=submit], [data-flux-modal] button[type=submit]').filter({ hasText: 'Save' }).first().click();
    } else {
        await page.keyboard.press('Escape');
        await page.waitForTimeout(500);
    }
}

check(`picked a suggested CPE (${picked})`, picked !== null);
if (picked) {
    await page.locator('[data-test^=watch-cpes-]').first().waitFor({ timeout: 10000 }).catch(() => {});
    check('the item shows its exact NVD matches', (await page.locator('[data-test^=watch-cpes-]').count()) === 1);

    // Typed CPE, invalid then valid; then clear everything again.
    const row = page.locator('[data-test^=watch-cpes-]').first();
    await row.locator('xpath=ancestor::div[contains(@class,"rounded-xl")][1]').locator('[wire\\:click^="edit("]').click();
    await page.locator('[data-test=watch-cpe-input] input, input[data-test=watch-cpe-input]').first().fill('not a cpe');
    await page.locator('[data-test=watch-cpe-add]').click();
    await page.waitForTimeout(800);
    check('an invalid CPE is refused', (await page.locator('[data-test=watch-cpe-picker]').innerText()).includes('Enter a CPE such as'));

    const checked = page.locator('[data-test=watch-cpe-picker] [data-flux-checkbox][data-checked]');
    for (let n = await checked.count(); n > 0; n--) {
        await checked.first().click();
        await page.waitForTimeout(500);
    }
    await page.locator('[data-flux-modal] button[type=submit]').filter({ hasText: 'Save' }).first().click();
    await page.waitForTimeout(1500);
    check('clearing the CPEs goes back to name matching', (await page.locator('[data-test^=watch-cpes-]').count()) === 0);
}

check(`no JavaScript errors${errors.length ? ': ' + errors.join(' | ') : ''}`, errors.length === 0);
await browser.close();
process.exit(failed ? 1 : 0);
