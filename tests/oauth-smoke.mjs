// End-to-end OAuth 2.1 checks against a running test site. Drives the real
// WordPress login and consent pages with a cookie jar: nothing in src/ is
// bypassed for tests.
//
// Usage: node tests/oauth-smoke.mjs
//
// Environment:
//   WP_PATH        the WordPress install (tests/bin/install-wp.sh), used through WP-CLI
//   SITE_URL       default http://127.0.0.1:8080 (WP_ENVIRONMENT_TYPE local)
//   PROD_URL       default http://127.0.0.1:8082, the same site served with PD_TEST_ENVIRONMENT=production
//   CIMD_URL       default http://127.0.0.1:8081, a static server whose document root is CIMD_DIR
//   CIMD_DIR       where this script writes client metadata documents
//   ADMIN_USER     default admin
//   ADMIN_PASS     that user's password
//
// Exits 1 if any check fails. Needs Node 22 and wp on the PATH.
import { execFileSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { writeFileSync } from 'node:fs';
import { join } from 'node:path';

const WP_PATH = required('WP_PATH');
const SITE = (process.env.SITE_URL || 'http://127.0.0.1:8080').replace(/\/$/, '');
const PROD = (process.env.PROD_URL || 'http://127.0.0.1:8082').replace(/\/$/, '');
const CIMD = (process.env.CIMD_URL || 'http://127.0.0.1:8081').replace(/\/$/, '');
const CIMD_DIR = required('CIMD_DIR');
const ADMIN_USER = process.env.ADMIN_USER || 'admin';
let adminPass = required('ADMIN_PASS');

const LOOPBACK_REDIRECT = 'http://127.0.0.1:43110/callback';
const CLAUDE_REDIRECTS = ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'];
// The endpoint exactly as WordPress gives it (rest_url()); with plain permalinks that is index.php?rest_route=….
const MCP_URL = process.env.MCP_URL || `${SITE}/index.php?rest_route=/publishing-desk/mcp`;
const MCP_URL_SHORT = `${SITE}/?rest_route=/publishing-desk/mcp`;

let failures = 0;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function required(name) {
  if (!process.env[name]) {
    console.error(`${name} is not set`);
    process.exit(2);
  }
  return process.env[name];
}

function check(label, ok, detail) {
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${label}`);
  if (!ok) {
    failures++;
    if (detail !== undefined) console.log('     ', typeof detail === 'string' ? detail.slice(0, 1500) : JSON.stringify(detail).slice(0, 1500));
  }
  return !!ok;
}

function section(title) {
  console.log(`\n# ${title}`);
}

function wp(...args) {
  return execFileSync('wp', [`--path=${WP_PATH}`, ...args], { encoding: 'utf8' }).trim();
}

const b64url = (buf) => Buffer.from(buf).toString('base64url');

function pkce() {
  const verifier = b64url(randomBytes(48));
  return { verifier, challenge: b64url(createHash('sha256').update(verifier).digest()) };
}

const decodeEntities = (s) =>
  s.replace(/&#0*39;/g, "'").replace(/&quot;/g, '"').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&#0*38;|&amp;/g, '&');

/** A minimal cookie jar for one browser session. */
class Browser {
  cookies = new Map();

  header() {
    return [...this.cookies].map(([k, v]) => `${k}=${v}`).join('; ');
  }

  store(response) {
    for (const line of response.headers.getSetCookie()) {
      const [pair, ...attrs] = line.split(';');
      const eq = pair.indexOf('=');
      const name = pair.slice(0, eq).trim();
      const value = pair.slice(eq + 1).trim();
      const expired = attrs.some((a) => /^\s*expires=/i.test(a) && new Date(a.split('=')[1]) < new Date()) || attrs.some((a) => /^\s*max-age=0/i.test(a));
      if (expired || value === 'deleted') this.cookies.delete(name);
      else this.cookies.set(name, value);
    }
  }

  async fetch(url, init = {}) {
    const headers = { ...(init.headers || {}) };
    if (this.cookies.size) headers.Cookie = this.header();
    const response = await fetch(url, { ...init, headers, redirect: 'manual' });
    this.store(response);
    return response;
  }

  async login(user, pass) {
    await this.fetch(`${SITE}/wp-login.php`); // sets wordpress_test_cookie
    const response = await this.fetch(`${SITE}/wp-login.php`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ log: user, pwd: pass, 'wp-submit': 'Log In', redirect_to: `${SITE}/wp-admin/`, testcookie: '1' }),
    });
    return response.status === 302 && [...this.cookies.keys()].some((k) => k.startsWith('wordpress_logged_in_'));
  }
}

