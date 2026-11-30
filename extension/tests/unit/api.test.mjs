import { test } from 'node:test';
import assert from 'node:assert/strict';
import { ApiClient, ApiError, parseRetryAfter } from '../../src/lib/api.js';
import { Store, createMemoryArea } from '../../src/lib/storage.js';

const BASE = 'https://datahub.akdwk.in';
const json = (status, body, headers = {}) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json', ...headers } });
const ok = (data, status = 200) => json(status, { success: true, data });
const err = (status, code, extra = {}, headers = {}) => json(status, { success: false, error: { code, message: code, ...extra } }, headers);

/**
 * Fake backend: rotates refresh tokens, can expire access tokens, records calls.
 */
function fakeBackend() {
  const b = {
    calls: [],
    access: 'akdx_A1',
    refresh: 'akdy_R1',
    gen: 1,
    expired: false,
    refreshDelayMs: 20,
    handlers: {},
    async fetch(url, init) {
      const path = url.replace(`${BASE}/api/v1`, '');
      const headers = init.headers || {};
      const call = { path, method: init.method, auth: headers.Authorization || null, version: headers['X-Extension-Version'], body: init.body ? JSON.parse(init.body) : undefined };
      b.calls.push(call);
      if (b.handlers[path]) return b.handlers[path](call, init);
      if (path === '/extension/auth/login') {
        if (call.body.password !== 'pw') return err(401, 'invalid_credentials');
        return ok({ access_token: b.access, access_expires_at: new Date(Date.now() + 3600e3).toISOString(), refresh_token: b.refresh, device_id: 'dev-1', user: { name: 'U' } });
      }
      if (path === '/extension/auth/refresh') {
        await new Promise((r) => setTimeout(r, b.refreshDelayMs));
        if (call.body.refresh_token !== b.refresh) return err(401, 'invalid_token');
        b.gen += 1;
        b.access = `akdx_A${b.gen}`;
        b.refresh = `akdy_R${b.gen}`;
        b.expired = false;
        return ok({ access_token: b.access, access_expires_at: new Date(Date.now() + 3600e3).toISOString(), refresh_token: b.refresh });
      }
      if (path === '/extension/version') return ok({ latest: '1.0.0', min_supported: '1.0.0' });
      if (call.auth !== `Bearer ${b.access}` || b.expired) return err(401, 'token_expired');
      return ok({ path, gen: b.gen });
    },
  };
  return b;
}

function setup(opts = {}) {
  const be = fakeBackend();
  const local = createMemoryArea();
  const session = createMemoryArea();
  const store = new Store({ local, session });
  const events = [];
  const api = new ApiClient(BASE, store, (u, i) => be.fetch(u, i), { version: '1.2.3', onEvent: (e) => { events.push(e.type); }, ...opts });
  return { be, store, api, local, session, events };
}

test('login stores access token in session and refresh token in local; sends version header', async () => {
  const { api, be, local, session } = setup();
  const data = await api.login('a@b.co', 'pw', { installation_id: 'x' });
  assert.equal(data.device_id, 'dev-1');
  assert.equal(session.dump().accessToken, 'akdx_A1');
  assert.equal(local.dump().refreshToken, 'akdy_R1');
  assert.equal(local.dump().accessToken, undefined);
  assert.ok(!JSON.stringify(local.dump()).includes('pw'), 'password never stored');
  assert.equal(be.calls[0].version, '1.2.3');
  assert.equal(be.calls[0].auth, null);
});

test('invalid_credentials is a typed error and stores nothing', async () => {
  const { api, local, session } = setup();
  await assert.rejects(api.login('a@b.co', 'bad', {}), (e) => e instanceof ApiError && e.code === 'invalid_credentials' && e.status === 401);
  assert.deepEqual(local.dump(), {});
  assert.deepEqual(session.dump(), {});
});

test('bearer token and X-Extension-Version on authenticated calls', async () => {
  const { api, be } = setup();
  await api.login('a@b.co', 'pw', {});
  await api.status();
  const c = be.calls.at(-1);
  assert.equal(c.path, '/extension/status');
  assert.equal(c.auth, 'Bearer akdx_A1');
  assert.equal(c.version, '1.2.3');
});

