// End-to-end check of the MCP server against a running test site.
//
// Usage: node tests/mcp-smoke.mjs
//
// Environment:
//   WP_PATH   the WordPress install (tests/bin/install-wp.sh), read with WP-CLI to check what was stored
//   MCP_URL   default http://127.0.0.1:8080/?rest_route=/publishing-desk/mcp
//   MCP_AUTH  "user:application-password"
//
// Exits 1 if any check fails. Needs Node 18+ (fetch) and wp on the PATH.
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const WP_PATH = required('WP_PATH');
const MCP_URL = process.env.MCP_URL || 'http://127.0.0.1:8080/?rest_route=/publishing-desk/mcp';
const AUTH = 'Basic ' + Buffer.from(required('MCP_AUTH')).toString('base64');
const ARTICLE = readFileSync(fileURLToPath(new URL('./fixtures/article.md', import.meta.url)), 'utf8');

const EXPECTED_TOOLS = [
  'publishing-desk-get-site-profile',
  'publishing-desk-list-articles',
  'publishing-desk-get-article',
  'publishing-desk-save-article',
  'publishing-desk-generate-image',
  'publishing-desk-import-image',
  'publishing-desk-preview-image',
  'publishing-desk-delete-image',
];

let failures = 0;
let nextId = 1;
let sessionId = null;

function required(name) {
  const value = process.env[name];
  if (!value) {
    console.error(`${name} is not set`);
    process.exit(2);
  }
  return value;
}