async function json(response) {
  const text = await response.text();
  try {
    return JSON.parse(text);
  } catch {
    return { unparsed: text.slice(0, 500) };
  }
}

async function postForm(url, params, headers = {}) {
  const response = await fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded', ...headers },
    body: new URLSearchParams(params),
    redirect: 'manual',
  });
  return { response, body: await json(response) };
}

/** Runs the authorization request. Returns { status, location, params, html, response }. */
async function authorize(browser, as, params) {
  const url = new URL(as.authorization_endpoint);
  for (const [k, v] of Object.entries(params)) if (v !== undefined) url.searchParams.set(k, v);
  const response = await browser.fetch(url);
  const location = response.headers.get('location');
  const html = response.status === 200 || response.status === 400 ? await response.text() : '';
  return { status: response.status, location, params: location ? Object.fromEntries(new URL(location, SITE).searchParams) : {}, html, response };
}

/** Submits the consent form on a page from authorize(). */
async function decide(browser, page, decision) {
  const form = page.html.match(/<form method="post" action="([^"]+)">([\s\S]*?)<\/form>/);
  if (!form) return { status: 0, location: null, params: {} };
  const fields = {};
  for (const m of form[2].matchAll(/<input type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"/g)) fields[decodeEntities(m[1])] = decodeEntities(m[2]);
  fields.decision = decision;
  const response = await browser.fetch(decodeEntities(form[1]), {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams(fields),
  });
  const location = response.headers.get('location');
  return { status: response.status, location, params: location ? Object.fromEntries(new URL(location).searchParams) : {} };
}

/** Full flow up to the authorization code. */
async function getCode(browser, as, clientId, redirectUri, extra = {}) {
  const { verifier, challenge } = pkce();
  const state = b64url(randomBytes(12));
  const page = await authorize(browser, as, {
    response_type: 'code',
    client_id: clientId,
    redirect_uri: redirectUri,
    code_challenge: challenge,
    code_challenge_method: 'S256',
    state,
    resource: MCP_URL,
    scope: 'publishing-desk',
    ...extra,
  });
  if (page.status !== 200) return { page, verifier, state };
  const decision = await decide(browser, page, 'approve');
  return { page, decision, code: decision.params.code, verifier, state };
}

async function exchange(as, clientId, code, verifier, redirectUri, extra = {}, headers = {}) {
  return postForm(as.token_endpoint, { grant_type: 'authorization_code', client_id: clientId, code, code_verifier: verifier, redirect_uri: redirectUri, resource: MCP_URL, ...extra }, headers);
}

async function refresh(as, clientId, refreshToken, extra = {}) {
  return postForm(as.token_endpoint, { grant_type: 'refresh_token', client_id: clientId, refresh_token: refreshToken, resource: MCP_URL, ...extra });
}

async function register(as, metadata) {
  const response = await fetch(as.registration_endpoint, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(metadata),
  });
  return { response, body: await json(response) };
}

/** initialize + tools/list with a Bearer token. Returns { status, tools, wwwAuthenticate }. */
async function mcpTools(accessToken) {
  const headers = { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: `Bearer ${accessToken}` };
  const init = await fetch(MCP_URL, {
    method: 'POST',
    headers,
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'oauth-smoke', version: '1.0.0' } } }),
  });
  await init.text();
  if (init.status !== 200) return { status: init.status, tools: null, wwwAuthenticate: init.headers.get('www-authenticate') };
  const session = init.headers.get('mcp-session-id');
  await fetch(MCP_URL, { method: 'POST', headers: { ...headers, 'Mcp-Session-Id': session }, body: JSON.stringify({ jsonrpc: '2.0', method: 'notifications/initialized' }) });
  const list = await fetch(MCP_URL, { method: 'POST', headers: { ...headers, 'Mcp-Session-Id': session }, body: JSON.stringify({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} }) });
  const body = await json(list);
  return { status: list.status, tools: (body.result?.tools || []).map((t) => t.name), wwwAuthenticate: list.headers.get('www-authenticate') };
}

