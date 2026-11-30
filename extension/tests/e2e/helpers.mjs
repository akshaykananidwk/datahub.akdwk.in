/**
 * Playwright helpers for driving the AK DataHub extension (TEST build).
 * Exported so backend E2E suites can compose them and add DB assertions.
 *
 * Requires Playwright (globally installed is fine: NODE_PATH=$(npm root -g)).
 * No real Google request is ever made: https://www.google.com/maps/** is
 * fulfilled with a stub page and every other Google host is aborted.
 */
import { createRequire } from 'node:module';
import { mkdir, mkdtemp } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import assert from 'node:assert/strict';

const require = createRequire(import.meta.url);
export const EXT_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');

/** @returns {import('playwright')} */
export function playwright() {
  return require('playwright');
}

/**
 * Builds the TEST-ONLY variant and returns its directory.
 * @returns {Promise<string>}
 */
export async function buildTestExtension() {
  const { build } = await import(pathToFileURL(path.join(EXT_ROOT, 'build', 'build.mjs')).href); // file:// URL required on Windows
  const r = await build({ test: true, quiet: true });
  return r.dir;
}

/**
 * Launches Chromium with the unpacked extension.
 * @param {{extDir: string, userDataDir?: string, headless?: boolean}} o
 * @returns {Promise<{ctx: import('playwright').BrowserContext, extId: string, sw: import('playwright').Worker}>}
 */
export async function launchExtension({ extDir, userDataDir, headless = true }) {
  const { chromium } = playwright();
  const dir = userDataDir || (await mkdtemp(path.join(os.tmpdir(), 'akdh-ext-')));
  const ctx = await chromium.launchPersistentContext(dir, {
    headless,
    channel: 'chromium',
    viewport: { width: 400, height: 860 },
    args: [`--disable-extensions-except=${extDir}`, `--load-extension=${extDir}`, '--no-first-run', '--no-default-browser-check'],
  });
  let [sw] = ctx.serviceWorkers();
  if (!sw) sw = await ctx.waitForEvent('serviceworker', { timeout: 20000 });
  const extId = new URL(sw.url()).host;
  return { ctx, extId, sw };
}

/** Stub HTML served instead of Google Maps. Contains no business data. */
export const STUB_MAPS_HTML = '<!doctype html><html><head><title>Stub Maps (test)</title></head><body><h1>Stub Google Maps page for automated tests</h1></body></html>';

/**
 * Routes Google Maps to a local stub and blocks every other Google host.
 * @param {import('playwright').BrowserContext} ctx
 */
export async function stubGoogleMaps(ctx) {
  await ctx.route(/^https?:\/\/([a-z0-9-]+\.)*(google|gstatic|googleapis)\.[a-z.]+\//i, (route) => {
    const u = route.request().url();
    if (/^https:\/\/www\.google\.com\/maps(\/|\?|$)/.test(u)) {
      return route.fulfill({ status: 200, contentType: 'text/html', body: STUB_MAPS_HTML });
    }
    return route.abort();
  });
}

/**
 * Opens a (stubbed) Google Maps URL in a new tab and returns the page + tab id.
 * @param {import('playwright').BrowserContext} ctx
 * @param {string} extId
 * @param {string} mapsUrl
 */
export async function openMapsTab(ctx, extId, mapsUrl) {
  const page = await ctx.newPage();
  await page.goto(mapsUrl);
  const probe = await ctx.newPage();
  await probe.goto(`chrome-extension://${extId}/options.html`);
  const tabId = await probe.evaluate(async (u) => {
    const tabs = await chrome.tabs.query({});
    const t = tabs.find((x) => x.url === u);
    return t ? t.id : null;
  }, page.url());
  await probe.close();
  assert.ok(tabId, 'could not resolve the Maps tab id (test build needs https://www.google.com/maps/* host permission)');
  return { page, tabId };
}

