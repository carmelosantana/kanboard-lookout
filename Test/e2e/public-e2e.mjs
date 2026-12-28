// The public page in a real browser: a manager makes it, visitors read it with and without scripts, on Kanboard's address
// and on the page's own domain, and an outage is told from the first failure to the last word.
//   Test/e2e/up.sh && PLAYWRIGHT=<path to playwright> node Test/e2e/public-e2e.mjs [shots folder]; Test/e2e/up.sh down
import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import assert from 'node:assert/strict';

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');
const base = 'http://localhost:18122/';
const own = 'http://status.harvest.example:18122/';
const shots = process.argv[2] || '';
if (shots) mkdirSync(shots, { recursive: true });
const errors = [];
const at = (plugin, controller, action, more = {}) => base + '?' + new URLSearchParams({ controller, action, plugin, project_id: 1, ...more });
const answer = (host, status) => fetch(`http://localhost:18123/_set?host=${host}.sites.example&status=${status}`);
const php = file => JSON.parse(execFileSync('docker', ['exec', '-u', 'nginx', 'kb-e2e-lookout', 'php85', '/var/www/app/plugins/Lookout/Test/e2e/' + file], { encoding: 'utf8' }).trim().split('\n').pop());
const sql = query => execFileSync('docker', ['exec', '-u', 'nginx', 'kb-e2e-lookout', 'php85', '-r', '$d=new PDO("sqlite:/var/www/app/data/db.sqlite");echo json_encode($d->query($argv[1])->fetchAll(PDO::FETCH_ASSOC));', query], { encoding: 'utf8' });
const step = name => console.log('ok', name);

const browser = await chromium.launch({ args: ['--host-resolver-rules=MAP status.harvest.example 127.0.0.1'] });
const pages = {};
// Fails within seconds, with a picture of every open page.
process.on('uncaughtException', async e => {
  console.error(e);
  if (shots) for (const [who, page] of Object.entries(pages)) await page.screenshot({ path: `${shots}/failed-${who.replaceAll(' ', '-')}.png`, timeout: 3000 }).then(() => console.error(who, 'was at', page.url())).catch(() => {});
  process.exit(1);
});
const watch = (page, who) => {
  pages[who] = page;
  page.setDefaultTimeout(7000);
  page.on('pageerror', e => errors.push(`${who}: ${e.message}`));
  page.on('console', m => m.type() === 'error' && !page.expected && errors.push(`${who}: ${m.text()}`));
  page.on('request', r => !/^(http:\/\/(localhost|status\.harvest\.example):18122\/|data:)/.test(r.url()) && errors.push(`${who} asked ${r.url()}`));
  return page;
};
async function login(user, password = 'lookout') {
  const page = watch(await (await browser.newContext({ viewport: { width: 1280, height: 900 } })).newPage(), user);
  await page.goto(base + '?controller=AuthController&action=login');
  await page.fill('[name=username]', user);
  await page.fill('[name=password]', password);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  return page;
}
const sent = (page, button) => Promise.all([page.waitForNavigation(), button.click()]);
// A kept page may be half a minute old. Pressing reload asks for the new one.
const see = async (page, url) => { await page.goto(url); await page.reload(); };
// Footfall leaves out what calls itself headless.
const userAgent = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';
const visitor = async (more = {}) => watch(await (await browser.newContext({ userAgent, viewport: { width: 1280, height: 900 }, ...more })).newPage(), more.javaScriptEnabled === false ? 'visitor without scripts' : 'visitor');
// The team's pages, as wide as a desk and as a phone, light and dark.
async function team(name, page = ana) {
  if (!shots) return;
  await page.evaluate(() => { document.querySelectorAll('.alert-fade-out').forEach(e => e.remove()); document.adoptedStyleSheets.push(Object.assign(new CSSStyleSheet(), {})); document.adoptedStyleSheets.at(-1).replaceSync('*, *::before, *::after { transition: none !important }'); });
  for (const [width, colorScheme] of [[1280, 'light'], [1280, 'dark'], [375, 'light']]) {
    await page.setViewportSize({ width, height: 900 });
    await page.emulateMedia({ colorScheme });
    await page.screenshot({ path: `${shots}/team-${name}-${width}-${colorScheme}.png`, fullPage: true });
    if (width === 375) assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `${name} fits a phone`);
  }
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.emulateMedia({ colorScheme: 'light' });
}
async function shoot(name, url) {
  if (!shots) return;
  await Promise.all([1280, 375, 320].flatMap(width => ['light', 'dark'].map(async colorScheme => {
    const page = await visitor({ viewport: { width, height: 812 }, colorScheme });
    page.expected = true;
    await page.goto(url);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `${name} fits ${width}`);
    if (width > 320) await page.screenshot({ path: `${shots}/${name}-${width}-${colorScheme}.png`, fullPage: true });
    await page.context().close();
  })));
}
sql("UPDATE users SET theme = 'auto'");
const [ana, vera] = await Promise.all([login('ana'), login('vera')]);