// Sessionless tools/list: enough to tell a refused token (401) from an accepted one; use mcpTools() to prove a token works.
async function mcpStatus(accessToken) {
  const response = await fetch(MCP_URL, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: `Bearer ${accessToken}` },
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/list', params: {} }),
  });
  await response.text();
  return { status: response.status, wwwAuthenticate: response.headers.get('www-authenticate') || '' };
}

// ---------------------------------------------------------------------------
// 1. Discovery
// ---------------------------------------------------------------------------

section('Discovery');
const anonymous = await fetch(MCP_URL, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' },
  body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'x', version: '1' } } }),
});
await anonymous.text();
const challenge = anonymous.headers.get('www-authenticate') || '';
check('unauthenticated MCP request gets HTTP 401', anonymous.status === 401, `HTTP ${anonymous.status}`);
const prmUrl = challenge.match(/resource_metadata="([^"]+)"/)?.[1];
check('WWW-Authenticate is a Bearer challenge with resource_metadata and scope', /^Bearer /.test(challenge) && !!prmUrl && /scope="publishing-desk"/.test(challenge), challenge);
check('WWW-Authenticate has no error when no token was sent', !/error=/.test(challenge), challenge);

const badToken = await mcpStatus('pdat_not-a-real-token');
check('an invalid token gets 401 with error="invalid_token"', badToken.status === 401 && /error="invalid_token"/.test(badToken.wwwAuthenticate), badToken);

const prmResponse = await fetch(prmUrl);
const prm = await json(prmResponse);
check('Protected Resource Metadata is served at the advertised URL', prmResponse.status === 200, `HTTP ${prmResponse.status}`);
check('PRM resource is the MCP endpoint', prm.resource === MCP_URL, prm);
check('PRM lists the scope and the header bearer method', JSON.stringify(prm.scopes_supported) === '["publishing-desk"]' && JSON.stringify(prm.bearer_methods_supported) === '["header"]', prm);
check('PRM has CORS Access-Control-Allow-Origin: *', prmResponse.headers.get('access-control-allow-origin') === '*');
const rootPrm = await json(await fetch(`${SITE}/.well-known/oauth-protected-resource`));
check('PRM is also served at the root well-known URL', rootPrm.resource === MCP_URL, rootPrm);

const issuer = prm.authorization_servers?.[0];
check('PRM names one authorization server: the site', issuer === SITE, prm.authorization_servers);
const asResponse = await fetch(`${new URL(issuer).origin}/.well-known/oauth-authorization-server${new URL(issuer).pathname.replace(/\/$/, '')}`);
const as = await json(asResponse);
check('Authorization Server Metadata is served', asResponse.status === 200, `HTTP ${asResponse.status}`);
check('AS issuer matches the PRM authorization server', as.issuer === issuer, as.issuer);
check('AS metadata advertises S256 PKCE, CIMD, iss and the endpoints', JSON.stringify(as.code_challenge_methods_supported) === '["S256"]'
  && as.client_id_metadata_document_supported === true && as.authorization_response_iss_parameter_supported === true
  && !!as.authorization_endpoint && !!as.token_endpoint && !!as.registration_endpoint && !!as.revocation_endpoint, as);
check('AS metadata endpoints are on the issuer\'s origin', [as.authorization_endpoint, as.token_endpoint, as.registration_endpoint, as.revocation_endpoint].every((u) => new URL(u).origin === new URL(issuer).origin), as);
const oidc = await fetch(`${SITE}/.well-known/openid-configuration`);
const oidcBody = await oidc.text();
check('openid-configuration is not served', oidc.status !== 200 || !oidcBody.includes('"issuer"'), `HTTP ${oidc.status}`);
const preflight = await fetch(as.token_endpoint, { method: 'OPTIONS', headers: { Origin: 'http://localhost:6274', 'Access-Control-Request-Method': 'POST' } });
check('token endpoint answers a CORS preflight with Access-Control-Allow-Origin: *', preflight.headers.get('access-control-allow-origin') === '*' && !preflight.headers.get('access-control-allow-credentials'), Object.fromEntries(preflight.headers));

// ---------------------------------------------------------------------------
// 2. Dynamic Client Registration, authorize, consent, token, MCP
// ---------------------------------------------------------------------------