/**
 * Sets the server URL in the options page.
 * @param {import('playwright').BrowserContext} ctx
 * @param {string} extId
 * @param {string} serverUrl
 * @param {{evidence?: string}} [o]
 */
export async function setServer(ctx, extId, serverUrl, o = {}) {
  const page = await ctx.newPage();
  await page.goto(`chrome-extension://${extId}/options.html`);
  await page.waitForSelector('#v-installed:not(:empty)');
  await shot(page, o.evidence, '01-options-default');
  await page.fill('#server-url', serverUrl);
  await page.fill('#device-name', 'E2E Chromium');
  await page.click('#save-btn');
  await page.waitForFunction(() => document.getElementById('save-status').textContent.startsWith('Saved'), null, { timeout: 15000 });
  assert.equal(await page.inputValue('#server-url'), serverUrl.replace(/\/+$/, ''));
  await shot(page, o.evidence, '02-options-saved');
  await page.close();
}

/**
 * Opens the popup for a tab (popup.html?tab=<id> test hook).
 * @param {import('playwright').BrowserContext} ctx
 * @param {string} extId
 * @param {number|null} tabId
 * @param {import('playwright').Page} [reuse]
 */
export async function openPopup(ctx, extId, tabId, reuse) {
  const page = reuse || (await ctx.newPage());
  await page.setViewportSize({ width: 380, height: 860 });
  await page.goto(`chrome-extension://${extId}/popup.html${tabId != null ? `?tab=${tabId}` : ''}`);
  await page.waitForSelector('#main[aria-busy=false]', { timeout: 20000 });
  return page;
}

/**
 * Screenshot into the evidence dir (no-op without one).
 * @param {import('playwright').Page} page
 * @param {string|undefined} evidence
 * @param {string} name
 */
export async function shot(page, evidence, name) {
  if (!evidence) return null;
  await mkdir(evidence, { recursive: true });
  const file = path.join(evidence, `${name}.png`);
  await page.waitForTimeout(500); // let the progress-bar transition settle
  await page.screenshot({ path: file, fullPage: true });
  return file;
}

/** Reads the connection pill state. @param {import('playwright').Page} popup */
export async function connection(popup) {
  return popup.getAttribute('#conn-pill', 'data-state');
}

/** Waits for the connection pill to reach a state. */
export async function waitConnection(popup, stateName, timeout = 20000) {
  await popup.waitForSelector(`#conn-pill[data-state="${stateName}"]`, { timeout });
}

/**
 * Signs in through the popup form.
 * @param {import('playwright').Page} popup
 * @param {string} email
 * @param {string} password
 */
export async function login(popup, email, password) {
  await popup.waitForSelector('#login-card:not(.hidden)');
  await popup.fill('#login-email', email);
  await popup.fill('#login-password', password);
  await popup.click('#login-submit');
  await popup.waitForSelector('#user-card:not(.hidden)', { timeout: 20000 });
  assert.equal(await popup.inputValue('#login-password').catch(() => ''), '', 'password field must be cleared');
}

/** Logs out through the popup. @param {import('playwright').Page} popup */
export async function logout(popup) {
  await popup.click('#logout-btn');
  await popup.waitForSelector('#login-card:not(.hidden)', { timeout: 15000 });
}

/**
 * Reads the detected search context shown in the popup.
 * @param {import('playwright').Page} popup
 */
export async function detected(popup) {
  await popup.waitForFunction(() => document.getElementById('page-host').textContent !== '–', null, { timeout: 15000 });
  return {
    keyword: await popup.inputValue('#keyword'),
    location: await popup.inputValue('#location'),
    query: await popup.textContent('#ctx-query'),
    coords: await popup.textContent('#ctx-coords'),
    host: await popup.textContent('#page-host'),
    label: await popup.textContent('#page-title'),
  };
}

/**
 * Selects a category by visible name (falls back to the first real option).
 * @returns {Promise<string>} chosen option label
 */
