#!/usr/bin/env node
/**
 * Mock AK DataHub backend implementing docs/EXTENSION_API.md in plain Node http.
 * Used by the mock E2E run and handy for manual popup development:
 *
 *   node tests/e2e/mock-server.mjs --port 8099 --email demo@example.com --password secret123
 *
 * It never produces real data: every job is a Testing Mode job with data_type DEMO,
 * progressed by an in-process "worker" timer.
 */
import http from 'node:http';
import { randomBytes, randomUUID, createHash } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const MAPS_HOST_RE = /^(?:(?:www|maps)\.)?google\.(?:com|cat|[a-z]{2}|co\.[a-z]{2}|com\.[a-z]{2})$/;

/** @param {string} v */
const cmpVer = (a, b) => {
  const pa = String(a).split('.').map(Number);
  const pb = String(b).split('.').map(Number);
  for (let i = 0; i < 3; i += 1) if ((pa[i] || 0) !== (pb[i] || 0)) return (pa[i] || 0) > (pb[i] || 0) ? 1 : -1;
  return 0;
};
const sha = (s) => createHash('sha256').update(s).digest('hex');
const token = (prefix) => `${prefix}${randomBytes(24).toString('base64url')}`;

/**
 * @typedef {Object} MockOptions
 * @property {number} [port=0]
 * @property {string} [email]
 * @property {string} [password]
 * @property {number} [accessTtlSec=3600]
 * @property {number} [tickMs=300]          worker tick
 * @property {number} [recordsPerTick=5]
 * @property {boolean} [liveAvailable=false]
 * @property {string} [latest='1.0.0']
 * @property {string} [minSupported='1.0.0']
 */

/**
 * Starts the mock server.
 * @param {MockOptions} [opts]
 */