section('Dynamic Client Registration flow');
const dcr = await register(as, {
  client_name: 'OAuth smoke <b>test</b>',
  redirect_uris: [LOOPBACK_REDIRECT, ...CLAUDE_REDIRECTS],
  grant_types: ['authorization_code', 'refresh_token'],
  token_endpoint_auth_method: 'none',
  application_type: 'native',
});
const dcrId = dcr.body.client_id;
check('DCR registers a public client (201, no secret)', dcr.response.status === 201 && !!dcrId && !dcr.body.client_secret, dcr.body);
check('DCR strips markup from client_name', dcr.body.client_name === 'OAuth smoke test', dcr.body.client_name);

const admin = new Browser();
const before = await authorize(admin, as, { response_type: 'code', client_id: dcrId, redirect_uri: LOOPBACK_REDIRECT, code_challenge: pkce().challenge, code_challenge_method: 'S256', state: 's' });
check('authorize sends a signed-out user to wp-login.php with the request intact', before.status === 302 && /wp-login\.php/.test(before.location) && decodeURIComponent(before.location).includes(dcrId), before.location);
check('admin can log in through wp-login.php', await admin.login(ADMIN_USER, adminPass));

const flow = await getCode(admin, as, dcrId, LOOPBACK_REDIRECT);
check('consent page is shown (200)', flow.page.status === 200, flow.page.status);
check('consent page forbids framing', flow.page.response.headers.get('x-frame-options') === 'DENY' && /frame-ancestors 'none'/.test(flow.page.response.headers.get('content-security-policy') || ''));
check('consent page names the app, its host and warns that the name is self-declared', flow.page.html.includes('OAuth smoke test') && flow.page.html.includes('127.0.0.1') && /chose this name itself/.test(flow.page.html));
check('consent page shows the signed-in user and a switch-account link', flow.page.html.includes(ADMIN_USER) && /Switch account/.test(flow.page.html));
check('approving redirects to the registered redirect URI with code, state and iss', flow.decision?.location?.startsWith(LOOPBACK_REDIRECT) && !!flow.code && flow.decision.params.state === flow.state && flow.decision.params.iss === issuer, flow.decision);

const tokens = await exchange(as, dcrId, flow.code, flow.verifier, LOOPBACK_REDIRECT);
check('token endpoint returns access and refresh tokens', tokens.response.status === 200 && tokens.body.token_type === 'Bearer' && !!tokens.body.access_token && !!tokens.body.refresh_token, tokens.body);
check('tokens carry the pdat_ and pdrt_ prefixes', tokens.body.access_token?.startsWith('pdat_') && tokens.body.refresh_token?.startsWith('pdrt_'));
check('token response has Cache-Control: no-store', (tokens.response.headers.get('cache-control') || '').includes('no-store'));
const mcp = await mcpTools(tokens.body.access_token);
check('tools/list succeeds with the Bearer token', mcp.status === 200 && mcp.tools?.length === 10, mcp);

const connections = Number(wp('eval', `echo count( \\PublishingDesk\\OAuth\\Tokens::connections( (int) get_user_by( 'login', '${ADMIN_USER}' )->ID ) );`));
check('the connection is listed under Connected apps', connections >= 1, connections);

// Deny.
const denied = await getCode(admin, as, dcrId, LOOPBACK_REDIRECT);
const deny = await decide(admin, denied.page, 'deny');
check('denying redirects with error=access_denied and iss', deny.params.error === 'access_denied' && deny.params.iss === issuer, deny);

// ---------------------------------------------------------------------------
// 3. Refresh rotation and reuse detection
// ---------------------------------------------------------------------------

section('Refresh tokens');
const first = await refresh(as, dcrId, tokens.body.refresh_token);
check('refresh returns a new access and refresh token', first.response.status === 200 && first.body.refresh_token && first.body.refresh_token !== tokens.body.refresh_token, first.body);
check('the refreshed access token works', (await mcpTools(first.body.access_token)).status === 200);
const reuse = await refresh(as, dcrId, tokens.body.refresh_token);
check('reusing the old refresh token is refused (invalid_grant)', reuse.response.status === 400 && reuse.body.error === 'invalid_grant', reuse.body);
const afterReuse = await refresh(as, dcrId, first.body.refresh_token);
check('reuse revoked the family: the newest refresh token is refused too', afterReuse.body.error === 'invalid_grant', afterReuse.body);
check('reuse revoked the family: the newest access token is refused', (await mcpStatus(first.body.access_token)).status === 401);
const widen = await getCode(admin, as, dcrId, LOOPBACK_REDIRECT);
const widenTokens = await exchange(as, dcrId, widen.code, widen.verifier, LOOPBACK_REDIRECT);
const widened = await refresh(as, dcrId, widenTokens.body.refresh_token, { scope: 'publishing-desk admin' });
check('a refresh cannot widen the scope', widened.body.error === 'invalid_scope', widened.body);

