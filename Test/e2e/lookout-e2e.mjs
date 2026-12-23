// The whole way in a real browser: add, watch it fail, take it, see it recover, and who may not do that.
//   Test/e2e/up.sh && PLAYWRIGHT=<path to playwright> node Test/e2e/lookout-e2e.mjs; Test/e2e/up.sh down
import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import assert from 'node:assert/strict';

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');
const base = 'http://localhost:18122/';
const errors = [];
const at = (controller, action, project, more = {}) => base + '?' + new URLSearchParams({ controller, action, plugin: 'Lookout', project_id: project, ...more });
const answer = (host, status) => fetch(`http://localhost:18123/_set?host=${host}.sites.example&status=${status}`);
const tick = () => JSON.parse(execFileSync('docker', ['exec', '-u', 'nginx', 'kb-e2e-lookout', 'php85', '/var/www/app/plugins/Lookout/Test/e2e/tick.php'], { encoding: 'utf8' }).trim().split('\n').pop());
const step = name => console.log('ok', name);

const browser = await chromium.launch();
async function login(user, password, viewport = { width: 1280, height: 900 }) {
  const context = await browser.newContext({ viewport });
  const page = await context.newPage();
  page.on('pageerror', e => errors.push(`${user}: ${e.message}`));
  page.on('console', m => m.type() === 'error' && !page.expected && errors.push(`${user}: ${m.text()}`));
  await page.goto(base + '?controller=AuthController&action=login');
  await page.fill('[name=username]', user);
  await page.fill('[name=password]', password);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  return page;
}
const [ana, luis, vera, admin] = await Promise.all([login('ana', 'lookout'), login('luis', 'lookout', { width: 375, height: 812 }), login('vera', 'lookout'), login('admin', 'admin')]);

// Adding: type, Enter, and each line answers for itself.
await ana.goto(at('LookoutController', 'overview', 2));
const field = ana.locator('#lk-watch textarea');
assert.equal(await field.evaluate(e => e === document.activeElement), true, 'an empty project starts in the field');
await field.fill('http://docs.sites.example | Recipes\nhttp://members.sites.example\nhttp://127.0.0.1\nnot an address');
await field.press('Enter');
await ana.waitForFunction(() => document.querySelectorAll('.lk-receipt .lk-state').length === 2);
const receipts = await ana.locator('.lk-receipt').allInnerTexts();
assert.match(receipts[0], /Watching Recipes.*Answered 200/s);
assert.match(receipts[1], /answered 403/);
assert.match(receipts[2], /never called|private/);
assert.match(receipts[3], /not a web address/);
await ana.waitForFunction(() => document.querySelectorAll('#lk-roster .lk-monitor').length === 2);
assert.equal(await ana.locator('#lk-card').isVisible(), true);
step('pasted lines answer one by one');

await ana.locator('.lk-receipt', { hasText: 'Watching Recipes' }).getByRole('button', { name: 'Undo' }).click();
await ana.waitForFunction(() => document.querySelectorAll('#lk-roster .lk-monitor').length === 1);
await Promise.all([ana.waitForNavigation(), ana.getByRole('button', { name: 'Count 403 as working' }).click()]);
assert.match(await ana.locator('.kd-dl').innerText(), /200-399, 403/);
await ana.waitForTimeout(1100); // one check a second is kept for each monitor
await Promise.all([ana.waitForNavigation(), ana.getByRole('button', { name: 'Check now' }).click()]);
assert.match(await ana.locator('.lk-pagehead .lk-state').innerText(), /Up/);
step('undo, count 403 as working, check now');

// Removing asks first.
await ana.goto(at('LookoutController', 'monitor', 2, { id: ana.url().match(/id=(\d+)(?!.*\bid=)/)[1], settings: 1 }));
await ana.getByRole('link', { name: 'Remove…' }).click();
await ana.locator('#modal-content h2').waitFor();
assert.match(await ana.locator('#modal-content').innerText(), /Stop watching members\.sites\.example\?/);
await Promise.all([ana.waitForNavigation(), ana.locator('#modal-content button[type=submit]').click()]);
assert.match(await ana.locator('.kd-lede').innerText(), /Add your first site/);
step('removing asks first');