export async function pickCategory(popup, name) {
  const options = await popup.$$eval('#category option', (os) => os.map((o) => ({ v: o.value, t: o.textContent })));
  const opt = options.find((o) => o.t.toLowerCase() === String(name).toLowerCase()) || options.find((o) => o.v !== '');
  assert.ok(opt, 'no categories from /extension/status');
  await popup.selectOption('#category', opt.v);
  return opt.t;
}

/**
 * Fills the form and starts a Testing Mode (DEMO) extraction.
 * @returns {Promise<string>} job uuid
 */
export async function startDemoJob(popup, { keyword, location, category, limit = 20 } = {}) {
  const prev = await popup.getAttribute('#job-card', 'data-uuid');
  if (keyword !== undefined) await popup.fill('#keyword', keyword);
  if (location !== undefined) await popup.fill('#location', location);
  if (category) await pickCategory(popup, category);
  await popup.check('#mode-demo');
  await popup.fill('#limit', String(limit));
  await popup.click('#start-btn');
  await popup.waitForFunction((p) => {
    const c = document.getElementById('job-card');
    return !c.classList.contains('hidden') && c.dataset.uuid && c.dataset.uuid !== p;
  }, prev, { timeout: 20000 });
  const badge = (await popup.textContent('#data-type-badge')).trim();
  assert.equal(badge, 'DEMO', `Testing Mode job must be labelled DEMO (got ${badge})`);
  return popup.getAttribute('#job-card', 'data-uuid');
}

/** @returns {Promise<{status: string, pct: number, text: string}>} */
export async function jobState(popup) {
  const text = (await popup.textContent('#job-progress-text')).trim();
  return { status: await popup.getAttribute('#job-card', 'data-status'), pct: parseInt(text, 10), text };
}

/** Waits until the active job reaches one of the statuses. */
export async function waitJobStatus(popup, statuses, timeout = 60000) {
  const list = Array.isArray(statuses) ? statuses : [statuses];
  await popup.waitForFunction((l) => l.includes(document.getElementById('job-card').dataset.status), list, { timeout, polling: 250 });
  return jobState(popup);
}

/** Waits for 100% / completed. */
export async function waitJobComplete(popup, timeout = 180000) {
  const s = await waitJobStatus(popup, ['completed', 'failed', 'cancelled'], timeout);
  assert.equal(s.status, 'completed', `job ended as ${s.status}`);
  assert.equal(s.text, '100%');
  return s;
}

/** Clicks Pause/Resume/Stop (Stop needs a confirming second click). */
export async function jobButton(popup, which) {
  const id = { pause: '#btn-pause', resume: '#btn-resume', stop: '#btn-stop' }[which];
  await popup.waitForSelector(`${id}:not(.hidden):not([disabled])`, { timeout: 15000 });
  await popup.click(id);
  if (which === 'stop') {
    await popup.waitForSelector('#btn-stop.confirm');
    await popup.click('#btn-stop');
  }
}

/** Reads the toolbar badge text via the action API from an extension page. */
export async function badgeText(popup) {
  return popup.evaluate(() => chrome.action.getBadgeText({}));
}

/**
 * The standard user journey. Returns ids for further (DB) assertions.
 * @param {Object} o
 * @param {import('playwright').BrowserContext} o.ctx
 * @param {string} o.extId
 * @param {string} o.server
 * @param {string} o.email
 * @param {string} o.password
 * @param {string} [o.evidence]
 * @param {number} [o.limit1=20]
 * @param {number} [o.limit2=400]
 * @param {number} [o.completeTimeout=180000]
 * @param {(name: string, data: Object) => Promise<void>} [o.hook] called after key steps (e.g. DB checks)
 * @param {(m: string) => void} [o.log]
 */
