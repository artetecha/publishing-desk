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
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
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
  'publishing-desk-list-media',
  'publishing-desk-update-image',
  'publishing-desk-preview-image',
  'publishing-desk-delete-image',
];

let failures = 0;
let nextId = 1;
// Each client is one signed-in user with its own MCP session.
const admin = { auth: AUTH, sessionId: null };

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
async function rpc(method, params, { notification = false, auth = true, session = true, client = admin } = {}) {
  const message = { jsonrpc: '2.0', method, ...(params === undefined ? {} : { params }) };
  if (!notification) message.id = nextId++;

  const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' };
  if (auth) headers.Authorization = client.auth;
  if (session && client.sessionId) headers['Mcp-Session-Id'] = client.sessionId;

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
async function callTool(name, args, client = admin) {
  const { body } = await rpc('tools/call', { name, arguments: args }, { client });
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

/** The error message of a refused call, lower-cased. */
const errorText = (call) =>
  (call.error ? JSON.stringify(call.error) : (call.result?.content || []).filter((c) => c.type === 'text').map((c) => c.text).join(' ')).toLowerCase();

/** Runs the MCP handshake for a client and stores its session ID. Returns the initialize reply. */
async function handshake(client, name) {
  const reply = await rpc('initialize', {
    protocolVersion: '2025-06-18',
    capabilities: {},
    clientInfo: { name, version: '1.0.0' },
  }, { client });
  client.sessionId = reply.headers.get('mcp-session-id');
  const initialized = await rpc('notifications/initialized', undefined, { notification: true, client });
  return { reply, initialized };
}

// 1. Handshake.
const { reply: init, initialized } = await handshake(admin, 'publishing-desk-ci');
check('initialize succeeds', init.status === 200 && init.body?.result?.serverInfo, init.body);
check('initialize returns an Mcp-Session-Id header', !!admin.sessionId);
check('notifications/initialized is accepted', initialized.status >= 200 && initialized.status < 300, `HTTP ${initialized.status}`);

// 2. Tool list.
const list = await rpc('tools/list', {});
const names = (list.body?.result?.tools || []).map((t) => t.name).sort();
check('tools/list has exactly the 10 Publishing Desk tools', JSON.stringify(names) === JSON.stringify([...EXPECTED_TOOLS].sort()), names);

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

// 5. update-image on an image uploaded by hand, not through the tool.
const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
const pngFile = join(mkdtempSync(join(tmpdir(), 'pd-smoke-')), 'hand-upload.png');
writeFileSync(pngFile, Buffer.from(PNG, 'base64'));
const handId = Number(wp('media', 'import', pngFile, '--title=Hand upload', '--alt=Original alt', '--caption=Original caption', '--desc=Original description', '--porcelain'));
const stored = (id) => ({
  alt_text: wp('post', 'meta', 'get', String(id), '_wp_attachment_image_alt'),
  title: wp('post', 'get', String(id), '--field=post_title'),
  caption: wp('post', 'get', String(id), '--field=post_excerpt'),
  description: wp('post', 'get', String(id), '--field=post_content'),
});
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
check('the hand-uploaded image starts with its original metadata', same(stored(handId), {
  alt_text: 'Original alt', title: 'Hand upload', caption: 'Original caption', description: 'Original description',
}), stored(handId));

const altOnly = await callTool('publishing-desk-update-image', { attachment_id: handId, alt_text: 'A single blue pixel' });
const afterAlt = { alt_text: 'A single blue pixel', title: 'Hand upload', caption: 'Original caption', description: 'Original description' };
check('update-image changes only the alt text when only alt_text is given', !refused(altOnly) && same(stored(handId), afterAlt), altOnly.error ?? stored(handId));
check('update-image returns the final values of all four fields', same(
  { alt_text: altOnly.data?.alt_text, title: altOnly.data?.title, caption: altOnly.data?.caption, description: altOnly.data?.description },
  afterAlt
), altOnly.data);
check('update-image returns the attachment ID, file URL and edit URL',
  altOnly.data?.attachment_id === handId && /hand-upload.*\.png$/.test(altOnly.data?.url || '') && (altOnly.data?.edit_url || '').includes(`post=${handId}&action=edit`), altOnly.data);

const allFour = { alt_text: 'A blue pixel on white', title: 'Blue pixel', caption: 'One pixel, enlarged', description: 'A test image uploaded by hand in wp-admin.' };
const updatedAll = await callTool('publishing-desk-update-image', { attachment_id: handId, ...allFour });
check('update-image changes all four fields at once', !refused(updatedAll) && same(stored(handId), allFour), updatedAll.error ?? stored(handId));

const clearCaption = await callTool('publishing-desk-update-image', { attachment_id: handId, caption: '' });
check('update-image with an empty caption clears it', !refused(clearCaption) && same(stored(handId), { ...allFour, caption: '' }), clearCaption.error ?? stored(handId));

const previewAfter = await callTool('publishing-desk-preview-image', { attachment_id: handId });
const imageBlock = (previewAfter.result?.content || []).find((c) => c.type === 'image');
check('preview-image carries the current metadata in the image block _meta', same(imageBlock?._meta?.['publishing-desk/image'], { attachment_id: handId, ...allFour, caption: '' }), imageBlock?._meta ?? previewAfter.error);

const notAttachmentId = Number(wp('post', 'create', '--post_type=post', '--post_title=Not an attachment', '--porcelain'));
const notAttachment = await callTool('publishing-desk-update-image', { attachment_id: notAttachmentId, alt_text: 'Nope' });
check('update-image refuses an ID that is not an attachment', refused(notAttachment) && errorText(notAttachment).includes('no attachment'), notAttachment.result ?? notAttachment.error);
const missing = await callTool('publishing-desk-update-image', { attachment_id: 999999, alt_text: 'Nope' });
check('update-image refuses an ID that does not exist', refused(missing) && errorText(missing).includes('no attachment'), missing.result ?? missing.error);

const documentId = Number(wp('post', 'create', '--post_type=attachment', '--post_mime_type=application/pdf', '--post_status=inherit', '--post_title=CI document', '--porcelain'));
const notImage = await callTool('publishing-desk-update-image', { attachment_id: documentId, title: 'Renamed' });
check('update-image refuses an attachment that is not an image', refused(notImage) && errorText(notImage).includes('not an image'), notImage.result ?? notImage.error);
check('the refused non-image keeps its title', wp('post', 'get', String(documentId), '--field=post_title') === 'CI document');

const empty = await callTool('publishing-desk-update-image', { attachment_id: handId });
check('update-image refuses a call with nothing to change', refused(empty) && errorText(empty).includes('at least one'), empty.result ?? empty.error);
const blankTitle = await callTool('publishing-desk-update-image', { attachment_id: handId, title: '' });
check('update-image refuses an empty title', refused(blankTitle) && stored(handId).title === allFour.title, blankTitle.result ?? blankTitle.error);
const spaces = await callTool('publishing-desk-update-image', { attachment_id: handId, title: '   ', alt_text: '  ', caption: 'Should not be saved' });
check('update-image refuses a whitespace-only title or alt text and changes nothing', refused(spaces) && errorText(spaces).includes('cannot be empty') && same(stored(handId), { ...allFour, caption: '' }), spaces.result ?? stored(handId));

// An author can upload files but may not edit an administrator's attachment.
const authorId = wp('user', 'create', 'pd-author', 'pd-author@example.com', '--role=author', '--porcelain');
const authorPassword = wp('eval', `echo WP_Application_Passwords::create_new_application_password( ${authorId}, array( "name" => "ci" ) )[0];`);
const author = { auth: 'Basic ' + Buffer.from(`pd-author:${authorPassword}`).toString('base64'), sessionId: null };
await handshake(author, 'publishing-desk-ci-author');
const forbidden = await callTool('publishing-desk-update-image', { attachment_id: handId, alt_text: 'Changed by the author' }, author);
check('update-image refuses a user who may not edit the attachment', refused(forbidden) && errorText(forbidden).includes('may not edit'), forbidden.result ?? forbidden.error);
check('the refused update leaves the alt text as it was', stored(handId).alt_text === allFour.alt_text, stored(handId));

// 6. list-media finds images, hand-uploaded ones included, with their text fields.
const noAltFile = join(dirname(pngFile), 'no-alt-probe.png');
writeFileSync(noAltFile, Buffer.from(PNG, 'base64'));
const noAltId = Number(wp('media', 'import', noAltFile, '--title=Missing alt probe', '--porcelain'));
const ids = (call) => (call.data?.images || []).map((i) => i.attachment_id);
const entry = (call, id) => (call.data?.images || []).find((i) => i.attachment_id === id);

const byFilename = await callTool('publishing-desk-list-media', { search: 'hand-upload' });
const handEntry = entry(byFilename, handId);
check('list-media finds a hand-uploaded image by file name', !refused(byFilename) && !!handEntry, byFilename.error ?? byFilename.data);
check('list-media returns the stored alt text, title, caption and description', !!handEntry && same(
  { alt_text: handEntry.alt_text, title: handEntry.title, caption: handEntry.caption, description: handEntry.description },
  stored(handId)
), handEntry);
check('list-media returns the file URL, edit URL and editable flag',
  !!handEntry && /hand-upload.*\.png$/.test(handEntry.url || '') && (handEntry.edit_url || '').includes(`post=${handId}&action=edit`) && handEntry.editable === true, handEntry);

const byTitle = await callTool('publishing-desk-list-media', { search: 'Blue pixel' });
check('list-media finds an image by title', ids(byTitle).includes(handId), byTitle.error ?? byTitle.data);
const documents = await callTool('publishing-desk-list-media', { search: 'CI document' });
check('list-media leaves out attachments that are not images', !refused(documents) && !ids(documents).includes(documentId), documents.data);

const noAlt = await callTool('publishing-desk-list-media', { missing_alt: true, per_page: 50 });
check('list-media with missing_alt lists images without alt text and no others',
  ids(noAlt).includes(noAltId) && !ids(noAlt).includes(handId) && (noAlt.data?.images || []).every((i) => i.alt_text === ''), noAlt.error ?? noAlt.data);

const page1 = await callTool('publishing-desk-list-media', { per_page: 1, page: 1 });
const page2 = await callTool('publishing-desk-list-media', { per_page: 1, page: 2 });
check('list-media lists the newest image first', JSON.stringify(ids(page1)) === JSON.stringify([noAltId]), page1.error ?? page1.data);
check('list-media pages without repeating an image', ids(page2).length === 1 && ids(page2)[0] !== noAltId, page2.data);
check('list-media reports the total and the number of pages',
  page1.data?.total >= 3 && page1.data?.total_pages === page1.data?.total && page1.data?.page === 1 && page1.data?.per_page === 1, page1.data);

const asAuthor = await callTool('publishing-desk-list-media', { search: 'hand-upload' }, author);
check('list-media tells an author they may not edit an administrator\'s image', entry(asAuthor, handId)?.editable === false, asAuthor.error ?? asAuthor.data);

const badPage = await callTool('publishing-desk-list-media', { per_page: 0 });
check('list-media refuses a per_page below 1', refused(badPage), badPage.result);
const hugePage = await callTool('publishing-desk-list-media', { page: 4611686018427387905 });
check('list-media refuses a page beyond 10,000', refused(hugePage), hugePage.result);

// 7. Save the fixture article as a draft with that image, tags and a series.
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

// 8. An unknown category is refused and nothing is written.
let before = postCount();
const unknown = await callTool('publishing-desk-save-article', {
  content_markdown: '# Should not exist\n\nBody.',
  categories: ['No Such Category ' + Date.now()],
});
check('save-article with an unknown category returns isError', unknown.result?.isError === true, unknown.error ?? unknown.result);
check('save-article with an unknown category creates no post', postCount() === before, `${before} -> ${postCount()}`);

// 9. Publishing directly is refused (PUBLISHING_DESK_ALLOW_PUBLISH is unset).
before = postCount();
const publish = await callTool('publishing-desk-save-article', { content_markdown: '# Should not go live\n\nBody.', status: 'publish' });
check('save-article with status "publish" is refused', refused(publish), publish.result);
check('the refused publish creates no post', postCount() === before, `${before} -> ${postCount()}`);

// 10. list-articles ordering. The older post is edited after both were published,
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

// 11. No credentials, no access.
const anonymous = await rpc(
  'initialize',
  { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'anonymous', version: '1.0.0' } },
  { auth: false, session: false }
);
check('a request with no Authorization header is refused', anonymous.status === 401 || anonymous.status === 403, { status: anonymous.status, body: anonymous.body });

console.log(failures ? `\n${failures} MCP check(s) failed` : '\nAll MCP checks passed');
process.exit(failures ? 1 : 0);
