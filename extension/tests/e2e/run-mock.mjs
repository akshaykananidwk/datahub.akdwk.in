#!/usr/bin/env node
/**
 * Full E2E against the in-process mock backend (no PHP needed).
 *
 *   NODE_PATH=$(npm root -g) node tests/e2e/run-mock.mjs [--evidence dir] [--headed]
 *
 * Besides the standard journey it covers flows that need admin control of the
 * backend: wrong password, access-token expiry + refresh rotation, log hygiene,
 * X-Extension-Version on every call, update required (426), revoked
 * installation, maintenance (503) and offline.
 */
import assert from 'node:assert/strict';
import path from 'node:path';
import { startMockServer } from './mock-server.mjs';
import {
  EXT_ROOT, buildTestExtension, launchExtension, runUserJourney, openPopup, login, logout, shot,
  waitConnection, detected, evidenceDir, badgeText, stubGoogleMaps, setServer,
} from './helpers.mjs';

const args = process.argv.slice(2);
const evIdx = args.indexOf('--evidence');
const evidence = await evidenceDir(evIdx >= 0 ? args[evIdx + 1] : process.env.EVIDENCE || path.join(EXT_ROOT, 'dist', 'e2e-evidence-mock'));
const headless = !args.includes('--headed');

const EMAIL = 'e2e.admin@example.com';
const PASSWORD = 'Mock-Pass-2026!';
const started = Date.now();
const step = (m) => console.log(`  ✓ ${m}`);

const mock = await startMockServer({ email: EMAIL, password: PASSWORD, tickMs: 250, recordsPerTick: 4 });
console.log(`mock backend ${mock.url}`);
const extDir = await buildTestExtension();
console.log(`test build ${path.relative(EXT_ROOT, extDir)}`);
const { ctx, extId } = await launchExtension({ extDir, headless });
/** Current service worker (Chrome may restart it). */
async function swHandle() {
  let [sw] = ctx.serviceWorkers();
  if (!sw) sw = await ctx.waitForEvent('serviceworker');
  return { sw };
}
console.log(`extension id ${extId}`);