// A manager makes the page.
await ana.goto(at('Porch', 'PorchController', 'index'));
await team('pages');
await ana.fill('#pp-new [name=title]', 'Harvest Market');
await sent(ana, ana.getByRole('button', { name: 'Make a draft' }));
const guest = await visitor();
guest.expected = true;
assert.equal((await guest.goto(base + 'porch/harvest-market')).status(), 404, 'a draft is not public');
guest.expected = false;
assert.match(ana.url(), /LookoutPageController/, 'a new draft leads straight to what is on it');
const row = name => ana.locator('.lk-shown tbody tr', { hasText: name });
for (const [mine, name, group, about] of [['Harvest Market', 'Shop', 'Shopping', 'Looking around and ordering'], ['Vendor sign-up', 'Sign-up for vendors', 'Shopping', ''], ['Stall API', 'API', 'For developers', 'Orders and stalls for other programs'], ['Nightly stock import', 'Stock numbers', 'Shopping', 'Come in every night']]) {
  const r = row(mine);
  await r.locator('[name^=shown]').check();
  await r.locator('[name^=name]').fill(name);
  await r.locator('[name^=group]').fill(group);
  await r.locator('[name^=about]').fill(about);
  if (mine === 'Stall API') await r.locator('[name^=speed]').check();
}
await row('Harvest blog').locator('[name^=shown]').uncheck();
await ana.locator('#lk-take').check();
await sent(ana, ana.locator('[data-slot=save-bar] button[type=submit]'));
assert.equal(await ana.locator('.lk-fault').count(), 0, 'Packet takes reports');
await team('setup');
await ana.getByRole('link', { name: 'Go on to name, address and publishing' }).click();
await ana.waitForLoadState();
await sent(ana, ana.getByRole('button', { name: 'Publish' }));
assert.match(await ana.locator('.pp-status').innerText(), /Anyone, at\s+localhost:18122\/porch\/harvest-market/);
await ana.fill('#pp-host', 'uptime.harvest.example');
await sent(ana, ana.getByRole('button', { name: 'Add it' }));
await team('page');
await sent(ana, ana.locator('.pp-domain').getByRole('button', { name: 'Remove' }));
await ana.goto(at('Lookout', 'LookoutIssueController', 'board'));
await team('board');
if (shots) {
  const root = await login('admin', 'admin');
  await root.goto(at('Porch', 'PorchAdminController', 'index'));
  await team('admin', root);
}
step('a manager makes a page, chooses what is on it and publishes it');

// Somebody who may only read the project may not.
vera.expected = true;
assert.equal((await vera.goto(at('Lookout', 'LookoutPageController', 'page'))).status(), 403);
step('a viewer may not');

// A visitor.
const home = base + 'porch/harvest-market/';
php('tick.php');
await guest.goto(home);
await guest.waitForTimeout(300);
assert.equal(await guest.locator('h1').innerText(), 'Everything works');
assert.deepEqual(await guest.context().cookies(), [], 'no cookie');
assert.equal(await guest.evaluate(() => localStorage.length + sessionStorage.length), 0);
const text = await guest.locator('body').innerText();
assert.doesNotMatch(text, /blog|Vendor sign-up|Stall API|Nightly|sites\.example/, 'only public names');
assert.match(text, /answers in \d+ ms/);
const slider = guest.locator('.up-chart input').first();
await slider.focus();
assert.match(await guest.locator('.up-chart output').first().innerText(), /^\d+ \w{3}: /);
await guest.keyboard.press('ArrowLeft');
assert.match(await slider.getAttribute('aria-valuetext'), /no problems|not checked|down for/);
await guest.keyboard.press('Escape');
assert.equal(await guest.locator('.up-chart output').first().isVisible(), false);
await shoot('good', home);
step('a visitor sees what works, gets no cookie and can look at each day');