test('token_expired → refresh (rotation) → retry once', async () => {
  const { api, be, local, session } = setup();
  await api.login('a@b.co', 'pw', {});
  be.expired = true;
  const r = await api.status();
  assert.equal(r.gen, 2);
  assert.deepEqual(be.calls.slice(1).map((c) => c.path), ['/extension/status', '/extension/auth/refresh', '/extension/status']);
  assert.equal(session.dump().accessToken, 'akdx_A2');
  assert.equal(local.dump().refreshToken, 'akdy_R2', 'rotated refresh token persisted');
});

test('concurrent token_expired calls share ONE refresh (single-flight)', async () => {
  const { api, be } = setup();
  await api.login('a@b.co', 'pw', {});
  be.expired = true;
  be.refreshDelayMs = 50;
  const results = await Promise.all([api.status(), api.listJobs(), api.getJob('u1'), api.status(), api.sendLogs([])]);
  assert.equal(be.calls.filter((c) => c.path === '/extension/auth/refresh').length, 1);
  assert.ok(results.every((r) => r.gen === 2));
  // the rotated refresh token was never presented again
  assert.equal(be.calls.filter((c) => c.path === '/extension/auth/refresh' && c.body.refresh_token === 'akdy_R1').length, 1);
});

test('missing access token (browser restart) refreshes proactively', async () => {
  const { api, be, session } = setup();
  await api.login('a@b.co', 'pw', {});
  await session.clear();
  const r = await api.status();
  assert.equal(r.gen, 2);
  assert.deepEqual(be.calls.slice(1).map((c) => c.path), ['/extension/auth/refresh', '/extension/status']);
});

test('near-expiry access token refreshes before the call', async () => {
  const { api, be, session } = setup();
  await api.login('a@b.co', 'pw', {});
  await session.set({ accessExpiresAt: new Date(Date.now() + 5000).toISOString() });
  await api.status();
  assert.deepEqual(be.calls.slice(1).map((c) => c.path), ['/extension/auth/refresh', '/extension/status']);
});

test('token_expired twice in a row ends the session (no infinite loop)', async () => {
  const { api, be, local, events } = setup();
  await api.login('a@b.co', 'pw', {});
  be.handlers['/extension/status'] = () => err(401, 'token_expired');
  await assert.rejects(api.status(), (e) => e.code === 'invalid_token');
  assert.equal(be.calls.filter((c) => c.path === '/extension/status').length, 2);
  assert.equal(local.dump().refreshToken, undefined);
  assert.deepEqual(events, ['session_ended']);
});

test('invalid_token clears tokens and raises session_ended', async () => {
  const { api, be, local, session, events } = setup();
  await api.login('a@b.co', 'pw', {});
  be.handlers['/extension/status'] = () => err(401, 'invalid_token');
  await assert.rejects(api.status(), (e) => e.code === 'invalid_token' && e.sessionEnded);
  assert.equal(local.dump().refreshToken, undefined);
  assert.equal(session.dump().accessToken, undefined);
  assert.deepEqual(events, ['session_ended']);
  await assert.rejects(api.status(), (e) => e.code === 'not_logged_in');
});

test('unknown 401 code on an authenticated call ends the session', async () => {
  const { api, be, local } = setup();
  await api.login('a@b.co', 'pw', {});
  be.handlers['/extension/status'] = () => err(401, 'unauthenticated');
  await assert.rejects(api.status(), (e) => e.code === 'invalid_token');
  assert.equal(local.dump().refreshToken, undefined);
});

test('refresh rejected with invalid_token (e.g. reuse detected) clears tokens', async () => {
  const { api, be, local } = setup();
  await api.login('a@b.co', 'pw', {});
  be.expired = true;
  be.refresh = 'akdy_other';
  await assert.rejects(api.status(), (e) => e.code === 'invalid_token');
  assert.equal(local.dump().refreshToken, undefined);
});

