// Browser check for per-feed request headers (admins): the subscribe form's "Request headers" section and the
// edit dialog's headers field, including a validation error. Saves nothing. Fails on JS errors.
//
//   node tests/Browser/request-headers-check.mjs [base-url] [screenshot.png]
//
// The test user must be an admin (see tests/Browser/README.md).
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8000';
const shot = process.argv[3];
const browser = await chromium.launch({ channel: process.env.PW_CHANNEL ?? 'msedge' });
const page = await browser.newPage();

const log = [];
let failures = 0;
const check = (label, ok) => { log.push(`${ok ? 'PASS' : 'FAIL'}  ${label}`); if (!ok) failures++; };
page.on('pageerror', (e) => { log.push(`pageerror: ${e.message}`); failures++; });

await page.goto(`${base}/login`);
await page.fill('input[name=email]', 'playwright@example.test');
await page.fill('input[name=password]', 'playwright-pass');
await page.locator('button[type=submit]').first().click();
await page.waitForURL(/\/(reader|dashboards)/, { timeout: 15000 });

await page.goto(`${base}/feeds`);
await page.waitForLoadState('networkidle');

// Subscribe form: collapsed section that opens.
const section = page.locator('[data-test=subscribe-headers]');
check('subscribe form has a request headers section', (await section.count()) === 1);
await section.locator('summary').click();
check('the section opens', await section.evaluate((d) => d.open));

// Edit dialog of the first feed.
const rowMenu = page.locator('tbody tr').first().locator('[data-flux-dropdown] > button').first();
await rowMenu.click();
await page.getByRole('menuitem', { name: 'Edit' }).first().click();
const field = page.locator('[data-test=edit-headers]');
await field.waitFor({ timeout: 5000 });
check('edit dialog shows the headers field', await field.isVisible());

// A header Newsstand sets itself is refused, and the error shows.
await field.fill('Host: example.com');
await field.locator('xpath=ancestor::form').locator('button[type=submit]').click();
await page.waitForTimeout(1200);
check('a forbidden header is refused', (await page.getByText(/sets the .+ header itself/).count()) > 0);
if (shot) await page.screenshot({ path: shot });

console.log(log.join('\n'));
await browser.close();
process.exit(failures ? 1 : 0);