export async function runUserJourney(o) {
  const log = o.log || ((m) => console.log(`  • ${m}`));
  const hook = o.hook || (async () => {});
  const { ctx, extId, evidence } = o;

  await stubGoogleMaps(ctx);
  await setServer(ctx, extId, o.server, { evidence });
  log(`server set to ${o.server}`);

  const mapsUrl = 'https://www.google.com/maps/search/hotels+in+dwarka/@22.2442,68.9685,13z?entry=ttu';
  const { page: mapsPage, tabId } = await openMapsTab(ctx, extId, mapsUrl);
  log(`stub Maps tab ${tabId}`);

  const popup = await openPopup(ctx, extId, tabId);
  await popup.waitForSelector('#login-card:not(.hidden)');
  await shot(popup, evidence, '03-popup-signed-out');

  await login(popup, o.email, o.password);
  await waitConnection(popup, 'connected');
  log('logged in, connected');

  const ctxInfo = await detected(popup);
  assert.equal(ctxInfo.keyword, 'hotels');
  assert.equal(ctxInfo.location.toLowerCase(), 'dwarka');
  assert.equal(ctxInfo.host, 'www.google.com');
  assert.equal(ctxInfo.label, 'Google Maps search');
  assert.match(ctxInfo.coords, /^22\.24420, 68\.96850 · zoom 13$/);
  log(`detected keyword="${ctxInfo.keyword}" location="${ctxInfo.location}" coords=${ctxInfo.coords}`);
  const category = await pickCategory(popup, 'Hotels');
  log(`category ${category}`);
  await shot(popup, evidence, '04-popup-signed-in-context');

  const job1 = await startDemoJob(popup, { limit: o.limit1 ?? 20 });
  log(`job 1 ${job1} created (DEMO)`);
  await shot(popup, evidence, '05-job1-started');
  await hook('job1_created', { uuid: job1 });
  const done = await waitJobComplete(popup, o.completeTimeout ?? 180000);
  log(`job 1 reached ${done.text} (${done.status})`);
  assert.equal(await badgeText(popup), '100%');
  await shot(popup, evidence, '06-job1-completed');
  await hook('job1_completed', { uuid: job1 });

  // broad search (every "shop" category across Gujarat, hundreds of DEMO records) so the job is still running when Stop is pressed
  const job2 = await startDemoJob(popup, { keyword: 'shop', location: 'Gujarat', category: 'Any category', limit: o.limit2 ?? 400 });
  log(`job 2 ${job2} created`);
  await jobButton(popup, 'pause');
  let s = await waitJobStatus(popup, 'paused', 30000);
  log(`job 2 paused at ${s.text}`);
  await shot(popup, evidence, '07-job2-paused');
  await hook('job2_paused', { uuid: job2 });
  await jobButton(popup, 'resume');
  s = await waitJobStatus(popup, ['running', 'queued', 'pending'], 30000);
  log(`job 2 resumed (${s.status})`);
  await shot(popup, evidence, '08-job2-resumed');
  await jobButton(popup, 'stop');
  s = await waitJobStatus(popup, 'cancelled', 30000);
  log(`job 2 stopped at ${s.text}`);
  await shot(popup, evidence, '09-job2-stopped');
  await hook('job2_cancelled', { uuid: job2 });

  await popup.click('#recent-refresh');
  await popup.waitForFunction(() => document.querySelectorAll('#recent-list li').length >= 2, null, { timeout: 15000 });
  const recent = await popup.$$eval('#recent-list li button', (bs) => bs.map((b) => b.dataset.uuid));
  assert.ok(recent.includes(job1) && recent.includes(job2), 'recent jobs list must contain both jobs');
  await shot(popup, evidence, '10-recent-jobs');

  await logout(popup);
  await shot(popup, evidence, '11-logged-out');
  log('logged out');
  return { popup, mapsPage, tabId, job1, job2 };
}

/** Ensures a directory exists and returns it (or undefined). */
export async function evidenceDir(dir) {
  if (!dir) return undefined;
  await mkdir(dir, { recursive: true });
  return path.resolve(dir);
}
