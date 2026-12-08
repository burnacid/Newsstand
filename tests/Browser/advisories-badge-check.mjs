// Unread count on the tab, the badge setting, the advisory list on Manage feeds and the database section of
// Administration → Health (the Playwright user must be an admin for the last part; it is skipped otherwise).
// Follows Debian's advisory feed and unfollows it again.
// node tests/Browser/advisories-badge-check.mjs [base-url]
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8000';
const browser = await chromium.launch({ channel: process.env.PW_CHANNEL ?? 'msedge' });
const page = await browser.newPage();
const errors = [];
let failed = 0;
page.on('pageerror', (e) => errors.push(e.message));
page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text()); });
const check = (label, ok) => { console.log(`${ok ? 'PASS' : 'FAIL'}  ${label}`); if (!ok) failed++; };
const unread = async () => (await page.evaluate(() => fetch('/reader/unread-count', { headers: { Accept: 'application/json' } }).then((r) => r.json()))).count;

await page.goto(`${base}/login`);
await page.fill('input[name=email]', 'playwright@example.test');
await page.fill('input[name=password]', 'playwright-pass');
await page.locator('button[type=submit]').first().click();
await page.waitForURL(/\/(reader|dashboards)/, { timeout: 45000, waitUntil: 'commit' });

// --- Badge setting and the tab title ---
await page.goto(`${base}/settings/appearance`);
await page.waitForLoadState('networkidle');
const radio = (value) => page.locator(`[data-test=badge-count] [data-flux-radio][value="${value}"], [data-test=badge-count] input[value="${value}"]`).first();

await radio('all').click();
await page.waitForTimeout(1500);
const count = await unread();
check('the endpoint answers a number', Number.isInteger(count));
const prefix = count > 0 ? `(${count > 99 ? '99+' : count}) ` : '';
check(`the tab title shows the count ("${await page.title()}")`, (await page.title()).startsWith(prefix) && (count > 0 || !/^\(\d/.test(await page.title())));

await radio('off').click();
await page.waitForTimeout(1500);
check('turning the count off clears the title', !/^\(\d/.test(await page.title()) && (await unread()) === null);

await radio('important').click();
await page.waitForTimeout(1500);
check('only important stories: the endpoint answers a number', Number.isInteger(await unread()));

await radio('all').click();
await page.waitForTimeout(1500);

// The count survives wire:navigate (which swaps the <title>).
await page.locator('a[href*="/reader"]:visible').first().click();
await page.waitForURL(/\/reader/, { waitUntil: 'commit' });
await page.waitForTimeout(2000);
check(`the count is back after navigating ("${await page.title()}")`, count === 0 || /^\(\d+\+?\) /.test(await page.title()));

// --- Advisory list on Manage feeds ---
await page.goto(`${base}/feeds`);
await page.waitForLoadState('networkidle');
const catalog = page.locator('[data-test=advisory-catalog]');
if (!(await catalog.isVisible())) await page.locator('[data-test=advisories-toggle]').click();
await catalog.waitFor({ state: 'visible', timeout: 5000 }).catch(() => {});
check('the advisory list shows', await catalog.isVisible());

await page.locator('input[data-test=advisory-search], [data-test=advisory-search] input').first().fill('debian');
await page.waitForTimeout(1200);
check('search narrows the list', (await page.locator('[data-test=advisory-debian]').isVisible()) && !(await page.locator('[data-test=advisory-cisco]').isVisible()));

const debian = page.locator('[data-test=advisory-debian] button');
if ((await debian.innerText()).includes('Following')) { // left over from an earlier run
    page.once('dialog', (d) => d.accept());
    await debian.click();
    await page.waitForTimeout(2000);
}
await debian.click();
await page.waitForTimeout(2000);
check('the list stays open after following', await catalog.isVisible());
check('Follow turns into Following', (await page.locator('[data-test=advisory-debian] button').innerText()).includes('Following'));
check('the sidebar lists the Advisories folder', await page.locator('[data-flux-sidebar] >> text=Advisories').first().isVisible());

page.once('dialog', (d) => d.accept());
await page.locator('[data-test=advisory-debian] button').click();
await page.waitForTimeout(2000);
check('unfollowing works', (await page.locator('[data-test=advisory-debian] button').innerText()).includes('Follow') && !(await page.locator('[data-test=advisory-debian] button').innerText()).includes('Following'));

// --- Administration → Health ---
const health = await page.goto(`${base}/admin/health`);
if (health.status() === 403) {
    console.log('SKIP  health page (the Playwright user is not an admin)');
} else {
    await page.waitForLoadState('networkidle');
    check('the database section shows', await page.locator('[data-test=storage]').isVisible());
    check('the size is shown', (await page.locator('[data-test=database-size]').innerText()).length > 0);
    const chart = page.locator('[data-test=storage-chart]');
    if (await chart.count()) {
        const box = await chart.boundingBox();
        await page.mouse.move(box.x + box.width * 0.9, box.y + box.height / 2);
        await page.waitForTimeout(300);
        check('hovering the chart shows a value', await page.locator('[data-test=storage] [x-text*="points[i].text"]').isVisible());
    } else {
        console.log('SKIP  chart hover (fewer than two snapshots)');
    }
}

check(`no JavaScript errors${errors.length ? `: ${errors.join(' | ')}` : ''}`, errors.length === 0);

await browser.close();
process.exit(failed ? 1 : 0);
