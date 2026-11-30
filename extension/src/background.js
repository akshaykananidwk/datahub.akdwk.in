/**
 * AK DataHub service worker.
 *
 * Responsibilities
 * - message router for the popup and options pages
 * - all network traffic to the AK DataHub server (ApiClient)
 * - 1-minute alarm: status/heartbeat, active-job polling, log upload
 * - toolbar badge with the active job's progress
 *
 * All state lives in chrome.storage so the worker can be stopped and
 * restarted by Chrome at any time.
 *
 * COMPLIANCE: the only thing read from a tab is its URL, and only for the tab
 * the user opened the popup on (activeTab). No content scripts, no page DOM,
 * no request interception. Only search context is sent to the server.
 */

import { ApiClient, ApiError } from './lib/api.js';
import { chromeStore, LOCAL_KEYS, DEFAULT_SERVER_URL, normalizeServerUrl, originPattern } from './lib/storage.js';
import { parseMapsUrl, sanitizeMapsUrl, describePage } from './lib/maps.js';
import { badgeFor, isTerminal, sanitizeLogEntry } from './lib/jobs.js';
import { isUpdateAvailable } from './lib/version.js';

const VERSION = chrome.runtime.getManifest().version;
const ALARM = 'akdh-tick';
const LOG_QUEUE_MAX = 200;
const MAX_LIMIT = 1000;

const store = chromeStore();

const api = new ApiClient(() => store.getServerUrl(), store, (...a) => fetch(...a), {
  version: VERSION,
  onEvent: (ev) => onApiEvent(ev).catch(() => {}),
});

// ------------------------------------------------------------------ helpers

/**
 * Reacts to session/version events raised by the API client.
 * @param {{type: string, error?: ApiError}} ev
 */
async function onApiEvent(ev) {
  if (ev.type === 'session_ended') {
    const revoked = ev.error?.code === 'extension_revoked';
    await store.clearAccount();
    await setConnection(revoked ? 'revoked' : 'logged_out');
    await updateBadge();
  } else if (ev.type === 'upgrade_required') {
    const e = ev.error;
    const prev = (await store.getLocal(LOCAL_KEYS.version)) || {};
    await store.setLocal({
      [LOCAL_KEYS.version]: {
        ...prev,
        installed: VERSION,
        min_supported: e?.minVersion || prev.min_supported || null,
        latest: e?.latestVersion || prev.latest || null,
        update_available: true,
      },
    });
    await setConnection('update_required');
    await updateBadge();
  }
}

/** @param {string} state */
async function setConnection(state) {
  await store.setLocal({ [LOCAL_KEYS.connection]: state });
}

/**
 * Maps an error onto the connection state and returns it serialisable.
 * @param {unknown} e
 * @returns {Promise<Object>}
 */
async function noteError(e) {
  if (!(e instanceof ApiError)) {
    return { code: 'internal', message: e instanceof Error ? e.message : 'Unexpected error.' };
  }
  if (e.code === 'offline' || e.code === 'timeout') {
    await setConnection('offline');
  } else if (e.code === 'maintenance') {
    await setConnection('maintenance');
  } else if (e.code === 'upgrade_required') {
    await setConnection('update_required');
  }
  if (e.retryAfter) await store.setLocal({ [LOCAL_KEYS.retryAt]: Date.now() + e.retryAfter * 1000 });
  return e.toJSON();
}

/** @returns {Promise<boolean>} */
async function isLoggedIn() {
  const t = await store.getTokens();
  return Boolean(t.refreshToken || t.accessToken);
}

/**
 * Collects the device description sent at login.
 * @returns {Promise<Object>}
 */
async function deviceInfo() {
  const ua = self.navigator?.userAgent || '';
  let browser = 'Chrome';
  let browserVersion = (/Chrome\/([\d.]+)/.exec(ua) || [])[1] || '';
  let os = 'Unknown';
  try {
    const p = await chrome.runtime.getPlatformInfo();
    os = { win: 'Windows', mac: 'macOS', linux: 'Linux', cros: 'ChromeOS', android: 'Android', openbsd: 'OpenBSD', fuchsia: 'Fuchsia' }[p.os] || p.os;
  } catch { /* keep Unknown */ }
  try {
    const uad = self.navigator?.userAgentData;
    if (uad) {
      const hi = await uad.getHighEntropyValues(['platformVersion', 'fullVersionList']);
      const brand = (hi.fullVersionList || uad.brands || []).find((b) => !/Not.?A.?Brand|Chromium/i.test(b.brand));
      if (brand) {
        browser = brand.brand.replace(/^Google /, '');
        browserVersion = brand.version || browserVersion;
      }
      if (os === 'Windows' && hi.platformVersion) os = Number(hi.platformVersion.split('.')[0]) >= 13 ? 'Windows 11' : 'Windows 10';
    }
  } catch { /* optional */ }
  const name = (await store.getLocal(LOCAL_KEYS.deviceName)) || `${browser} on ${os}`;
  return {
    installation_id: await store.getInstallationId(),
    name: String(name).slice(0, 100),
    browser,
    browser_version: browserVersion,
    os,
    extension_version: VERSION,
  };
}