// Revocation endpoint (RFC 7009).
const revoked = await postForm(as.revocation_endpoint, { token: widenTokens.body.refresh_token, client_id: dcrId });
check('revocation endpoint answers 200', revoked.response.status === 200, revoked.body);
check('revoking the refresh token revoked its access token', (await mcpStatus(widenTokens.body.access_token)).status === 401);

// ---------------------------------------------------------------------------
// 4. Client ID Metadata Document
// ---------------------------------------------------------------------------

section('Client ID Metadata Document');
const cimdId = `${CIMD}/oauth-smoke-client.json`;
writeFileSync(join(CIMD_DIR, 'oauth-smoke-client.json'), JSON.stringify({
  client_id: cimdId,
  client_name: 'OAuth smoke CIMD client',
  redirect_uris: [LOOPBACK_REDIRECT],
  grant_types: ['authorization_code', 'refresh_token'],
  response_types: ['code'],
  token_endpoint_auth_method: 'none',
}));
const cimdFlow = await getCode(admin, as, cimdId, LOOPBACK_REDIRECT);
check('CIMD client reaches the consent page with its client_id host shown', cimdFlow.page.status === 200 && cimdFlow.page.html.includes('OAuth smoke CIMD client') && !/chose this name itself/.test(cimdFlow.page.html), cimdFlow.page.status);
const cimdTokens = await exchange(as, cimdId, cimdFlow.code, cimdFlow.verifier, LOOPBACK_REDIRECT);
check('CIMD client exchanges its code', cimdTokens.response.status === 200 && !!cimdTokens.body.access_token, cimdTokens.body);
const cimdMcp = await mcpTools(cimdTokens.body.access_token);
check('tools/list succeeds with the CIMD client\'s token', cimdMcp.status === 200 && cimdMcp.tools?.length === 10, cimdMcp);

const mismatchId = `${CIMD}/oauth-smoke-mismatch.json`;
writeFileSync(join(CIMD_DIR, 'oauth-smoke-mismatch.json'), JSON.stringify({ client_id: `${CIMD}/someone-else.json`, client_name: 'Mismatch', redirect_uris: [LOOPBACK_REDIRECT] }));
const mismatch = await getCode(admin, as, mismatchId, LOOPBACK_REDIRECT);
check('a document whose client_id differs from its URL gets an error page and no redirect', mismatch.page.status === 400 && !mismatch.page.location, { status: mismatch.page.status, location: mismatch.page.location });

const jwtId = `${CIMD}/oauth-smoke-jwt.json`;
writeFileSync(join(CIMD_DIR, 'oauth-smoke-jwt.json'), JSON.stringify({ client_id: jwtId, client_name: 'JWT', redirect_uris: [LOOPBACK_REDIRECT], token_endpoint_auth_method: 'private_key_jwt' }));
const jwt = await getCode(admin, as, jwtId, LOOPBACK_REDIRECT);
check('a private_key_jwt document is refused with a clear error', jwt.page.status === 400 && /private_key_jwt/.test(jwt.page.html), jwt.page.status);

// ---------------------------------------------------------------------------
// 5. Confidential client (client_secret_basic): the Basic header must not trip Application Passwords
// ---------------------------------------------------------------------------