test('extension_revoked clears tokens and is typed', async () => {
  const { api, be, local, session, events } = setup();
  await api.login('a@b.co', 'pw', {});
  be.handlers['/extension/jobs'] = () => err(403, 'extension_revoked');
  await assert.rejects(api.listJobs(), (e) => e.code === 'extension_revoked' && e.status === 403);
  assert.equal(local.dump().refreshToken, undefined);
  assert.equal(session.dump().accessToken, undefined);
  assert.deepEqual(events, ['session_ended']);
});

test('forbidden does NOT clear tokens', async () => {
  const { api, be, local } = setup();
  await api.login('a@b.co', 'pw', {});
  be.handlers['/extension/jobs'] = () => err(403, 'forbidden');
  await assert.rejects(api.createJob({}), (e) => e.code === 'forbidden');
  assert.equal(local.dump().refreshToken, 'akdy_R1');
});

test('426 upgrade_required surfaces min/latest versions', async () => {
  const { api, be, events } = setup();
  await api.login('a@b.co', 'pw', {});
  be.handlers['/extension/status'] = () => err(426, 'upgrade_required', { min_version: '2.0.0', latest_version: '2.1.0' });
  await assert.rejects(api.status(), (e) => e.code === 'upgrade_required' && e.status === 426 && e.minVersion === '2.0.0' && e.latestVersion === '2.1.0');
  assert.deepEqual(events, ['upgrade_required']);
});

test('429 Retry-After blocks further calls until it passes', async () => {
  let now = 1_000_000;
  const { api, be } = setup({ now: () => now });
  await api.login('a@b.co', 'pw', {});
  be.handlers['/extension/status'] = () => err(429, 'rate_limited', {}, { 'Retry-After': '30' });
  await assert.rejects(api.status(), (e) => e.code === 'rate_limited' && e.retryAfter === 30 && e.retryable);
  const n = be.calls.length;
  await assert.rejects(api.status(), (e) => e.code === 'rate_limited' && e.retryAfter === 30);
  assert.equal(be.calls.length, n, 'no network call while blocked');
  now += 31_000;
  delete be.handlers['/extension/status'];
  assert.equal((await api.status()).gen, 1);
});

test('429 without JSON body and 503 maintenance', async () => {
  const { api, be } = setup();
  await api.login('a@b.co', 'pw', {});
  be.handlers['/extension/jobs'] = () => new Response('busy', { status: 503, headers: { 'Retry-After': '120' } });
  await assert.rejects(api.listJobs(), (e) => e.code === 'maintenance' && e.retryAfter === 120);
  be.handlers['/extension/version'] = () => err(503, 'maintenance');
  await assert.rejects(api.getVersionInfo(), (e) => e.code === 'maintenance');
});

test('duplicate_job and validation_failed carry details', async () => {
  const { api, be } = setup();
  await api.login('a@b.co', 'pw', {});
  be.handlers['/extension/jobs'] = () => err(409, 'duplicate_job', { job_uuid: 'j-1' });
  await assert.rejects(api.createJob({}), (e) => e.code === 'duplicate_job' && e.jobUuid === 'j-1');
  be.handlers['/extension/jobs'] = () => err(422, 'validation_failed', { fields: { keyword: 'required' } });
  await assert.rejects(api.createJob({}), (e) => e.code === 'validation_failed' && e.fields.keyword === 'required');
});

test('network failure → offline; tokens kept', async () => {
  const { api, store } = setup();
  await api.login('a@b.co', 'pw', {});
  api.fetch = async () => { throw new TypeError('Failed to fetch'); };
  await assert.rejects(api.status(), (e) => e.code === 'offline' && e.status === 0 && e.retryable);
  assert.equal((await store.getTokens()).refreshToken, 'akdy_R1');
});

test('offline during refresh keeps the refresh token', async () => {
  const { api, be, store } = setup();
  await api.login('a@b.co', 'pw', {});
  be.expired = true;
  be.handlers['/extension/auth/refresh'] = async () => { throw new TypeError('Failed to fetch'); };
  await assert.rejects(api.status(), (e) => e.code === 'offline');
  assert.equal((await store.getTokens()).refreshToken, 'akdy_R1');
});