/**
 * Website links derived from the server URL / status.
 * @param {string} serverUrl
 * @param {Object|null} status
 * @param {Object|null} version
 */
function links(serverUrl, status, version) {
  return {
    dashboard: status?.dashboard_url || `${serverUrl}/dashboard`,
    data: `${serverUrl}/data`,
    jobs: `${serverUrl}/jobs`,
    download: version?.download_url || `${serverUrl}/extension`,
  };
}

/**
 * Full popup/options view state from storage.
 * @returns {Promise<Object>}
 */
async function getState() {
  const l = await store.local.get(null);
  const serverUrl = await store.getServerUrl();
  const loggedIn = await isLoggedIn();
  const version = { installed: VERSION, ...(l[LOCAL_KEYS.version] || {}) };
  version.installed = VERSION;
  version.update_available = Boolean(version.update_available) || isUpdateAvailable(VERSION, version.latest);
  let connection = l[LOCAL_KEYS.connection] || (loggedIn ? 'unknown' : 'logged_out');
  if (!loggedIn && !['revoked', 'update_required', 'offline', 'maintenance'].includes(connection)) connection = 'logged_out';
  const status = l[LOCAL_KEYS.status] || null;
  return {
    installedVersion: VERSION,
    serverUrl,
    isDefaultServer: serverUrl === DEFAULT_SERVER_URL,
    deviceName: l[LOCAL_KEYS.deviceName] || '',
    installationId: l[LOCAL_KEYS.installationId] || null,
    loggedIn,
    connection,
    user: loggedIn ? l[LOCAL_KEYS.user] || null : null,
    status: loggedIn ? status : null,
    version,
    activeJob: loggedIn ? l[LOCAL_KEYS.activeJob] || null : null,
    recentJobs: loggedIn ? l[LOCAL_KEYS.recentJobs] || [] : [],
    lastSync: l[LOCAL_KEYS.lastSync] || null,
    retryAt: l[LOCAL_KEYS.retryAt] || null,
    links: links(serverUrl, status, version),
  };
}

/** Applies the badge for the current active job / connection. */
async function updateBadge() {
  const l = await store.local.get([LOCAL_KEYS.activeJob, LOCAL_KEYS.connection]);
  const loggedIn = await isLoggedIn();
  const b = badgeFor(loggedIn ? l[LOCAL_KEYS.activeJob] || null : null, l[LOCAL_KEYS.connection] || 'logged_out');
  try {
    await chrome.action.setBadgeText({ text: b.text });
    await chrome.action.setBadgeBackgroundColor({ color: b.color });
    if (chrome.action.setBadgeTextColor) await chrome.action.setBadgeTextColor({ color: '#ffffff' });
    await chrome.action.setTitle({ title: b.title });
  } catch { /* action API unavailable (tests) */ }
}

/**
 * Adds a sanitised entry to the log queue (uploaded by the alarm).
 * @param {'info'|'warning'|'error'} level
 * @param {string} event
 * @param {string} [message]
 */
async function queueLog(level, event, message = '') {
  const q = (await store.getLocal(LOCAL_KEYS.logQueue)) || [];
  q.push({ ...sanitizeLogEntry({ level, event, message }), at: new Date().toISOString() });
  await store.setLocal({ [LOCAL_KEYS.logQueue]: q.slice(-LOG_QUEUE_MAX) });
}

/** Uploads queued log entries in batches of 50. Failures keep the queue. */
async function flushLogs() {
  if (!(await isLoggedIn())) return;
  for (let i = 0; i < 4; i += 1) {
    const q = (await store.getLocal(LOCAL_KEYS.logQueue)) || [];
    if (q.length === 0) return;
    const batch = q.slice(0, 50);
    try {
      await api.sendLogs(batch.map(({ level, event, message }) => ({ level, event, message })));
    } catch {
      return;
    }
    const rest = ((await store.getLocal(LOCAL_KEYS.logQueue)) || []).slice(batch.length);
    await store.setLocal({ [LOCAL_KEYS.logQueue]: rest });
  }
}

