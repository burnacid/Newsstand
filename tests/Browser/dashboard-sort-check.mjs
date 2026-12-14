// Dashboards in the sidebar and the widget grid: signed in, / opens the reader; create a team and
// a dashboard for it and check it is listed under the team; check editing and viewing line up; drag the
// first widget below the others, resize one by its corner and one from its menu, and check it all sticks;
// check narrow screens stack the widgets; make it the default and check the Dashboards link opens it; create a personal
// dashboard and check it is listed under Dashboards. Deletes everything again. Fails on JS errors.
// node tests/Browser/dashboard-sort-check.mjs [base-url]
import { chromium } from 'playwright';

const base = process.argv[2] ?? 'http://127.0.0.1:8000';
const browser = await chromium.launch({ channel: process.env.PW_CHANNEL ?? 'msedge' });
const page = await browser.newPage();

const log = [];
let failures = 0;
const check = (label, ok) => { log.push(`${ok ? 'PASS' : 'FAIL'}  ${label}`); if (!ok) failures++; };
page.on('pageerror', (e) => { log.push(`pageerror on ${page.url()}: ${e.message}`); failures++; });
page.on('dialog', (d) => d.accept());

await page.goto(`${base}/login`);
await page.fill('input[name=email]', 'playwright@example.test');
await page.fill('input[name=password]', 'playwright-pass');
await page.locator('button[type=submit]').first().click();
await page.waitForURL(/\/(reader|dashboards)/, { timeout: 45000, waitUntil: 'commit' });

await page.goto(`${base}/`);
check('signed in, / opens the reader', /\/reader/.test(page.url()));

// A team to attach the dashboard to.
await page.goto(`${base}/teams`);
await page.locator('input[data-test=team-name], [data-test=team-name] input').first().fill('PW board team');
await page.locator('[data-test=create-team]').click();
await page.waitForURL(/\/teams\/\d+$/, { timeout: 10000 });
const teamUrl = page.url();

// Create a dashboard for the team from the security template.
await page.goto(`${base}/dashboards`);
await page.waitForLoadState('networkidle');
await page.locator('input[placeholder*="Security briefing"]').fill('PW team board');
await page.locator('select[data-test=dashboard-team], [data-test=dashboard-team] select').first().selectOption({ label: 'Team PW board team' });
await page.locator('[data-test=create-dashboard]').click();
await page.waitForURL(/\/dashboards\/\d+/, { timeout: 15000 });
await page.waitForLoadState('networkidle');

const teamGroup = page.locator('[data-test=nav-team]', { hasText: 'PW board team' });
check('team group shown in the sidebar', (await teamGroup.count()) === 1);
const navLink = teamGroup.locator(`a[href="${page.url()}"]`);
check('dashboard listed under its team', (await navLink.count()) === 1 && (await navLink.innerText()).includes('PW team board'));
check('dashboard marked current in the sidebar', (await navLink.getAttribute('data-current')) !== null);

// The grid: drag and resize (gridstack) while editing, a CSS grid in the same places while viewing.
const titles = () => page.locator('[data-test=widget-grid] section h2').allInnerTexts();
const boxOf = (title) => page.locator('[data-test=widget-grid] section', { has: page.locator('h2', { hasText: title }) }).first().boundingBox();
const before = await titles();
check('no drag handles outside edit mode', (await page.locator('[data-grid-handle]').count()) === 0);
const viewBox = await boxOf(before[0]);

await page.locator('[data-test=toggle-editing]').click();
await page.waitForSelector('.grid-stack.gs-12', { timeout: 10000 }); // gridstack is ready
await page.waitForTimeout(500);
check('drag handles shown in edit mode', (await page.locator('[data-grid-handle]').count()) === before.length);

// Editing shows every widget where viewing did (same rows, columns and gaps).
const editBox = await boxOf(before[0]);
const near = (a, b) => Math.abs(a - b) <= 4;
check(`edit and view layouts line up (${['x', 'y', 'width', 'height'].map((k) => `${Math.round(viewBox[k])}/${Math.round(editBox[k])}`).join(' ')})`,
    near(viewBox.x, editBox.x) && near(viewBox.width, editBox.width) && near(viewBox.height, editBox.height));

// Drag the first widget by its handle below everything else: the others float up.
// (Gridstack sets up dragging and resizing when the mouse first enters a widget.)
await page.locator('[data-grid-handle]').first().hover();
const handle = await page.locator('[data-grid-handle]').first().boundingBox();
const gridBox = await page.locator('[data-test=widget-grid]').boundingBox();
await page.mouse.move(handle.x + handle.width / 2, handle.y + handle.height / 2);
await page.mouse.down();
for (let i = 1; i <= 20; i++) {
    await page.mouse.move(handle.x + handle.width / 2, handle.y + (gridBox.height + 150) * i / 20);
    await page.waitForTimeout(25);
}
await page.mouse.up();
await page.waitForTimeout(1500);

// Back to viewing, and reload: the stored layout reads in its new order.
await page.locator('[data-test=toggle-editing]').click();
await page.waitForTimeout(800);
await page.reload();
await page.waitForLoadState('networkidle');
const afterDrag = await titles();
const afterDragUrl = page.url();
check(`dragged widget moved to the end and was saved (${before.join(' / ')} -> ${afterDrag.join(' / ')})`,
    afterDrag.at(-1) === before[0] && afterDrag[0] !== before[0] && afterDrag.length === before.length);