export async function startMockServer(opts = {}) {
  const cfg = {
    email: 'demo@example.com', password: 'Secret12345', accessTtlSec: 3600, tickMs: 300, recordsPerTick: 5,
    liveAvailable: false, latest: '1.0.0', minSupported: '1.0.0', releaseNotes: 'Initial release of the AK DataHub Chrome extension.',
    ...opts,
  };
  const user = { uuid: randomUUID(), name: 'Demo Admin', email: cfg.email, permissions: ['extraction.create', 'extraction.manage', 'data.view'] };
  const categories = [{ id: 1, name: 'Hotels' }, { id: 2, name: 'Restaurants' }, { id: 3, name: 'Hospitals' }, { id: 4, name: 'Schools' }];

  const state = {
    devices: new Map(), // installation_id → device
    sessions: new Map(), // id → {deviceId, accessHash, accessExp, refreshHash, revoked, rotated:Set}
    jobs: [],
    logs: [],
    requests: [],
    loginAttempts: [],
    maintenance: false,
    offline: false,
    nextJobId: 1,
  };

  let base = '';

  const sessionByAccess = (t) => [...state.sessions.values()].find((s) => s.accessHash === sha(t));
  const issue = (session) => {
    const access = token('akdx_');
    const refresh = token('akdy_');
    session.accessHash = sha(access);
    session.accessExp = Date.now() + cfg.accessTtlSec * 1000;
    if (session.refreshHash) session.rotated.add(session.refreshHash);
    session.refreshHash = sha(refresh);
    return { access_token: access, access_expires_at: new Date(session.accessExp).toISOString(), refresh_token: refresh };
  };
  const versionInfo = (installed) => ({
    installed, latest: cfg.latest, min_supported: cfg.minSupported,
    update_available: installed ? cmpVer(cfg.latest, installed) > 0 : false,
    release_notes: cfg.releaseNotes, download_url: `${base}/extension`,
  });
  const jobView = (j) => ({
    uuid: j.uuid, id: j.id, name: j.name, status: j.status, mode: j.mode, source_type: 'CHROME_EXTENSION',
    data_type: j.mode === 'live' ? 'LIVE' : 'DEMO', category: j.category, keyword: j.keyword, location: j.location,
    total: j.total, processed: j.processed, failed: j.failed, duplicates: j.duplicates,
    progress: j.total ? Math.round((j.processed / j.total) * 1000) / 10 : 0,
    created_at: j.created_at, completed_at: j.completed_at, url: `${base}/jobs/${j.uuid}`,
  });

  // "Server worker": advances queued/running jobs.
  const worker = setInterval(() => {
    for (const j of state.jobs) {
      if (j.status === 'queued') { j.status = 'running'; continue; }
      if (j.status !== 'running') continue;
      const n = Math.min(cfg.recordsPerTick, j.total - j.processed);
      j.processed += n;
      if (j.processed % 17 === 0 && j.processed > 0) j.failed += 1;
      if (j.processed % 11 === 0 && j.processed > 0) j.duplicates += 1;
      if (j.processed >= j.total) { j.status = 'completed'; j.completed_at = new Date().toISOString(); }
    }
  }, cfg.tickMs);

  const send = (res, status, body, headers = {}) => {
    res.writeHead(status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store', ...headers });
    res.end(JSON.stringify(body));
  };
  const ok = (res, data, status = 200) => send(res, status, { success: true, data });
  const fail = (res, status, code, message, extra = {}, headers = {}) => send(res, status, { success: false, error: { code, message, ...extra } }, headers);

  const readBody = (req) => new Promise((resolve) => {
    let raw = '';
    req.on('data', (c) => { raw += c; if (raw.length > 1e6) req.destroy(); });
    req.on('end', () => { try { resolve(raw ? JSON.parse(raw) : {}); } catch { resolve(null); } });
  });

  /** @returns {{session: Object, device: Object}|null} after sending an error */
  const authenticate = (req, res) => {
    const m = /^Bearer (\S+)$/.exec(req.headers.authorization || '');
    if (!m) { fail(res, 401, 'invalid_token', 'Missing token.'); return null; }
    const session = sessionByAccess(m[1]);
    if (!session || session.revoked) { fail(res, 401, 'invalid_token', 'Token is not valid.'); return null; }
    const device = [...state.devices.values()].find((d) => d.device_id === session.deviceId);
    if (device.status === 'revoked') { fail(res, 403, 'extension_revoked', 'This installation was revoked.'); return null; }
    if (session.accessExp <= Date.now()) { fail(res, 401, 'token_expired', 'Access token expired.'); return null; }
    device.last_seen = Date.now();
    return { session, device };
  };

  const server = http.createServer(async (req, res) => {
    if (state.offline) { req.socket.destroy(); return; } // simulate a network outage
    const url = new URL(req.url, 'http://x');
    const p = url.pathname;
    const ver = req.headers['x-extension-version'] || null;
    state.requests.push({ method: req.method, path: p, version: ver, auth: Boolean(req.headers.authorization), at: Date.now() });

    if (!p.startsWith('/api/v1/')) {
      res.writeHead(200, { 'Content-Type': 'text/html' });
      res.end(`<!doctype html><title>AK DataHub mock</title><h1>Mock page ${p.replace(/[<>&]/g, '')}</h1>`);
      return;
    }
    const route = p.slice('/api/v1'.length);
    if (state.maintenance) return fail(res, 503, 'maintenance', 'Updating.', {}, { 'Retry-After': '30' });
    if (route !== '/extension/version') {
      if (!ver) return fail(res, 400, 'validation_failed', 'X-Extension-Version header required.');
      if (cmpVer(ver, cfg.minSupported) < 0) {
        return fail(res, 426, 'upgrade_required', 'Please update the extension.', { min_version: cfg.minSupported, latest_version: cfg.latest });
      }
    }
    const body = req.method === 'POST' ? await readBody(req) : {};
    if (body === null) return fail(res, 400, 'validation_failed', 'Invalid JSON.');

    if (req.method === 'GET' && route === '/extension/version') {
      return ok(res, { latest: cfg.latest, min_supported: cfg.minSupported, release_notes: cfg.releaseNotes, download_url: `${base}/extension`, released_at: '2026-11-30T00:00:00Z' });
    }

    if (req.method === 'POST' && route === '/extension/auth/login') {
      const now = Date.now();
      state.loginAttempts = state.loginAttempts.filter((t) => now - t < 300000);
      if (state.loginAttempts.length >= 10) return fail(res, 429, 'rate_limited', 'Too many attempts.', {}, { 'Retry-After': '60' });
      state.loginAttempts.push(now);
      const d = body.device || {};
      if (!/^[0-9a-f-]{36}$/i.test(d.installation_id || '')) return fail(res, 422, 'validation_failed', 'Invalid device.', { fields: { 'device.installation_id': 'required' } });
      if (body.email !== cfg.email || body.password !== cfg.password) return fail(res, 401, 'invalid_credentials', 'Invalid email or password.');
      let device = state.devices.get(d.installation_id);
      if (!device) {
        device = { device_id: randomUUID(), installation_id: d.installation_id, status: 'active' };
        state.devices.set(d.installation_id, device);
      }
      if (device.status === 'revoked') return fail(res, 403, 'extension_revoked', 'This installation was revoked by an administrator.');
      Object.assign(device, { name: d.name, browser: d.browser, browser_version: d.browser_version, os: d.os, extension_version: d.extension_version });
      for (const s of state.sessions.values()) if (s.deviceId === device.device_id) s.revoked = true;
      const session = { id: randomUUID(), deviceId: device.device_id, rotated: new Set(), revoked: false };
      state.sessions.set(session.id, session);
      return ok(res, { ...issue(session), device_id: device.device_id, user, version: versionInfo(ver), server_time: Math.floor(now / 1000) });
    }

    if (req.method === 'POST' && route === '/extension/auth/refresh') {
      const h = sha(String(body.refresh_token || ''));
      const session = [...state.sessions.values()].find((s) => s.refreshHash === h);
      const reused = [...state.sessions.values()].find((s) => s.rotated.has(h));
      if (reused) {
        for (const s of state.sessions.values()) if (s.deviceId === reused.deviceId) s.revoked = true;
        state.reuseDetected = (state.reuseDetected || 0) + 1;
        return fail(res, 401, 'invalid_token', 'Refresh token reuse detected; sessions revoked.');
      }
      if (!session || session.revoked) return fail(res, 401, 'invalid_token', 'Refresh token is not valid.');
      const device = [...state.devices.values()].find((x) => x.device_id === session.deviceId);
      if (device.status === 'revoked') return fail(res, 403, 'extension_revoked', 'This installation was revoked.');
      state.refreshCount = (state.refreshCount || 0) + 1;
      return ok(res, issue(session));
    }

    const auth = authenticate(req, res);
    if (!auth) return undefined;
    const { session, device } = auth;

    if (req.method === 'POST' && route === '/extension/auth/logout') {
      session.revoked = true;
      return ok(res, { logged_out: true });
    }
    if (req.method === 'GET' && route === '/extension/status') {
      device.extension_version = ver;
      device.heartbeats = (device.heartbeats || 0) + 1;
      return ok(res, {
        user, device: { device_id: device.device_id, name: device.name, status: device.status }, version: versionInfo(ver),
        mode: cfg.liveAvailable ? 'live' : 'testing', live_available: cfg.liveAvailable, categories,
        server_time: Math.floor(Date.now() / 1000), dashboard_url: `${base}/dashboard`,
      });
    }
    if (req.method === 'POST' && route === '/extension/logs') {
      const entries = Array.isArray(body.entries) ? body.entries : [];
      if (entries.length > 50) return fail(res, 422, 'validation_failed', 'Max 50 entries.', { fields: { entries: 'max 50' } });
      for (const e of entries) state.logs.push({ ...e, device_id: device.device_id });
      return ok(res, { stored: entries.length });
    }
    if (req.method === 'POST' && route === '/extension/jobs') {
      const fields = {};
      const keyword = String(body.keyword || '').trim();
      if (keyword.length < 2) fields.keyword = 'Keyword is required.';
      const limit = Number(body.limit);
      if (!Number.isInteger(limit) || limit < 1 || limit > 1000) fields.limit = 'Limit must be 1-1000.';
      if (!['demo', 'live'].includes(body.mode)) fields.mode = 'Invalid mode.';
      if (body.context?.url) {
        try {
          const u = new URL(body.context.url);
          if (!MAPS_HOST_RE.test(u.hostname) || !(u.pathname.startsWith('/maps') || u.hostname.startsWith('maps.'))) fields['context.url'] = 'Must be a Google Maps URL.';
        } catch { fields['context.url'] = 'Invalid URL.'; }
      }
      if (body.category_id != null && !categories.some((c) => c.id === body.category_id)) fields.category_id = 'Unknown category.';
      if (Object.keys(fields).length) return fail(res, 422, 'validation_failed', 'Validation failed.', { fields });
      if (body.mode === 'live' && !cfg.liveAvailable) return fail(res, 422, 'provider_not_configured', 'Google Places API key not configured.');
      const category = categories.find((c) => c.id === body.category_id)?.name || null;
      const location = body.location ? String(body.location) : null;
      const dup = state.jobs.find((j) => ['queued', 'running', 'paused'].includes(j.status) && j.keyword === keyword && j.location === location && j.category === category && j.mode === body.mode && j.deviceId === device.device_id);
      if (dup) return fail(res, 409, 'duplicate_job', 'An identical job is already active.', { job_uuid: dup.uuid });
      const cap = (s) => s.replace(/\b\w/g, (c) => c.toUpperCase());
      const j = {
        uuid: randomUUID(), id: state.nextJobId++, name: `${cap(keyword)}${location ? ` in ${cap(location)}` : ''}`,
        status: 'queued', mode: body.mode, category, keyword, location, total: limit, processed: 0, failed: 0, duplicates: 0,
        created_at: new Date().toISOString(), completed_at: null, deviceId: device.device_id, request: body,
      };
      state.jobs.push(j);
      return ok(res, jobView(j), 201);
    }
    if (req.method === 'GET' && route === '/extension/jobs') {
      return ok(res, state.jobs.filter((j) => j.deviceId === device.device_id).slice(-20).reverse().map(jobView));
    }
    const jm = /^\/extension\/jobs\/([0-9a-f-]{36})(?:\/(pause|resume|cancel))?$/.exec(route);
    if (jm) {
      const j = state.jobs.find((x) => x.uuid === jm[1] && x.deviceId === device.device_id);
      if (!j) return fail(res, 404, 'not_found', 'Job not found.');
      if (req.method === 'GET' && !jm[2]) return ok(res, jobView(j));
      if (req.method === 'POST' && jm[2]) {
        const a = jm[2];
        if (a === 'pause' && ['queued', 'running'].includes(j.status)) j.status = 'paused';
        else if (a === 'resume' && j.status === 'paused') j.status = 'running';
        else if (a === 'cancel' && !['completed', 'failed', 'cancelled'].includes(j.status)) { j.status = 'cancelled'; j.completed_at = new Date().toISOString(); }
        else return fail(res, 409, 'invalid_state', `Cannot ${a} a ${j.status} job.`);
        return ok(res, jobView(j));
      }
    }
    return fail(res, 404, 'not_found', 'Unknown endpoint.');
  });

  await new Promise((resolve) => server.listen(cfg.port || 0, '127.0.0.1', resolve));
  base = `http://127.0.0.1:${server.address().port}`;

  return {
    url: base,
    cfg,
    state,
    /** Admin action: revoke an installation (all its sessions fail with extension_revoked). */
    revokeDevice(installationId) {
      const d = installationId ? state.devices.get(installationId) : [...state.devices.values()].at(-1);
      if (d) d.status = 'revoked';
      return d;
    },
    /** Expires every access token immediately (forces refresh). */
    expireAccessTokens() { for (const s of state.sessions.values()) s.accessExp = Date.now() - 1000; },
    jobs: () => state.jobs.map(jobView),
    close: () => new Promise((resolve) => { clearInterval(worker); server.closeAllConnections?.(); server.close(() => resolve()); }),
  };
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const args = Object.fromEntries(process.argv.slice(2).reduce((acc, a, i, arr) => (a.startsWith('--') ? [...acc, [a.slice(2), arr[i + 1]]] : acc), []));
  const s = await startMockServer({
    port: Number(args.port || 8099),
    email: args.email || 'demo@example.com',
    password: args.password || 'Secret12345',
    tickMs: Number(args.tick || 300),
  });
  console.log(`AK DataHub mock server on ${s.url} (login ${s.cfg.email} / ${s.cfg.password})`);
}