test('timeout via AbortController', async () => {
  const { api } = setup({ timeoutMs: 30 });
  await api.login('a@b.co', 'pw', {});
  api.fetch = (u, init) => new Promise((_, reject) => init.signal.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError'))));
  await assert.rejects(api.status(), (e) => e.code === 'timeout');
});

test('non-JSON error page → http_error; error messages never contain tokens', async () => {
  const { api, be } = setup();
  await api.login('a@b.co', 'pw', {});
  be.handlers['/extension/status'] = () => new Response('<html>500</html>', { status: 500 });
  await assert.rejects(api.status(), (e) => e.code === 'http_error' && e.status === 500 && !/akd[xy]_/.test(JSON.stringify(e.toJSON())) && !/akd[xy]_/.test(e.message));
});

test('logout calls the endpoint and clears tokens even when offline', async () => {
  const { api, be, store } = setup();
  await api.login('a@b.co', 'pw', {});
  await api.logout();
  assert.equal(be.calls.at(-1).path, '/extension/auth/logout');
  assert.equal((await store.getTokens()).refreshToken, null);
  await api.login('a@b.co', 'pw', {});
  api.fetch = async () => { throw new TypeError('offline'); };
  await assert.rejects(api.logout(), (e) => e.code === 'offline');
  assert.deepEqual(await store.getTokens(), { accessToken: null, accessExpiresAt: null, refreshToken: null });
});

test('not logged in → not_logged_in without a network call', async () => {
  const { api, be } = setup();
  await assert.rejects(api.status(), (e) => e.code === 'not_logged_in');
  assert.equal(be.calls.length, 0);
});

test('endpoint paths and methods', async () => {
  const { api, be } = setup();
  await api.login('a@b.co', 'pw', {});
  await api.createJob({ keyword: 'x' });
  await api.jobAction('abc', 'pause');
  await api.jobAction('abc', 'resume');
  await api.jobAction('abc', 'cancel');
  await api.sendLogs(Array.from({ length: 60 }, () => ({ level: 'info', event: 'e', message: 'm' })));
  await api.getVersionInfo();
  const seen = be.calls.slice(1).map((c) => `${c.method} ${c.path}`);
  assert.deepEqual(seen, [
    'POST /extension/jobs', 'POST /extension/jobs/abc/pause', 'POST /extension/jobs/abc/resume', 'POST /extension/jobs/abc/cancel',
    'POST /extension/logs', 'GET /extension/version',
  ]);
  assert.equal(be.calls.find((c) => c.path === '/extension/logs').body.entries.length, 50, 'max 50 log entries');
  assert.equal(be.calls.at(-1).auth, null, '/extension/version is unauthenticated');
  assert.throws(() => api.jobAction('abc', 'delete'), (e) => e.code === 'validation_failed');
});

test('base URL getter is resolved per request', async () => {
  let base = 'http://127.0.0.1:8099/';
  const be = fakeBackend();
  const seen = [];
  const api = new ApiClient(async () => base, new Store({ local: createMemoryArea(), session: createMemoryArea() }), async (u, i) => { seen.push(u); return be.fetch(BASE + u.slice(u.indexOf('/api/v1')), i); });
  await api.getVersionInfo();
  base = 'https://example.org';
  await api.getVersionInfo();
  assert.deepEqual(seen, ['http://127.0.0.1:8099/api/v1/extension/version', 'https://example.org/api/v1/extension/version']);
});

test('parseRetryAfter', () => {
  assert.equal(parseRetryAfter('15'), 15);
  assert.equal(parseRetryAfter(null), null);
  assert.equal(parseRetryAfter('soon'), null);
  const now = Date.parse('2026-11-30T10:00:00Z');
  assert.equal(parseRetryAfter('Mon, 30 Nov 2026 10:01:00 GMT', now), 60);
  assert.equal(parseRetryAfter('Mon, 30 Nov 2026 09:00:00 GMT', now), 0);
});