/**
 * Normalises a job list response (array or {jobs: [...]}).
 * @param {any} data
 * @returns {Object[]}
 */
function jobList(data) {
  if (Array.isArray(data)) return data;
  if (data && Array.isArray(data.jobs)) return data.jobs;
  if (data && Array.isArray(data.items)) return data.items;
  return [];
}

/**
 * Stores a job as the active job and refreshes it in the recent list.
 * @param {Object} job
 */
async function rememberJob(job) {
  if (!job || !job.uuid) return;
  const recent = (await store.getLocal(LOCAL_KEYS.recentJobs)) || [];
  const idx = recent.findIndex((j) => j.uuid === job.uuid);
  if (idx >= 0) recent[idx] = job; else recent.unshift(job);
  await store.setLocal({
    [LOCAL_KEYS.activeJob]: job,
    [LOCAL_KEYS.recentJobs]: recent.slice(0, 20),
    [LOCAL_KEYS.lastSync]: Date.now(),
  });
  await updateBadge();
}

// ---------------------------------------------------------- server actions

/** GET /extension/status → cache. */
async function refreshStatus() {
  const data = await api.status();
  const { user, version, ...status } = data || {};
  const items = {
    [LOCAL_KEYS.status]: status,
    [LOCAL_KEYS.lastSync]: Date.now(),
    [LOCAL_KEYS.connection]: 'connected',
    [LOCAL_KEYS.retryAt]: null,
  };
  if (user) items[LOCAL_KEYS.user] = user;
  if (version) items[LOCAL_KEYS.version] = version;
  if (data?.device?.device_id) items[LOCAL_KEYS.deviceId] = data.device.device_id;
  await store.setLocal(items);
  return data;
}

/** GET /extension/version (no auth) — used while signed out. */
async function refreshVersion() {
  const v = await api.getVersionInfo();
  const prev = (await store.getLocal(LOCAL_KEYS.version)) || {};
  await store.setLocal({
    [LOCAL_KEYS.version]: {
      ...prev,
      installed: VERSION,
      latest: v?.latest ?? prev.latest ?? null,
      min_supported: v?.min_supported ?? prev.min_supported ?? null,
      release_notes: v?.release_notes ?? prev.release_notes ?? null,
      download_url: v?.download_url ?? prev.download_url ?? null,
      released_at: v?.released_at ?? null,
      update_available: isUpdateAvailable(VERSION, v?.latest),
    },
  });
}

/** GET /extension/jobs → cache; syncs the active job if it is listed. */
async function refreshJobs() {
  const jobs = jobList(await api.listJobs()).slice(0, 20);
  const active = await store.getLocal(LOCAL_KEYS.activeJob);
  const items = { [LOCAL_KEYS.recentJobs]: jobs, [LOCAL_KEYS.lastSync]: Date.now() };
  if (active) {
    const fresh = jobs.find((j) => j.uuid === active.uuid);
    if (fresh) items[LOCAL_KEYS.activeJob] = fresh;
  } else {
    const running = jobs.find((j) => !isTerminal(j.status));
    if (running) items[LOCAL_KEYS.activeJob] = running;
  }
  await store.setLocal(items);
  await updateBadge();
  return jobs;
}

/** Periodic work. Never throws. */
async function tick() {
  try {
    const retryAt = await store.getLocal(LOCAL_KEYS.retryAt);
    if (retryAt && retryAt > Date.now()) return;
    if (!(await isLoggedIn())) {
      try { await refreshVersion(); } catch { /* best effort */ }
      await updateBadge();
      return;
    }
    const wasOffline = (await store.getLocal(LOCAL_KEYS.connection)) === 'offline';
    await refreshStatus();
    if (wasOffline) await queueLog('info', 'connection_restored', 'Connection to server restored');
    const active = await store.getLocal(LOCAL_KEYS.activeJob);
    if (active && !isTerminal(active.status)) {
      await rememberJob(await api.getJob(active.uuid));
    }
    await flushLogs();
  } catch (e) {
    const err = await noteError(e);
    if (err.code === 'offline' || err.code === 'timeout') await queueLog('warning', 'offline', 'Server unreachable; will retry');
  } finally {
    await updateBadge();
  }
}

/**
 * Builds the search context for a tab from its URL only.
 * Returns no URL to the caller for non-Maps pages.
 * @param {number} tabId
 */