section('Confidential client');
const secretClient = await register(as, { client_name: 'Secret client', redirect_uris: [CLAUDE_REDIRECTS[0]], grant_types: ['authorization_code'], token_endpoint_auth_method: 'client_secret_basic' });
check('DCR issues a client_secret for client_secret_basic', secretClient.response.status === 201 && secretClient.body.client_secret?.startsWith('pdcs_'), secretClient.body);
const secretFlow = await getCode(admin, as, secretClient.body.client_id, CLAUDE_REDIRECTS[0]);
check('claude.ai redirect URI gets a code', !!secretFlow.code && secretFlow.decision.location.startsWith(CLAUDE_REDIRECTS[0]), secretFlow.decision);
const basic = 'Basic ' + Buffer.from(`${encodeURIComponent(secretClient.body.client_id)}:${encodeURIComponent(secretClient.body.client_secret)}`).toString('base64');
const wrongSecret = await exchange(as, secretClient.body.client_id, secretFlow.code, secretFlow.verifier, CLAUDE_REDIRECTS[0], {}, { Authorization: 'Basic ' + Buffer.from(`${secretClient.body.client_id}:wrong`).toString('base64') });
check('a wrong client secret gets 401 invalid_client', wrongSecret.response.status === 401 && wrongSecret.body.error === 'invalid_client', wrongSecret.body);
const secretTokens = await exchange(as, secretClient.body.client_id, secretFlow.code, secretFlow.verifier, CLAUDE_REDIRECTS[0], {}, { Authorization: basic });
check('client_secret_basic exchange succeeds, with no refresh token when not registered for it', secretTokens.response.status === 200 && !!secretTokens.body.access_token && !secretTokens.body.refresh_token, secretTokens.body);

// ---------------------------------------------------------------------------
// 6. Negative cases
// ---------------------------------------------------------------------------

section('Refusals');
// PKCE mismatch: refused, and the code is not burned by the failed attempt.
const pk = await getCode(admin, as, dcrId, LOOPBACK_REDIRECT);
const pkBad = await exchange(as, dcrId, pk.code, pkce().verifier, LOOPBACK_REDIRECT);
check('a wrong PKCE verifier is refused (invalid_grant)', pkBad.body.error === 'invalid_grant', pkBad.body);
const pkGood = await exchange(as, dcrId, pk.code, pk.verifier, LOOPBACK_REDIRECT);
check('the right verifier still works after a failed attempt', pkGood.response.status === 200, pkGood.body);

// Code reuse revokes what the code produced.
const reused = await exchange(as, dcrId, pk.code, pk.verifier, LOOPBACK_REDIRECT);
check('a code used twice is refused', reused.body.error === 'invalid_grant', reused.body);
check('reusing a code revoked the access token issued from it', (await mcpStatus(pkGood.body.access_token)).status === 401);
const reusedRefresh = await refresh(as, dcrId, pkGood.body.refresh_token);
check('reusing a code revoked the refresh token issued from it', reusedRefresh.body.error === 'invalid_grant', reusedRefresh.body);

// plain PKCE and a missing challenge.
const { challenge: plainChallenge } = pkce();
const plain = await authorize(admin, as, { response_type: 'code', client_id: dcrId, redirect_uri: LOOPBACK_REDIRECT, code_challenge: plainChallenge, code_challenge_method: 'plain', state: 'p' });
check('code_challenge_method=plain is refused with a redirect (invalid_request, state, iss)', plain.status === 302 && plain.params.error === 'invalid_request' && plain.params.state === 'p' && plain.params.iss === issuer, plain.params);
const noChallenge = await authorize(admin, as, { response_type: 'code', client_id: dcrId, redirect_uri: LOOPBACK_REDIRECT, state: 'n' });
check('a missing code_challenge is refused', noChallenge.params.error === 'invalid_request', noChallenge.params);

// Expired code.
const exp = await getCode(admin, as, dcrId, LOOPBACK_REDIRECT);
wp('eval', "global $wpdb; $wpdb->query( 'UPDATE ' . \\PublishingDesk\\OAuth\\Schema::codes() . ' SET expires_at = 1 WHERE used_at IS NULL' );");
const expired = await exchange(as, dcrId, exp.code, exp.verifier, LOOPBACK_REDIRECT);
check('an expired code is refused', expired.body.error === 'invalid_grant' && /expired/.test(expired.body.error_description), expired.body);