// Resize by dragging the bottom-right corner two rows down.
await page.locator('[data-test=toggle-editing]').click();
await page.waitForSelector('.grid-stack.gs-12', { timeout: 10000 });
await page.waitForTimeout(500);
const firstTitle = afterDrag[0];
const sizeBefore = await boxOf(firstTitle);
const item = page.locator('.grid-stack-item', { has: page.locator('h2', { hasText: firstTitle }) }).first();
await item.hover();
const corner = item.locator('.ui-resizable-se');
await corner.hover({ force: true });
const c = await corner.boundingBox();
await page.mouse.move(c.x + c.width / 2, c.y + c.height / 2);
await page.mouse.down();
for (let i = 1; i <= 10; i++) {
    await page.mouse.move(c.x + c.width / 2, c.y + c.height / 2 + 176 * i / 10);
    await page.waitForTimeout(25);
}
await page.mouse.up();
await page.waitForTimeout(1500);
await page.reload();
await page.waitForLoadState('networkidle');
const sizeAfter = await boxOf(firstTitle);
check(`resized widget is taller and saved (${Math.round(sizeBefore.height)} -> ${Math.round(sizeAfter.height)}px)`, sizeAfter.height > sizeBefore.height + 100);

// Team ownership is shown, and the team's admin manages it.
check('dashboard labelled as a team dashboard', (await page.locator('[data-test=dashboard-team-label]').innerText()).includes('PW board team'));

// Widget sizes from the menu: make the first widget full width.
await page.locator('[data-test=toggle-editing]').click();
await page.waitForTimeout(800);
const first = page.locator('[data-test=widget-grid] section').first();
await first.locator('[data-test=widget-size]').click();
await page.locator('[data-test=widget-width-12]:visible').click();
await page.waitForTimeout(1200);
await page.locator('[data-test=toggle-editing]').click();
await page.waitForTimeout(800);
const grid = await page.locator('[data-test=widget-grid] section').first().evaluate((el) => ({
    width: el.getBoundingClientRect().width,
    gridWidth: el.closest('[data-test=widget-grid]').getBoundingClientRect().width,
}));
check(`full-width widget spans the row (${Math.round(grid.width)} of ${Math.round(grid.gridWidth)}px)`, grid.width > grid.gridWidth * 0.95);

// Narrow screens stack the widgets in reading order, one per row.
await page.setViewportSize({ width: 420, height: 900 });
await page.waitForTimeout(500);
const lefts = await page.locator('[data-test=widget-grid] section').evaluateAll((els) => els.map((el) => Math.round(el.getBoundingClientRect().left)));
check(`one column on a narrow screen (${lefts.join(', ')})`, new Set(lefts).size === 1);
await page.setViewportSize({ width: 1280, height: 720 });

// The overview lists it under Team dashboards.
await page.goto(`${base}/dashboards`);
await page.waitForLoadState('networkidle');
check('overview lists it under Team dashboards', (await page.locator('[data-test=team-dashboards]', { hasText: 'PW team board' }).count()) === 1);
await page.goto(afterDragUrl);
await page.waitForLoadState('networkidle');

// Default dashboard: the star sets it, the sidebar Dashboards link opens it.
const boardUrl = page.url();
await page.locator('[data-test=toggle-default]').click();
await page.waitForTimeout(1200);
check('star marks the default', (await page.locator('[data-test=toggle-default]').getAttribute('aria-pressed')) === 'true');
await page.goto(`${base}/reader`);
await page.waitForLoadState('networkidle');
await page.locator('a[href$="/dashboard"]').first().click();
await page.waitForURL(/\/dashboards\/\d+/, { timeout: 15000 });
check('Dashboards link opens the default dashboard', page.url() === boardUrl);

// A personal dashboard is listed under Dashboards.
await page.goto(`${base}/dashboards`);
await page.waitForLoadState('networkidle');
await page.locator('input[placeholder*="Security briefing"]').fill('PW personal board');
await page.locator('select[data-test=dashboard-team], [data-test=dashboard-team] select').first().selectOption({ label: 'Personal' });
await page.locator('[data-test=create-dashboard]').click();
await page.waitForURL(/\/dashboards\/\d+/, { timeout: 15000 });
await page.waitForLoadState('networkidle');
const personalUrl = page.url();
check('personal dashboard listed under Dashboards', (await page.locator(`[data-test=nav-dashboards] a[href="${personalUrl}"]`).count()) === 1);
await page.locator('[data-test=dashboard-menu]').click();
await page.getByText('Delete dashboard').click();
await page.waitForURL(/\/dashboards$/, { timeout: 15000 });

// Clean up: delete the team dashboard, then the team.
await page.goto(boardUrl);
await page.waitForLoadState('networkidle');
await page.locator('[data-test=dashboard-menu]').click();
await page.getByText('Delete dashboard').click();
await page.waitForURL(/\/dashboards$/, { timeout: 15000 });
check('dashboards deleted', (await page.getByText('PW team board').count()) === 0 && (await page.getByText('PW personal board').count()) === 0);

await page.goto(teamUrl);
await page.locator('[data-test=delete-team]').click();
await page.waitForURL(/\/teams$/, { timeout: 10000 });
check('team deleted', (await page.getByText('PW board team').count()) === 0);

console.log(log.join('\n'));
await browser.close();
process.exit(failures ? 1 : 0);