async function contextForTab(tabId) {
  let url;
  try {
    const tab = await chrome.tabs.get(Number(tabId));
    url = tab?.url || tab?.pendingUrl;
  } catch {
    return { available: false, reason: 'no_tab', host: null, label: 'No active tab', isMaps: false };
  }
  if (!url) return { available: false, reason: 'no_access', host: null, label: 'Page not available', isMaps: false };
  const page = describePage(url);
  const maps = parseMapsUrl(url);
  return { available: true, host: page.host, label: page.label, ...maps };
}

/**
 * Validates popup input and creates a job on the server.
 * @param {Object} msg
 */
async function createJob(msg) {
  const keyword = String(msg.keyword || '').replace(/\s+/g, ' ').trim();
  const location = String(msg.location || '').replace(/\s+/g, ' ').trim();
  const fields = {};
  if (keyword.length < 2 || keyword.length > 120) fields.keyword = 'Enter a keyword (2–120 characters).';
  if (location.length > 160) fields.location = 'Location is too long.';
  const limit = Number(msg.limit);
  if (!Number.isInteger(limit) || limit < 1 || limit > MAX_LIMIT) fields.limit = `Record limit must be 1–${MAX_LIMIT}.`;
  const status = (await store.getLocal(LOCAL_KEYS.status)) || {};
  const mode = msg.mode === 'live' ? 'live' : 'demo';
  if (mode === 'live' && !status.live_available) fields.mode = 'Live Mode is not available on this server.';
  if (Object.keys(fields).length) throw new ApiError('validation_failed', 'Please check the highlighted fields.', { status: 0, fields });

  const payload = { mode, keyword, limit };
  const categoryId = Number(msg.categoryId);
  if (Number.isInteger(categoryId) && categoryId > 0) payload.category_id = categoryId;
  // Free text: the server maps it onto its city/district/state filters.
  if (location) payload.location = location;
  if (msg.tabId != null) {
    try {
      const tab = await chrome.tabs.get(Number(msg.tabId));
      const url = tab?.url ? sanitizeMapsUrl(tab.url) : null;
      if (url) {
        const m = parseMapsUrl(url);
        payload.context = { url, query: m.query, latitude: m.latitude, longitude: m.longitude, zoom: m.zoom };
      }
    } catch { /* tab gone: create the job without Maps context */ }
  }

  try {
    const job = await api.createJob(payload);
    await rememberJob(job);
    await queueLog('info', 'job_created', `Job created (${mode})`);
    return { job, duplicate: false };
  } catch (e) {
    if (e instanceof ApiError && e.code === 'duplicate_job' && e.jobUuid) {
      const job = await api.getJob(e.jobUuid);
      await rememberJob(job);
      return { job, duplicate: true };
    }
    throw e;
  }
}

/**
 * Completes login and primes caches.
 * @param {{email: string, password: string}} msg
 */
async function login(msg) {
  const email = String(msg.email || '').trim();
  const password = String(msg.password || '');
  const fields = {};
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) fields.email = 'Enter a valid e-mail address.';
  if (!password) fields.password = 'Enter your password.';
  if (Object.keys(fields).length) throw new ApiError('validation_failed', 'Please check the highlighted fields.', { status: 0, fields });

  await store.clearAccount();
  const data = await api.login(email, password, await deviceInfo());
  await store.setLocal({
    [LOCAL_KEYS.user]: data.user || null,
    [LOCAL_KEYS.deviceId]: data.device_id || null,
    [LOCAL_KEYS.version]: data.version || null,
    [LOCAL_KEYS.connection]: 'connected',
    [LOCAL_KEYS.lastSync]: Date.now(),
  });
  await queueLog('info', 'login_success', 'Signed in');
  try { await refreshStatus(); } catch (e) { await noteError(e); }
  try { await refreshJobs(); } catch { /* optional */ }
  await updateBadge();
}

/** Logs out on the server (best effort) and clears local session data. */
async function logout() {
  try { await flushLogs(); } catch { /* ignore */ }
  try { await api.logout(); } catch { /* local logout regardless */ }
  await store.clearAccount();
  await setConnection('logged_out');
  await updateBadge();
}

/**
 * Saves options. Changing the server signs out (tokens belong to a server).
 * @param {{serverUrl?: string, deviceName?: string}} msg
 */
