// Launched by mcp.sh against a new loopback fixture. Never print a token.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT ?? 'playwright');
const board = process.env.BOARD;
const { project, other, task, tokens } = JSON.parse(readFileSync(process.argv[2], 'utf8'));
let id = 0;

async function rpc(who, path, method, params = {}) {
    const response = await fetch(new URL(path, board), {
        method: 'POST',
        headers: { Authorization: `Bearer ${tokens[who]}`, 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' },
        body: JSON.stringify({ jsonrpc: '2.0', id: ++id, method, params }),
    });
    return { status: response.status, ...(await response.json().catch(() => ({}))) };
}

async function call(who, name, args, path = 'mcp') {
    const reply = await rpc(who, path, 'tools/call', { name, arguments: args });
    if (reply.error || !reply.result || reply.result.isError) {
        return { refused: reply.error?.message ?? reply.result?.content.map(part => part.text).join(' ') ?? `HTTP ${reply.status}`, reply };
    }
    const text = reply.result.content[0].text;
    try {
        const result = JSON.parse(text);
        return typeof result === 'string' ? { text: result } : result;
    } catch {
        return { text };
    }
}

async function ok(...args) {
    const result = await call(...args);
    // Some answers are a bare number, such as the id of a reply.
    assert.ok(result?.refused === undefined, `${args[0]} ${args[1]} ${args[2].action}: ${result.refused}`);
    return result;
}

async function refused(pattern, ...args) {
    const result = await call(...args);
    assert.match(result?.refused ?? 'not refused', pattern, `${args[0]} ${args[1]} ${args[2].action}`);
    return result.reply;
}

const READ = 'broadside_artifacts';
const read = (who, action, args = {}) => ok(who, READ, { action, ...args });

// What each credential sees.
for (const [who, names] of [['member', ['artifact', READ]], ['memberRead', [READ]], ['viewerRead', [READ]]]) {
    const tools = (await rpc(who, 'mcp', 'tools/list')).result.tools;
    assert.deepEqual(tools.map(tool => tool.name).filter(name => name.includes('artifact')).sort(), names, who);
    const tool = tools.find(entry => entry.name === READ);
    assert.equal(tool.annotations.readOnlyHint, true);
    const bytes = Buffer.byteLength(JSON.stringify(tool.inputSchema));
    assert.ok(bytes < 5000);
    if (who === 'member') {
        console.log(`  ${tool.name}: "${tool.title ?? tool.annotations.title}", schema ${bytes} bytes, description ${Buffer.byteLength(tool.description)} bytes`);
    }
}
console.log('PASS tools/list: artifact and broadside_artifacts for a write token, broadside_artifacts alone for a read-only one');

// Written with artifact, read with a read-only token.
const poll = `<h1>Vote</h1><button id="yes" onclick="broadside.submit('lunch', { choice: 'yes' })">Yes</button>`;
const { artifact_id, url } = await ok('member', 'artifact', { action: 'publish', project_id: project, task_id: task, title: 'Lunch poll', html: '<h1>Draft</h1>' });
await ok('manager', 'artifact', { action: 'publish', project_id: project, artifact_id, title: 'Lunch poll', html: poll });
await ok('member', 'artifact', { action: 'reply', artifact_id, body: 'Please vote today.' });
const long = 'é😀 page '.repeat(20000);
const second = (await ok('member', 'artifact', { action: 'publish', project_id: project, title: 'Long notes', markdown: long })).artifact_id;

const listed = await read('viewerRead', 'list', { project_id: project });
assert.deepEqual([listed.artifacts.map(row => row.artifact_id).sort(), listed.next_offset], [[artifact_id, second].sort(), null]);
assert.deepEqual((await read('viewerRead', 'list', { project_id: project, search: 'LUNCH' })).artifacts.map(row => row.title), ['Lunch poll']);
assert.deepEqual((await read('viewerRead', 'list', { project_id: project, task_id: task })).artifacts.map(row => [row.artifact_id, row.task_id, row.url]), [[artifact_id, task, url]]);
assert.equal((await read('viewerRead', 'list', { project_id: project, limit: 1 })).next_offset, 1);
const versions = await read('viewerRead', 'versions', { artifact_id });
assert.deepEqual(versions.versions.map(row => [row.version, row.author]), [[2, 'manager'], [1, 'member']]);
assert.equal((await read('viewerRead', 'read', { artifact_id, version: 1 })).body, '<h1>Draft</h1>');
assert.equal((await read('viewerRead', 'read', { artifact_id })).body, poll);
const { comments } = await read('viewerRead', 'comments', { project_id: project });
assert.deepEqual(comments.map(row => [row.username, row.body, row.artifact_title]), [['member', 'Please vote today.', 'Lunch poll']]);
assert.match((await read('viewerRead', 'contract')).text, /broadside\.submit/);
let text = '';
let parts = 0;
for (let offset = 0; offset !== null; parts++) {
    const part = await read('viewerRead', 'read', { artifact_id: second, body_offset: offset });
    text += part.body;
    offset = part.next_body_offset;
}
assert.ok(text === long);
// The older reads of artifact give the same answers.
assert.equal((await ok('member', 'artifact', { action: 'read', artifact_id })).body, poll);
assert.deepEqual((await ok('member', 'artifact', { action: 'list', project_id: project })).map(row => row.artifact_id), listed.artifacts.map(row => row.artifact_id));
assert.deepEqual(await ok('member', 'artifact', { action: 'comments', project_id: project }), comments);
console.log(`PASS list, read (a long page in ${parts} parts), versions, comments and contract with a read-only token`);

// The sharing state is for managers, and the link is for nobody.
const shared = await ok('manager', 'artifact', { action: 'share', artifact_id, enabled: true });
const link = shared.url.split(/[/=]/).pop();
const forManager = await read('manager', 'read', { artifact_id });
assert.equal(forManager.shared, true);
const forMember = await read('member', 'read', { artifact_id });
assert.ok(!('shared' in forMember));
assert.ok(link.length > 20 && !JSON.stringify([forManager, forMember]).includes(link));
console.log('PASS shared is shown to a manager only, and the public link to nobody');

// A person answers the poll in the browser.
const browser = await chromium.launch();
try {
    const page = await (await browser.newContext()).newPage();
    await page.goto(board);
    await page.getByLabel('Username').fill('viewer');
    await page.getByLabel('Password').fill('fixture-viewer');
    await page.locator('form button[type=submit], form input[type=submit]').first().click();
    await page.waitForURL(address => !address.pathname.startsWith('/login'));
    await page.goto(url);
    const frame = await (await page.waitForSelector('iframe')).contentFrame();
    await frame.click('#yes');
    const [reply] = await Promise.all([
        page.waitForResponse(response => response.request().method() === 'POST'),
        page.locator('.broadside-confirm button').first().click(),
    ]);
    assert.equal(reply.status(), 201);
    await page.goto(new URL(`?controller=ArtifactController&action=index&plugin=Broadside&project_id=${project}&search=lunch`, board).href);
    assert.equal(await page.getByRole('link', { name: 'Lunch poll' }).count() > 0, true);
    assert.equal(await page.getByRole('link', { name: 'Long notes' }).count(), 0);
} finally {
    await browser.close();
}
const answers = await read('viewerRead', 'submissions', { artifact_id, form_key: 'lunch' });
assert.deepEqual([answers.submissions.map(row => [row.username, row.data, row.version]), answers.next_since_id], [[['viewer', { choice: 'yes' }, 2]], null]);
console.log('PASS submissions returns the answer a person confirmed in the browser');

// Who is refused.
for (const args of [{ action: 'list', project_id: project }, { action: 'read', artifact_id }, { action: 'versions', artifact_id },
    { action: 'comments', project_id: project }, { action: 'submissions', artifact_id }]) {
    await refused(/^Access denied$/, 'outsider', READ, args);
}
await refused(/^Access denied$/, 'member', READ, { action: 'read', artifact_id: 99999 });
await refused(/^Access denied$/, 'member', READ, { action: 'list', project_id: other });
await refused(/no version 9/, 'member', READ, { action: 'read', artifact_id, version: 9 });
await refused(/limit is above the maximum/, 'member', READ, { action: 'list', project_id: project, limit: 101 });
await refused(/not found|unknown|read/i, 'memberRead', 'artifact', { action: 'publish', project_id: project, title: 'No', html: 'No' });
console.log('PASS outsiders, unknown ids and read-only writes are refused');
