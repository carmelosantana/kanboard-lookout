// An agent does everything a manager can, through McpServer: a page from nothing to its own domain and away again.
//   Test/e2e/up.sh && node Test/e2e/mcp-e2e.mjs; Test/e2e/up.sh down
import { execFileSync } from 'node:child_process';
import assert from 'node:assert/strict';

const base = 'http://localhost:18122/';
const tokens = JSON.parse(execFileSync('docker', ['exec', '-u', 'nginx', 'kb-e2e-lookout', 'php85', '/var/www/app/plugins/Lookout/Test/e2e/token.php', 'ana', 'vera'], { encoding: 'utf8' }).trim().split('\n').pop());
let id = 0;
async function ask(who, method, params) {
  const r = await fetch(base + 'mcp', { method: 'POST', headers: { Authorization: 'Bearer ' + tokens[who], 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' }, body: JSON.stringify({ jsonrpc: '2.0', id: ++id, method, params }) });
  const text = await r.text();
  assert.equal(r.status, 200, `${method}: ${r.status} ${text.slice(0, 300)}`);
  return JSON.parse(text.replace(/^[\s\S]*?data: /, ''));
}
const run = (who, name, args) => ask(who, 'tools/call', { name, arguments: args });
async function call(name, args) {
  const { result, error } = await run('ana', name, args);
  assert.ok(result && !result.isError, `${name} ${args.action}: ${JSON.stringify(error ?? result).slice(0, 400)}`);
  return result.structuredContent ?? JSON.parse(result.content[0].text);
}
const refused = async (who, name, args) => { const { result, error } = await run(who, name, args); assert.ok(error || result.isError, `${who} could ${name} ${args.action}`); return JSON.stringify(error ?? result); };
const step = text => console.log('ok', text);

const { tools } = (await ask('ana', 'tools/list', {})).result;
const names = tools.map(t => t.name);
for (const name of ['lookout_read', 'lookout_monitors', 'lookout_incidents', 'lookout_issue_read', 'lookout_issues', 'lookout_publish', 'lookout_page', 'lookout_issue_removal', 'porch_read', 'porch_pages', 'porch_publish', 'porch_domains', 'porch_removal']) {
  assert.ok(names.includes(name), `${name} is missing from ${names.filter(n => /lookout|porch/.test(n))}`);
}
step('McpServer lists every tool: ' + names.filter(n => /^(lookout|porch|packet)_/.test(n)).length);

const project_id = 2;
const page_id = (await call('porch_pages', { action: 'create', project_id, kind: 'uptime', title: 'Agent page' })).page.id;
const made = await call('lookout_monitors', { action: 'create', project_id, addresses: ['shop', 'blog', 'docs'].map(s => `${s}.sites.example`) });
const monitors = (await call('lookout_read', { action: 'list', project_id })).monitors.map(m => m.id);
assert.ok(monitors.length >= 3, JSON.stringify(made));
await Promise.all(monitors.map((monitor_id, n) => call('lookout_page', { action: 'show', page_id, monitor_id, name: `Service ${n + 1}`, group: 'All' })));
let page = await call('lookout_issue_read', { action: 'page', page_id });
assert.deepEqual(page.services.map(s => s.name).sort(), monitors.map((_, n) => `Service ${n + 1}`), 'calls side by side are all kept');
page = await call('lookout_page', { action: 'show', page_id, monitor_id: monitors[2], place: 1, about: 'First now' });
assert.deepEqual([page.services[0].name, page.services[0].about, page.services[0].group], ['Service 3', 'First now', 'All']);
page = await call('lookout_page', { action: 'hide', page_id, monitor_id: monitors[1] });
assert.equal(page.services.length, monitors.length - 1);
assert.equal((await call('lookout_page', { action: 'reports', page_id, reports: true })).reports, true);
step('it makes a page and chooses what is on it, with calls side by side');

assert.equal((await fetch(base + 'porch/agent-page')).status, 404);
await refused('ana', 'porch_publish', { action: 'publish', page_id });
await call('porch_publish', { action: 'publish', page_id, confirm: String(page_id) });
const read = async () => (await fetch(base + 'porch/agent-page/', { headers: { 'Cache-Control': 'no-cache' } })).text();
assert.match(await read(), /Service 3/);
step('it publishes only with a confirmation');

const board = await call('lookout_issue_read', { action: 'board', project_id });
await Promise.all(board.columns.slice(0, 3).map((c, n) => call('lookout_page', { action: 'column', project_id, column_id: c.column_id, card_stage: ['looking', 'fixing', 'watching'][n] })));
assert.deepEqual((await call('lookout_issue_read', { action: 'board', project_id })).columns.map(c => c.stage), ['looking', 'fixing', 'watching', null]);
assert.equal((await call('lookout_page', { action: 'lane', project_id, lane: true })).lane, true);
const issue = await call('lookout_issues', { action: 'draft', project_id, kind: 'outage', title: 'Emails arrive late', monitor_ids: [monitors[0]], text: 'Up to an hour.', next_minutes: 30 });
await call('lookout_issues', { action: 'note', issue_id: issue.id, text: 'CANARY the queue is full' });
assert.doesNotMatch(await read(), /Emails arrive late/, 'a new issue is a draft');
await call('lookout_publish', { action: 'show', issue_id: issue.id, confirm: String(issue.id) });
assert.match(await read(), /Emails arrive late/);
assert.doesNotMatch(await read(), /CANARY/);
await call('lookout_publish', { action: 'update', issue_id: issue.id, confirm: String(issue.id), stage: 'over', text: 'Fixed.' });
assert.doesNotMatch((await read()).split('</h1>')[0], /Emails arrive late/);
await call('lookout_issue_removal', { action: 'remove', issue_id: issue.id, confirm: String(issue.id) });
step('it writes an issue, shows it, ends it and removes it, and notes stay inside');

const domain = (await call('porch_domains', { action: 'add', page_id, host: 'agent.harvest.example' })).domain;
assert.deepEqual([domain.proof.type, domain.point.type], ['TXT', 'CNAME']);
assert.equal((await call('porch_domains', { action: 'check', domain_id: domain.id })).domain.state, 'waiting');
await refused('vera', 'porch_pages', { action: 'update', page_id, title: 'Mine' });
await refused('vera', 'lookout_page', { action: 'hide', page_id, monitor_id: monitors[0] });
await refused('vera', 'porch_removal', { action: 'remove', page_id, confirm: String(page_id) });
await call('porch_removal', { action: 'remove_domain', page_id, domain_id: domain.id, confirm: String(page_id) });
await call('porch_removal', { action: 'remove', page_id, confirm: String(page_id) });
assert.equal((await fetch(base + 'porch/agent-page/')).status, 404);
step('it adds a domain, a viewer may do none of this, and the page is gone when it is removed');