async function saveSettings(msg) {
  const items = {};
  if (msg.deviceName !== undefined) {
    const name = String(msg.deviceName).replace(/\s+/g, ' ').trim().slice(0, 100);
    items[LOCAL_KEYS.deviceName] = name;
  }
  let serverChanged = false;
  if (msg.serverUrl !== undefined) {
    const url = normalizeServerUrl(msg.serverUrl || DEFAULT_SERVER_URL);
    if (!url) throw new ApiError('validation_failed', 'Use an https:// URL (http:// is allowed only for localhost / 127.0.0.1).', { status: 0, fields: { serverUrl: 'Invalid server URL.' } });
    if (url !== DEFAULT_SERVER_URL) {
      const ok = await chrome.permissions.contains({ origins: [originPattern(url)] });
      if (!ok) throw new ApiError('permission_required', 'Allow access to this server first.', { status: 0 });
    }
    serverChanged = url !== (await store.getServerUrl());
    items[LOCAL_KEYS.serverUrl] = url;
  }
  if (serverChanged) {
    try { await api.logout(); } catch { /* old server may be gone */ }
    await store.clearAccount();
    await store.setLocal({ [LOCAL_KEYS.connection]: 'logged_out', [LOCAL_KEYS.version]: null });
  }
  await store.setLocal(items);
  if (serverChanged) {
    try { await refreshVersion(); } catch { /* best effort */ }
  }
  await updateBadge();
}

/** Wipes all extension data (best-effort server logout first). */
async function clearLocalData() {
  try { await api.logout(); } catch { /* ignore */ }
  await store.clearAll();
  await updateBadge();
}

// ------------------------------------------------------------------ router

/** @type {Record<string, (msg: Object) => Promise<any>>} */
const handlers = {
  getState: async () => getState(),
  status: async () => {
    if (await isLoggedIn()) {
      await refreshStatus();
      try { await flushLogs(); } catch { /* ignore */ }
    } else {
      await refreshVersion();
    }
    await updateBadge();
    return getState();
  },
  login: async (msg) => { await login(msg); return getState(); },
  logout: async () => { await logout(); return getState(); },
  context: async (msg) => contextForTab(msg.tabId),
  createJob: async (msg) => { const r = await createJob(msg); return { ...r, state: await getState() }; },
  jobAction: async (msg) => {
    const job = await api.jobAction(String(msg.uuid), msg.action);
    await rememberJob(job && job.uuid ? job : await api.getJob(String(msg.uuid)));
    await queueLog('info', `job_${msg.action}`, `Job ${msg.action}`);
    return getState();
  },
  listJobs: async () => { await refreshJobs(); return getState(); },
  getJob: async (msg) => {
    const job = await api.getJob(String(msg.uuid));
    const active = await store.getLocal(LOCAL_KEYS.activeJob);
    if (!active || active.uuid === job.uuid) await rememberJob(job);
    await store.setLocal({ [LOCAL_KEYS.connection]: 'connected' });
    return { job, state: await getState() };
  },
  setActiveJob: async (msg) => {
    const job = await api.getJob(String(msg.uuid));
    await rememberJob(job);
    return getState();
  },
  saveSettings: async (msg) => { await saveSettings(msg); return getState(); },
  clearLocalData: async () => { await clearLocalData(); return getState(); },
  log: async (msg) => { await queueLog(msg.level, msg.event, msg.message); return true; },
};

chrome.runtime.onMessage.addListener((msg, sender, sendResponse) => {
  // Only our own extension pages may talk to the worker.
  if (sender.id !== chrome.runtime.id || !String(sender.url || '').startsWith(chrome.runtime.getURL(''))) return false;
  const handler = msg && typeof msg.type === 'string' ? handlers[msg.type] : null;
  if (!handler) {
    sendResponse({ ok: false, error: { code: 'unknown_message', message: 'Unknown request.' } });
    return false;
  }
  handler(msg)
    .then((data) => sendResponse({ ok: true, data }))
    .catch(async (e) => {
      const error = await noteError(e);
      if (error.code === 'offline' || error.code === 'timeout') await queueLog('warning', 'offline', `${msg.type} failed: server unreachable`);
      await updateBadge();
      sendResponse({ ok: false, error, state: await getState() });
    });
  return true; // async response
});

// ------------------------------------------------------------------ alarms

async function ensureAlarm() {
  const a = await chrome.alarms.get(ALARM);
  if (!a) await chrome.alarms.create(ALARM, { periodInMinutes: 1, delayInMinutes: 1 });
}

chrome.alarms.onAlarm.addListener((alarm) => {
  if (alarm.name === ALARM) tick();
});

chrome.runtime.onInstalled.addListener(async () => {
  await store.getInstallationId();
  await ensureAlarm();
  await updateBadge();
});

chrome.runtime.onStartup.addListener(async () => {
  await ensureAlarm();
  tick();
});

ensureAlarm().catch(() => {});