// The page's own domain. Kanboard is not there.
const domain = php('domain.php');
assert.equal(domain.domain.state, 'works', JSON.stringify(domain));
const there = await visitor();
await there.goto(own);
assert.equal(await there.locator('h1').innerText(), 'Everything works');
await there.goto(own + 'history');
assert.equal(await there.locator('h1').innerText(), 'What happened');
there.expected = true;
for (const path of ['login', '?controller=AuthController&action=login', 'dashboard', 'jsonrpc']) {
  await there.goto(own + path);
  assert.equal(await there.locator('input[type=password]').count(), 0, path);
}
there.expected = false;
assert.deepEqual(await there.context().cookies(), []);
step('the page answers on its own domain, and Kanboard does not');

// An outage nobody wrote about.
await answer('shop', 502);
php('tick.php');
await see(guest, home);
assert.equal(await guest.locator('h1').innerText(), 'Shop does not work');
assert.match(await guest.locator('.up-hero').innerText(), /Nobody from our team has taken it on yet[\s\S]*Nobody has written about it yet[\s\S]*still work/);
await shoot('just-now', home);
step('the page says what the checks saw, and that nobody is on it');

// A visitor tells us, without scripts, first wrong and then right.
const plain = await visitor({ javaScriptEnabled: false, viewport: { width: 375, height: 812 } });
await plain.goto(home + 'report');
assert.match(await plain.locator('.up-known').innerText(), /Our checks see this already/);
await plain.fill('#email', 'lena@example.org');
plain.expected = true;
await sent(plain, plain.getByRole('button', { name: 'Send report' }));
assert.match(await plain.locator('[role=alert]').innerText(), /not sent yet/);
assert.equal(await plain.locator('#email').inputValue(), 'lena@example.org');
plain.expected = false;
await shoot('report', home + 'report');
await plain.selectOption('#service', { label: 'Shop' });
await plain.fill('#what', '<img src=x onerror=alert(1)> Paying fails.\nTwice.');
await sent(plain, plain.getByRole('button', { name: 'Send report' }));
assert.match(plain.url(), /\/r\/[A-Za-z0-9_-]{22}$/);
assert.match(await plain.locator('main').innerText(), /part of a problem we know/);
const receipt = plain.url();
await shoot('receipt', receipt);
const cards = JSON.parse(sql("SELECT t.title, t.description, s.name lane FROM tasks t JOIN swimlanes s ON s.id = t.swimlane_id ORDER BY t.id"));
assert.deepEqual([...new Set(cards.map(c => c.lane))], ['Issues'], JSON.stringify(cards));
assert.match(cards.at(-1).description, /lena@example\.org/);
step('a report without scripts becomes a card in the Issues lane, and the sender gets a private link');

// The team writes. The page that is open shows it by itself.
await ana.goto(at('Lookout', 'LookoutController', 'issues'));
assert.match(await ana.title(), /Issues/);
await team('issues');
await ana.goto(at('Lookout', 'LookoutController', 'reports'));
await team('reports');
await ana.goto(at('Lookout', 'LookoutIssueController', 'create'));
await team('compose');
await ana.goto(at('Lookout', 'LookoutController', 'issues'));
await ana.locator('main a, .lk a', { hasText: /Harvest Market/ }).first().click();
await ana.waitForLoadState();
await ana.fill('.lk-note [name=text]', 'CANARY The payment key ran out.');
await sent(ana, ana.locator('.lk-note button'));
await sent(ana, ana.getByRole('button', { name: "I'm on it" }));
await ana.fill('.lk-out [name=title]', 'Paying fails for some people');
await ana.fill('.lk-out [name=text]', 'You have not been charged if you saw an error. Please wait for our next update before you try again.');
await ana.selectOption('.lk-out [name=stage]', 'fixing');
await sent(ana, ana.locator('.lk-out').getByRole('button', { name: 'Save the update' }));
await team('issue');
await guest.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
await guest.waitForFunction(() => document.querySelector('h1').textContent === 'Paying fails for some people');
assert.match(await guest.locator('[data-said]').textContent(), /This page has changed\. Paying fails/);
assert.match(await guest.locator('.up-hero').innerText(), /Somebody from our team has been on it since[\s\S]*You have not been charged[\s\S]*Next update by[\s\S]*in (29|30) minutes/);
assert.doesNotMatch(await guest.content(), /CANARY|Ana|payment key/i);
await shoot('told', home);
const story = await guest.locator('.up-more').first().getAttribute('href');
await shoot('notice', new URL(story, base).href);
step('what the team writes is on the open page without a reload, and notes are not');

// The promise falls due while the page is open.
await guest.evaluate(() => { const now = Date.now; Date.now = () => now() + 38 * 60000; });
await guest.waitForFunction(() => document.querySelector('.up-due.late [data-left]')?.textContent.match(/^[78] minutes late$/));
assert.match(await guest.locator('.up-due').innerText(), /You should have heard from us by[\s\S]*We are late/);
step('a promise that passes says so by itself');