// An outage, from the first failure to the recovery.
await Promise.all([answer('shop', 502), answer('signup', 502)]);
const began = Date.now();
tick();
assert.ok(Date.now() - began > 19000, 'the second look comes 20 seconds later');
await luis.goto(at('LookoutController', 'overview', 1));
assert.match(await luis.locator('.kd-lede').innerText(), /2 monitors are down/);
assert.deepEqual((await luis.locator('.lk-monitor .lk-state').allInnerTexts()).slice(0, 2).map(t => t.trim()), ['Down', 'Down']);
await Promise.all([luis.waitForNavigation(), luis.getByRole('button', { name: "I'm on it" }).click()]);
assert.match(await luis.locator('.lk-pagehead').innerText(), /Luis Ortega is on it/);
await luis.fill('.lk-note [name=text]', '<b>Disk full</b>, clearing logs');
await Promise.all([luis.waitForNavigation(), luis.getByRole('button', { name: 'Add note' }).click()]);
assert.match(await luis.locator('.lk-timeline').innerText(), /<b>Disk full<\/b>, clearing logs/);
assert.match(await luis.locator('.lk-timeline').innerText(), /Opened a task on the board/);
await luis.getByRole('link', { name: /^Task #/ }).click();
await luis.waitForLoadState();
assert.match(await luis.locator('body').innerText(), /is down/);
step('an outage opens an incident and a task, and someone takes it on a phone');

await Promise.all([answer('shop', 200), answer('signup', 200)]);
await ana.goto(at('LookoutController', 'overview', 1));
assert.match(await ana.locator('.kd-lede').innerText(), /2 monitors are down/);
tick();
await ana.evaluate(() => { const now = Date.now(); Date.now = () => now + 120000; document.dispatchEvent(new Event('visibilitychange')); });
await ana.waitForFunction(() => /All 5 are up/.test(document.querySelector('.kd-lede').textContent));
step('the open page notices the recovery by itself');

// Finding, filtering, and many at once.
await ana.fill('#lk-search [name=q]', 'blog');
await ana.waitForFunction(() => document.querySelectorAll('#lk-roster .lk-monitor').length === 1);
assert.match(ana.url(), /q=blog/);
await ana.goto(at('LookoutController', 'overview', 1, { select: 1 }));
await ana.check('#lk-every');
await ana.selectOption('#lk-bulk select', 'pause');
await Promise.all([ana.waitForNavigation(), ana.getByRole('button', { name: 'Apply' }).click()]);
assert.match(await ana.locator('.kd-lede').innerText(), /Nothing is being watched/);
await ana.goto(at('LookoutController', 'overview', 1, { select: 1 }));
await ana.check('#lk-every');
await ana.selectOption('#lk-bulk select', 'resume');
await Promise.all([ana.waitForNavigation(), ana.getByRole('button', { name: 'Apply' }).click()]);
await ana.goto(at('LookoutController', 'monitor', 1, { id: 1 }));
await ana.locator('.lk-menu summary').click();
await Promise.all([ana.waitForNavigation(), ana.locator('.lk-menu button').first().click()]);
assert.match(await ana.locator('.kd-dl').innerText(), /Muted until/);
await Promise.all([ana.waitForNavigation(), ana.getByRole('button', { name: 'Unmute' }).click()]);
step('search, select, quiet');

// A job calls its address.
await ana.goto(at('LookoutManageController', 'job', 1));
await ana.fill('#lk-name', 'Backup');
await Promise.all([ana.waitForNavigation(), ana.getByRole('button', { name: 'Get the address' }).click()]);
const address = await ana.inputValue('#lk-address');
const called = await fetch(address);
assert.deepEqual([called.status, await called.text()], [200, 'ok']);
assert.equal((await fetch(address.replace(/.$/, c => (c === '0' ? '1' : '0')))).status, 404);
await Promise.all([ana.waitForNavigation(), ana.getByRole('link', { name: 'Done' }).click()]);
assert.match(await ana.locator('.lk-pagehead .lk-state').innerText(), /Up/);
step('a job calls its address');

// Footfall's sites come by themselves once that is on.
await ana.goto(at('LookoutController', 'found', 1));
await Promise.all([ana.waitForNavigation(), ana.getByRole('button', { name: 'Watch new ones automatically' }).click()]);
tick();
await ana.reload();
assert.equal(await ana.getByRole('link', { name: 'Watched' }).count(), 2);
step('Footfall sites are watched by themselves');

// Who only reads can't change, not even by asking directly.
await vera.goto(at('LookoutController', 'overview', 1));
assert.equal(await vera.locator('.lk form[method=post]').count(), 0);
const token = await vera.evaluate(() => document.querySelector('[name=csrf_token]')?.value || (document.body.innerHTML.match(/csrf_token=([a-f0-9]+)/) || [])[1] || 'none');
for (const [controller, action, fields] of [['LookoutManageController', 'apply', { 'ids[]': 1, do: 'pause' }], ['LookoutWorkController', 'check', { id: 1 }], ['LookoutAdminController', 'save', {}]]) {
  const r = await vera.request.post(at(controller, action, 1), { form: { csrf_token: token, ...fields }, maxRedirects: 0 });
  assert.equal(r.status(), 403, action);
}
assert.equal((await vera.request.get(at('LookoutAdminController', 'index', 1), { maxRedirects: 0 })).status(), 403);
step('a viewer is refused');

// The administrator's switch reaches every page.
await admin.goto(at('LookoutAdminController', 'index', 1));
await admin.uncheck('#lk-checks');
await Promise.all([admin.waitForNavigation(), admin.getByRole('button', { name: 'Save', exact: true }).click()]);
assert.match(await admin.locator('#lk-checks-desc').innerText(), /Stopped since/);
await ana.goto(at('LookoutController', 'overview', 1));
assert.match(await ana.locator('.kd-lede').innerText(), /Nothing is being checked/);
assert.equal(await ana.locator('.lk-state.up').count(), 0);
await admin.check('#lk-checks');
await Promise.all([admin.waitForNavigation(), admin.getByRole('button', { name: 'Save', exact: true }).click()]);
step('stopping the checks makes every state unknown');

await browser.close();
assert.deepEqual(errors, []);
console.log('no console errors');