// redirect_uri mismatch: error page, never a redirect.
const wrongRedirect = await authorize(admin, as, { response_type: 'code', client_id: dcrId, redirect_uri: 'https://attacker.example/callback', code_challenge: pkce().challenge, code_challenge_method: 'S256', state: 'r' });
check('an unregistered redirect_uri gets an error page and no redirect', wrongRedirect.status === 400 && !wrongRedirect.location, { status: wrongRedirect.status, location: wrongRedirect.location });
const unknownClient = await authorize(admin, as, { response_type: 'code', client_id: 'pdc_doesnotexist', redirect_uri: LOOPBACK_REDIRECT, code_challenge: pkce().challenge, code_challenge_method: 'S256' });
check('an unknown client_id gets an error page and no redirect', unknownClient.status === 400 && !unknownClient.location, unknownClient.status);
const loopbackPort = await getCode(admin, as, dcrId, 'http://127.0.0.1:51234/callback');
check('a loopback redirect may use another port (RFC 8252)', !!loopbackPort.code, loopbackPort.page.status);
const redirectSwap = await getCode(admin, as, dcrId, LOOPBACK_REDIRECT);
const swapped = await exchange(as, dcrId, redirectSwap.code, redirectSwap.verifier, CLAUDE_REDIRECTS[0]);
check('a token request with a different redirect_uri is refused', swapped.body.error === 'invalid_grant', swapped.body);

// Another resource.
const otherResource = await authorize(admin, as, { response_type: 'code', client_id: dcrId, redirect_uri: LOOPBACK_REDIRECT, code_challenge: pkce().challenge, code_challenge_method: 'S256', resource: 'https://other.example/mcp', state: 't' });
check('authorize with another resource is refused (invalid_target)', otherResource.params.error === 'invalid_target', otherResource.params);
const res = await getCode(admin, as, dcrId, LOOPBACK_REDIRECT);
const resTokens = await exchange(as, dcrId, res.code, res.verifier, LOOPBACK_REDIRECT, { resource: 'https://other.example/mcp' });
check('a token request for another resource is refused (invalid_target)', resTokens.body.error === 'invalid_target', resTokens.body);
if (MCP_URL.includes('rest_route=')) {
  const shortForm = await getCode(admin, as, dcrId, LOOPBACK_REDIRECT, { resource: MCP_URL_SHORT });
  check('the /?rest_route= form of the endpoint is accepted as the same resource', !!shortForm.code, shortForm.page.params);
}
const unknownScope = await authorize(admin, as, { response_type: 'code', client_id: dcrId, redirect_uri: LOOPBACK_REDIRECT, code_challenge: pkce().challenge, code_challenge_method: 'S256', scope: 'publishing-desk wp:admin' });
check('an unknown scope is refused (invalid_scope)', unknownScope.params.error === 'invalid_scope', unknownScope.params);

// The token only works on the MCP route, and only in the header.
const live = await exchange(as, dcrId, res.code, res.verifier, LOOPBACK_REDIRECT);
check('(a fresh token for the next checks)', live.response.status === 200, live.body);
const posts = await fetch(`${SITE}/?rest_route=/wp/v2/posts`, { headers: { Authorization: `Bearer ${live.body.access_token}` } });
const postsBody = await json(posts);
check('the token is refused on /wp/v2/posts', posts.status === 401 && postsBody.code === 'publishing_desk_bearer_not_allowed', { status: posts.status, body: postsBody });
const me = await fetch(`${SITE}/?rest_route=/wp/v2/users/me`, { headers: { Authorization: `Bearer ${live.body.access_token}` } });
check('the token does not authenticate /wp/v2/users/me', me.status === 401, me.status);
const query = await fetch(`${MCP_URL}${MCP_URL.includes('?') ? '&' : '?'}access_token=${encodeURIComponent(live.body.access_token)}`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' },
  body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/list', params: {} }),
});
await query.text();
check('a token in the query string is ignored (401)', query.status === 401, query.status);