function check(label, ok, detail) {
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${label}`);
  if (!ok) {
    failures++;
    if (detail !== undefined) console.log('     ', typeof detail === 'string' ? detail : JSON.stringify(detail).slice(0, 1500));
  }
  return ok;
}

function wp(...args) {
  return execFileSync('wp', [`--path=${WP_PATH}`, ...args], { encoding: 'utf8' }).trim();
}

function postCount() {
  return Number(wp('post', 'list', '--post_type=post', '--post_status=any', '--format=count'));
}

/** Sends one JSON-RPC message. Returns { status, headers, body } where body is the parsed reply (or null). */
async function rpc(method, params, { notification = false, auth = true, session = true } = {}) {
  const message = { jsonrpc: '2.0', method, ...(params === undefined ? {} : { params }) };
  if (!notification) message.id = nextId++;

  const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' };
  if (auth) headers.Authorization = AUTH;
  if (session && sessionId) headers['Mcp-Session-Id'] = sessionId;

  const response = await fetch(MCP_URL, { method: 'POST', headers, body: JSON.stringify(message) });
  const text = await response.text();
  let body = null;
  if (text.trim()) {
    // Streamable HTTP may answer with JSON or with a one-event SSE stream.
    const json = (response.headers.get('content-type') || '').includes('text/event-stream')
      ? text.split('\n').filter((l) => l.startsWith('data:')).map((l) => l.slice(5).trim()).pop()
      : text;
    try {
      body = JSON.parse(json);
    } catch {
      body = { unparsed: text.slice(0, 1500) };
    }
  }
  return { status: response.status, headers: response.headers, body };
}

/** Calls a tool. Returns { result, data, error } where data is the structured or JSON text payload. */
async function callTool(name, args) {
  const { body } = await rpc('tools/call', { name, arguments: args });
  if (!body || body.error || !body.result) return { result: null, data: null, error: body?.error ?? body };
  const result = body.result;
  let data = result.structuredContent ?? null;
  if (data === null) {
    const text = (result.content || []).find((c) => c.type === 'text');
    try {
      data = text ? JSON.parse(text.text) : null;
    } catch {
      data = text ? text.text : null;
    }
  }
  return { result, data, error: null };
}

/** True if the call was refused: a JSON-RPC error or a tool result with isError. */
const refused = (call) => call.error !== null || call.result?.isError === true;

// 1. Handshake.
const init = await rpc('initialize', {
  protocolVersion: '2025-06-18',
  capabilities: {},
  clientInfo: { name: 'publishing-desk-ci', version: '1.0.0' },
});
sessionId = init.headers.get('mcp-session-id');
check('initialize succeeds', init.status === 200 && init.body?.result?.serverInfo, init.body);
check('initialize returns an Mcp-Session-Id header', !!sessionId);
const initialized = await rpc('notifications/initialized', undefined, { notification: true });
check('notifications/initialized is accepted', initialized.status >= 200 && initialized.status < 300, `HTTP ${initialized.status}`);

// 2. Tool list.
const list = await rpc('tools/list', {});
const names = (list.body?.result?.tools || []).map((t) => t.name).sort();
check('tools/list has exactly the 8 Publishing Desk tools', JSON.stringify(names) === JSON.stringify([...EXPECTED_TOOLS].sort()), names);

// The Series plugin adds a custom taxonomy: the site profile must offer it.
const profile = await callTool('publishing-desk-get-site-profile', {});
const taxonomies = (profile.data?.taxonomies || []).map((t) => t.name);
check('site profile lists the series taxonomy', taxonomies.includes('series'), taxonomies);
check('site profile reports image generation with the fake provider', profile.data?.images?.generation_available === true && profile.data?.images?.provider === 'fake', profile.data?.images);

// 3. Generate an image with the fake provider (2560x1440 PNG).
const generated = await callTool('publishing-desk-generate-image', {
  prompt: 'A plain test pattern used by continuous integration',
  alt_text: 'A yellow rectangle on a dark blue background',
  aspect_ratio: '16:9',
});
const attachmentId = Number(generated.data?.attachment_id || 0);
check('generate-image returns an attachment_id', !generated.error && !generated.result?.isError && attachmentId > 0, generated.error ?? generated.result);
if (attachmentId) {
  const storedMime = wp('post', 'get', String(attachmentId), '--field=post_mime_type');
  check('generated image is stored as image/webp', storedMime === 'image/webp', storedMime);
  const meta = JSON.parse(wp('post', 'meta', 'get', String(attachmentId), '_wp_attachment_metadata', '--format=json'));
  check('generated image is at most 2048 px wide', meta.width > 0 && meta.width <= 2048, `width ${meta.width}`);
}

// 4. Preview it.
if (attachmentId) {
  const preview = await callTool('publishing-desk-preview-image', { attachment_id: attachmentId });
  const types = (preview.result?.content || []).map((c) => c.type);
  check('preview-image returns image content', types.includes('image'), preview.error ?? types);
}

// 5. Save the fixture article as a draft with that image, tags and a series.
wp('term', 'create', 'series', 'Romans in Brief', '--porcelain');
const saved = await callTool('publishing-desk-save-article', {
  content_markdown: ARTICLE,
  tags: ['grace', 'romans'],
  terms: { series: ['Romans in Brief'] },
  ...(attachmentId ? { featured_image_id: attachmentId } : {}),
});
const postId = Number(saved.data?.post_id || 0);
if (check('save-article creates a post', !refused(saved) && postId > 0, saved.error ?? saved.result)) {
  check('the post is a draft', wp('post', 'get', String(postId), '--field=post_status') === 'draft');
  const footnotes = JSON.parse(wp('post', 'meta', 'get', String(postId), 'footnotes') || '[]');
  check('the footnotes post meta holds 2 entries', Array.isArray(footnotes) && footnotes.length === 2, footnotes);
  const tags = wp('post', 'term', 'list', String(postId), 'post_tag', '--field=name').split('\n').sort();
  check('the tags are assigned', JSON.stringify(tags) === JSON.stringify(['grace', 'romans']), tags);
  const series = wp('post', 'term', 'list', String(postId), 'series', '--field=name');
  check('the series term is assigned', series === 'Romans in Brief', series);
  if (attachmentId) {
    const thumbnail = Number(wp('post', 'meta', 'get', String(postId), '_thumbnail_id') || 0);
    check('the featured image is set', thumbnail === attachmentId, `thumbnail ${thumbnail}`);
  }
}

// 6. An unknown category is refused and nothing is written.
let before = postCount();
const unknown = await callTool('publishing-desk-save-article', {
  content_markdown: '# Should not exist\n\nBody.',
  categories: ['No Such Category ' + Date.now()],
});
check('save-article with an unknown category returns isError', unknown.result?.isError === true, unknown.error ?? unknown.result);
check('save-article with an unknown category creates no post', postCount() === before, `${before} -> ${postCount()}`);

// 7. Publishing directly is refused (PUBLISHING_DESK_ALLOW_PUBLISH is unset).
before = postCount();
const publish = await callTool('publishing-desk-save-article', { content_markdown: '# Should not go live\n\nBody.', status: 'publish' });
check('save-article with status "publish" is refused', refused(publish), publish.result);
check('the refused publish creates no post', postCount() === before, `${before} -> ${postCount()}`);

// 8. list-articles ordering. The older post is edited after both were published,
// so sorting by last modified and by publication date give opposite orders.
// WordPress sets post_modified to post_date when it inserts a post with an explicit
// date, so the newer post keeps a 2002 modified time and the two cannot tie.
const older = Number(wp('post', 'create', '--post_type=post', '--post_status=publish', '--post_title=Orderprobe older', '--post_date=2001-01-01 10:00:00', '--porcelain'));
const newer = Number(wp('post', 'create', '--post_type=post', '--post_status=publish', '--post_title=Orderprobe newer', '--post_date=2002-01-01 10:00:00', '--porcelain'));
wp('post', 'update', String(older), '--post_content=Edited after publication.');
const olderModified = wp('post', 'get', String(older), '--field=post_modified');
const newerModified = wp('post', 'get', String(newer), '--field=post_modified');
check('the older probe post was modified after the newer one', newerModified === '2002-01-01 10:00:00' && olderModified > newerModified, { olderModified, newerModified });

const probeOrder = (call) => (call.data?.articles || []).map((a) => a.post_id).filter((id) => id === older || id === newer);
const byDefault = await callTool('publishing-desk-list-articles', { status: 'publish', search: 'Orderprobe' });
check('list-articles sorts by last modified by default', JSON.stringify(probeOrder(byDefault)) === JSON.stringify([older, newer]), byDefault.error ?? byDefault.data);
const byModified = await callTool('publishing-desk-list-articles', { status: 'publish', search: 'Orderprobe', orderby: 'modified' });
check('list-articles with orderby "modified" sorts by last modified', JSON.stringify(probeOrder(byModified)) === JSON.stringify([older, newer]), byModified.error ?? byModified.data);
const byDate = await callTool('publishing-desk-list-articles', { status: 'publish', search: 'Orderprobe', orderby: 'date' });
check('list-articles with orderby "date" sorts by publication date', JSON.stringify(probeOrder(byDate)) === JSON.stringify([newer, older]), byDate.error ?? byDate.data);
const badOrder = await callTool('publishing-desk-list-articles', { orderby: 'title' });
check('list-articles with an unknown orderby is refused', refused(badOrder), badOrder.result);

// 9. No credentials, no access.
const anonymous = await rpc(
  'initialize',
  { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'anonymous', version: '1.0.0' } },
  { auth: false, session: false }
);
check('a request with no Authorization header is refused', anonymous.status === 401 || anonymous.status === 403, { status: anonymous.status, body: anonymous.body });

console.log(failures ? `\n${failures} MCP check(s) failed` : '\nAll MCP checks passed');
process.exit(failures ? 1 : 0);