let failed = false;
try {
  // --- wrong password first (mock only: real backends have lockout rules)
  {
    await stubGoogleMaps(ctx);
    await setServer(ctx, extId, mock.url, {});
    const p = await openPopup(ctx, extId, null);
    await p.fill('#login-email', EMAIL);
    await p.fill('#login-password', 'wrong-password');
    await p.click('#login-submit');
    await p.waitForSelector('#err-password:not(:empty)');
    assert.match(await p.textContent('#err-password'), /Incorrect email or password/);
    await shot(p, evidence, '00-login-invalid-credentials');
    await p.close();
    step('invalid_credentials shown on wrong password');
  }

  // --- standard journey (same function the real-backend run uses)
  const r = await runUserJourney({ ctx, extId, server: mock.url, email: EMAIL, password: PASSWORD, evidence, limit1: 24, limit2: 400, completeTimeout: 60000, log: step });

  // --- jobs the backend received carry only search context
  const j1 = mock.state.jobs.find((j) => j.uuid === r.job1);
  assert.deepEqual(Object.keys(j1.request).sort(), ['category_id', 'context', 'keyword', 'limit', 'location', 'mode'].sort());
  assert.equal(j1.request.mode, 'demo');
  assert.equal(j1.request.keyword, 'hotels');
  assert.equal(j1.request.location, 'dwarka');
  assert.equal(j1.request.category_id, 1);
  assert.deepEqual(j1.request.context, {
    url: 'https://www.google.com/maps/search/hotels+in+dwarka/@22.2442,68.9685,13z?entry=ttu',
    query: 'hotels in dwarka', latitude: 22.2442, longitude: 68.9685, zoom: 13,
  });
  step('job payload = search context only (keyword, location, category, maps URL, coordinates)');

  // --- headers / hygiene
  const api = mock.state.requests.filter((q) => q.path.startsWith('/api/v1/'));
  assert.ok(api.length > 5);
  assert.ok(api.every((q) => q.version === '1.0.0'), 'every request must send X-Extension-Version');
  step(`X-Extension-Version sent on all ${api.length} API requests`);

  // --- token expiry → refresh rotation → retry (popup keeps working)
  const p = await openPopup(ctx, extId, r.tabId, r.popup);
  await login(p, EMAIL, PASSWORD);
  const before = mock.state.refreshCount || 0;
  mock.expireAccessTokens();
  await openPopup(ctx, extId, r.tabId, p);
  await waitConnection(p, 'connected');
  assert.ok((mock.state.refreshCount || 0) > before, 'refresh endpoint must be used after expiry');
  assert.equal(mock.state.reuseDetected || 0, 0, 'a rotated refresh token must never be re-presented');
  const ctx2 = await detected(p);
  assert.equal(ctx2.keyword, 'hotels');
  step(`expired access token refreshed (single-flight: ${(mock.state.refreshCount || 0) - before} refresh call(s), no reuse)`);

  // --- logs uploaded, sanitised
  await openPopup(ctx, extId, r.tabId, p); // status flushes the queue
  await waitConnection(p, 'connected');
  await p.waitForTimeout(500);
  assert.ok(mock.state.logs.some((l) => l.event === 'popup_opened'), 'popup_opened log uploaded');
  assert.ok(mock.state.logs.some((l) => l.event === 'job_created'), 'job_created log uploaded');
  const blob = JSON.stringify(mock.state.logs);
  assert.ok(!/akd[xy]_/.test(blob), 'no tokens in logs');
  assert.ok(!blob.includes(EMAIL), 'no e-mail in logs');
  assert.ok(!blob.includes(PASSWORD), 'no password in logs');
  step(`${mock.state.logs.length} client log entries uploaded, no tokens/PII`);

  // --- storage hygiene: password never stored, access token only in session storage
  const stored = await p.evaluate(async () => ({ local: await chrome.storage.local.get(null), session: await chrome.storage.session.get(null) }));
  const localBlob = JSON.stringify(stored.local);
  assert.ok(!localBlob.includes(PASSWORD), 'password not stored');
  assert.ok(!/akdx_/.test(localBlob), 'access token not in storage.local');
  assert.match(stored.session.accessToken, /^akdx_/);
  assert.match(stored.local.refreshToken, /^akdy_/);
  assert.match(stored.local.installationId, /^[0-9a-f-]{36}$/);
  step('storage: access token in session, refresh token + installation id in local, no password');

  // --- dark mode screenshot
  await p.emulateMedia({ colorScheme: 'dark' });
  await shot(p, evidence, '12-popup-dark-mode');
  await p.emulateMedia({ colorScheme: 'light' });

  // --- duplicate job → existing job is shown
  const dupBefore = mock.state.jobs.length;
  await p.fill('#keyword', 'schools');
  await p.fill('#location', 'Rajkot');
  await p.fill('#limit', '500');
  await p.click('#start-btn');
  await p.waitForSelector('#job-card[data-status=queued], #job-card[data-status=running]');
  const dupUuid = await p.getAttribute('#job-card', 'data-uuid');
  await p.click('#start-btn');
  await p.waitForSelector('.toast >> text=identical job');
  assert.equal(mock.state.jobs.length, dupBefore + 1);
  assert.equal(await p.getAttribute('#job-card', 'data-uuid'), dupUuid);
  step('duplicate_job → popup tracks the existing job');
  assert.match(await badgeText(p), /^\d+%$/);
  step(`badge shows progress (${await badgeText(p)})`);

  // --- background alarm: heartbeat + active-job polling with the popup closed
  {
    await p.goto('about:blank');
    const hb = [...mock.state.devices.values()].at(-1).heartbeats;
    const polled = mock.state.requests.filter((q) => q.path === `/api/v1/extension/jobs/${dupUuid}`).length;
    const { sw } = await swHandle();
    await sw.evaluate(() => chrome.alarms.create('akdh-tick', { delayInMinutes: 0.02, periodInMinutes: 1 }));
    const t0 = Date.now();
    while (Date.now() - t0 < 15000 && [...mock.state.devices.values()].at(-1).heartbeats === hb) await new Promise((r) => setTimeout(r, 200));
    await new Promise((r) => setTimeout(r, 500));
    assert.ok([...mock.state.devices.values()].at(-1).heartbeats > hb, 'alarm sends a status heartbeat');
    assert.ok(mock.state.requests.filter((q) => q.path === `/api/v1/extension/jobs/${dupUuid}`).length > polled, 'alarm polls the active job');
    step('alarm tick: heartbeat (/extension/status) + active job polled while popup closed');

    // network outage → offline; recovery on the next alarm tick
    mock.state.offline = true;
    await openPopup(ctx, extId, r.tabId, p);
    await waitConnection(p, 'offline');
    assert.equal((await badgeText(p)).endsWith('%'), true);
    mock.state.offline = false;
    await p.goto('about:blank');
    await sw.evaluate(() => chrome.alarms.create('akdh-tick', { delayInMinutes: 0.02, periodInMinutes: 1 }));
    await new Promise((r) => setTimeout(r, 4000));
    const conn = await sw.evaluate(async () => (await chrome.storage.local.get('connection')).connection);
    assert.equal(conn, 'connected', 'connection recovered by the alarm');
    await openPopup(ctx, extId, r.tabId, p);
    await waitConnection(p, 'connected');
    step('network outage → Offline; alarm retry restores Connected');
  }

  // --- update required (426)
  mock.cfg.minSupported = '9.0.0';
  mock.cfg.latest = '9.1.0';
  await openPopup(ctx, extId, r.tabId, p);
  await waitConnection(p, 'update_required');
  assert.match(await p.textContent('#banner-text'), /no longer supported \(minimum 9\.0\.0\)/);
  assert.ok(await p.isDisabled('#start-btn'));
  await shot(p, evidence, '13-update-required');
  mock.cfg.minSupported = '1.0.0';
  mock.cfg.latest = '1.0.1';
  await openPopup(ctx, extId, r.tabId, p);
  await waitConnection(p, 'connected');
  assert.match(await p.textContent('#ver-state'), /Update 1\.0\.1 available/);
  await shot(p, evidence, '14-update-available');
  step('426 upgrade_required blocks the UI; update-available badge shown when latest > installed');

  // --- maintenance (503)
  mock.state.maintenance = true;
  await openPopup(ctx, extId, r.tabId, p);
  await waitConnection(p, 'maintenance');
  mock.state.maintenance = false;
  await p.evaluate(() => chrome.storage.local.set({ retryAt: null }));
  await p.click('#banner-retry');
  await waitConnection(p, 'connected');
  step('503 maintenance shown and recovered via Retry');

  // --- revoked installation
  mock.revokeDevice();
  await openPopup(ctx, extId, r.tabId, p);
  await waitConnection(p, 'revoked');
  await p.waitForSelector('#login-card:not(.hidden)');
  const after = await p.evaluate(async () => ({ local: await chrome.storage.local.get(null), session: await chrome.storage.session.get(null) }));
  assert.equal(after.local.refreshToken, undefined, 'refresh token cleared on revoke');
  assert.equal(after.session.accessToken, undefined, 'access token cleared on revoke');
  assert.equal(await badgeText(p), '!');
  await shot(p, evidence, '15-revoked');
  step('extension_revoked clears tokens and shows "Access revoked"');

  // --- offline (server down) with a fresh installation
  await p.evaluate(() => new Promise((res) => chrome.runtime.sendMessage({ type: 'clearLocalData' }, res)));
  await openPopup(ctx, extId, r.tabId, p);
  await p.waitForSelector('#login-card:not(.hidden)');
  // server URL was reset by clearLocalData → set the mock again, log in, then stop the mock
  await setServer(ctx, extId, mock.url, {});
  await openPopup(ctx, extId, r.tabId, p);
  await login(p, EMAIL, PASSWORD);
  await mock.close();
  await openPopup(ctx, extId, r.tabId, p);
  await waitConnection(p, 'offline');
  assert.match(await p.textContent('#banner-text'), /Offline/);
  await shot(p, evidence, '16-offline');
  step('offline detected (server stopped); retry scheduled by the alarm');

  await logout(p);
} catch (e) {
  failed = true;
  console.error('\nE2E FAILED:', e);
  for (const pg of ctx.pages()) {
    if (pg.url().startsWith('chrome-extension://')) await shot(pg, evidence, `zz-failure-${Date.now()}`).catch(() => {});
  }
} finally {
  await ctx.close();
  await mock.close().catch(() => {});
}
if (failed) process.exit(1);
console.log(`\nmock E2E passed in ${((Date.now() - started) / 1000).toFixed(1)}s — screenshots in ${evidence}`);