// WordPress takes rest_route from a form body before the path, so a request whose path is the
// MCP route can be dispatched elsewhere. The token must follow the route WordPress dispatches.
const smuggled = await fetch(`${SITE}/wp-json/publishing-desk/mcp`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/x-www-form-urlencoded', Authorization: `Bearer ${live.body.access_token}` },
  body: new URLSearchParams({ rest_route: '/wp/v2/users/me' }),
});
const smuggledBody = await json(smuggled);
check('a form body naming another rest_route does not carry the token there', smuggled.status === 401 && !smuggledBody.id, { status: smuggled.status, body: smuggledBody });
const batch = await fetch(`${SITE}/?rest_route=/batch/v1`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${live.body.access_token}` },
  body: JSON.stringify({ requests: [{ method: 'POST', path: '/wp/v2/posts', body: { title: 'via batch' } }] }),
});
const batchBody = await json(batch);
check('the token is refused on the batch endpoint', batch.status === 401, { status: batch.status, body: batchBody });
const ajax = await fetch(`${SITE}/wp-admin/admin-ajax.php?rest_route=/publishing-desk/mcp`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/x-www-form-urlencoded', Authorization: `Bearer ${live.body.access_token}` },
  body: new URLSearchParams({ action: 'heartbeat' }),
});
const ajaxBody = await ajax.text();
check('admin-ajax does not accept the token, even with the MCP route in its query string', ajaxBody.includes('"wp-auth-check":false'), { status: ajax.status, body: ajaxBody.slice(0, 300) });

// A user who cannot edit posts cannot authorise.
const readerPass = b64url(randomBytes(12));
wp('user', 'create', 'oauth-reader', 'oauth-reader@example.com', '--role=subscriber', `--user_pass=${readerPass}`, '--porcelain');
const reader = new Browser();
check('a subscriber can log in', await reader.login('oauth-reader', readerPass));
const readerFlow = await authorize(reader, as, { response_type: 'code', client_id: dcrId, redirect_uri: LOOPBACK_REDIRECT, code_challenge: pkce().challenge, code_challenge_method: 'S256', state: 'u' });
check('a user without edit_posts cannot authorise (access_denied)', readerFlow.params.error === 'access_denied', readerFlow.params);

// Plain HTTP outside a local environment.
const prodMetadata = await fetch(`${PROD}/.well-known/oauth-authorization-server`);
check('outside local, metadata over plain http is refused', prodMetadata.status === 403, prodMetadata.status);
const prodToken = await postForm(`${PROD}/?rest_route=/publishing-desk/oauth/token`, { grant_type: 'authorization_code', client_id: dcrId, code: 'x' });
check('outside local, the token endpoint over plain http is refused', prodToken.response.status === 400 && /HTTPS/.test(prodToken.body.error_description || ''), prodToken.body);
const prodAuthorize = await fetch(`${PROD}/?publishing-desk-oauth=authorize&client_id=${dcrId}`, { redirect: 'manual' });
check('outside local, the authorize page over plain http is refused', prodAuthorize.status === 400 && !prodAuthorize.headers.get('location'), prodAuthorize.status);

// A password change revokes every token of the user.
check('(the token works before the password change)', (await mcpTools(live.body.access_token)).status === 200);
adminPass = b64url(randomBytes(12));
wp('user', 'update', ADMIN_USER, `--user_pass=${adminPass}`, '--skip-email');
check('changing the password revokes the user\'s tokens', (await mcpStatus(live.body.access_token)).status === 401);
const afterPassword = await refresh(as, dcrId, live.body.refresh_token);
check('changing the password revokes refresh tokens too', afterPassword.body.error === 'invalid_grant', afterPassword.body);

// DCR rate limit: 10 registrations per address per hour.
wp('transient', 'delete', '--all');
let limited = null;
for (let i = 1; i <= 11; i++) {
  const r = await register(as, { client_name: `Burst ${i}`, redirect_uris: [LOOPBACK_REDIRECT] });
  if (r.response.status !== 201) {
    limited = { attempt: i, status: r.response.status, body: r.body };
    break;
  }
}
check('the 11th registration within an hour is refused with 429', limited?.attempt === 11 && limited.status === 429, limited);
const badRedirect = await register(as, { client_name: 'Bad', redirect_uris: ['http://example.com/callback'] });
check('(still rate limited, so even invalid input gets 429)', badRedirect.response.status === 429, badRedirect.body);
wp('transient', 'delete', '--all');
const invalidRedirect = await register(as, { client_name: 'Bad', redirect_uris: ['http://example.com/callback'] });
check('DCR refuses a plain-http redirect URI that is not loopback', invalidRedirect.body.error === 'invalid_redirect_uri', invalidRedirect.body);
const wildcard = await register(as, { client_name: 'Bad', redirect_uris: ['https://*.example.com/callback'] });
check('DCR refuses a wildcard redirect URI', wildcard.body.error === 'invalid_redirect_uri', wildcard.body);
const longName = await register(as, { client_name: 'x'.repeat(101), redirect_uris: [LOOPBACK_REDIRECT] });
check('DCR refuses a client_name over 100 characters', longName.body.error === 'invalid_client_metadata', longName.body);

console.log(failures ? `\n${failures} OAuth check(s) failed` : '\nAll OAuth checks passed');
process.exit(failures ? 1 : 0);