// Another time zone, and a second problem beside the first.
await ana.goto(at('Lookout', 'LookoutIssueController', 'create', { kind: 'outage' }));
await ana.fill('[name=title]', 'Emails arrive late');
await ana.fill('[name=text]', 'Confirmations take up to an hour. They do arrive.');
await ana.check('[name=show]');
await sent(ana, ana.locator('.lk-compose button.lk-primary'));
await ana.goto(at('Lookout', 'LookoutIssueController', 'create', { kind: 'planned' }));
const soon = new Date(Date.now() + 3 * 86400000).toISOString().slice(0, 10);
await ana.fill('[name=title]', 'Moving to a new server');
await ana.fill('[name=starts]', soon + 'T03:00');
await ana.fill('[name=ends]', soon + 'T04:00');
await ana.fill('[name=text]', 'The shop is off for up to an hour. Orders you already placed are safe.');
await ana.check('[name=show]');
await sent(ana, ana.locator('.lk-compose button.lk-primary'));
const far = await visitor({ timezoneId: 'America/Argentina/Buenos_Aires' });
await far.goto(home);
const all = await far.locator('main').innerText();
for (const said of ['Paying fails for some people', 'Emails arrive late', 'Moving to a new server']) assert.ok(all.includes(said), said);
assert.equal(await far.locator('h1').innerText(), 'Paying fails for some people, and 1 more problem', 'what still fails leads');
assert.match(await far.locator('.up-news section', { hasText: 'Moving to a new server' }).innerText(), /00:00 – 01:00/, 'in the reader\'s time');
assert.match(await far.locator('[data-zones]').innerText(), /Buenos Aires/);
await shoot('both', home);
step('two problems and planned work are all told, in the reader\'s time');

// The last word.
await answer('shop', 200);
php('tick.php');
await see(guest, home);
assert.match(await guest.locator('.up-news section', { hasText: 'Paying fails' }).innerText(), /pass again since/i);
await ana.goto(at('Lookout', 'LookoutController', 'issues'));
await ana.locator('main a, .lk a', { hasText: 'Paying fails' }).first().click();
await ana.waitForLoadState();
await ana.fill('.lk-out [name=text]', 'Fixed. The key to our payment provider had run out.');
await ana.selectOption('.lk-out [name=stage]', 'over');
await sent(ana, ana.locator('.lk-out').getByRole('button', { name: 'Publish the update' }));
await see(plain, receipt);
assert.equal(await plain.locator('h1').innerText(), 'It is fixed');
await see(guest, home + 'history');
assert.match(await guest.locator('main').innerText(), /Paying fails for some people/);
await shoot('history', home + 'history');
await shoot('follow', home + 'follow');
step('it ends, and the person who told us sees that');

// Everything else that is public.
const get = async (path, headers = {}) => { const r = await fetch(home + path, { headers }); return [r.status, r.headers.get('content-type'), await r.text(), r.headers]; };
for (const [path, type] of [['feed.atom', /atom/], ['status.json', /json/], ['badge', /svg/], ['copy', /html/]]) {
  const [status, is, body, headers] = await get(path);
  assert.equal(status, 200, path);
  assert.match(is, type);
  assert.doesNotMatch(body, /CANARY|sites\.example|blog|Ana Flores/i, path);
  assert.equal(headers.get('set-cookie'), null);
}
await shoot('copy', home + 'copy');
guest.expected = true;
assert.equal((await guest.goto(home + 'n/nothing')).status(), 404);
assert.match(await guest.locator('main').innerText(), /There is nothing at this address/);
await shoot('missing', home + 'n/nothing');
guest.expected = false;
step('feed, JSON, badge, copy and a wrong link');

// Footfall counted the visits, and no private link.
for (const page of ['follow', 'report', new URL(story, base).href]) {
  const counted = guest.waitForResponse(r => new URL(r.url()).pathname.endsWith('/hit') && r.request().method() === 'POST');
  await guest.goto(new URL(page, home).href);
  assert.equal((await counted).status(), 204, page);
}
const seen = JSON.parse(sql("SELECT DISTINCT path FROM footfall_events ORDER BY path")).map(r => r.path);
assert.ok(['/', '/follow', '/history', '/report'].every(p => seen.includes(p)) && seen.some(p => p.startsWith('/n/')) && !seen.some(p => p.startsWith('/r/')), JSON.stringify(seen));
step('Footfall counted the visits: ' + seen.join(' '));

assert.deepEqual(errors, []);
await browser.close();
