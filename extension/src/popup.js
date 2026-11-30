/**
 * AK DataHub popup.
 *
 * Talks only to the service worker (src/background.js); never to the network
 * directly. The only tab information used is the URL of the tab the popup was
 * opened on (activeTab), which the worker parses locally.
 *
 * Test hook: popup.html?tab=<tabId> uses that tab for the context (a popup
 * opened as a normal tab by automation has no other "active" tab).
 */

import { send, errorText } from './lib/messaging.js';
import { isTerminal, jobProgress, matchCategory, timeAgo } from './lib/jobs.js';

const POLL_MS = 2500;
const $ = (id) => document.getElementById(id);

/** @type {Object|null} */
let state = null;
/** @type {Object|null} */
let context = null;
/** @type {number|null} */
let tabId = null;
let pollTimer = null;
let stopArmed = null;
let busy = false;
const dirty = { keyword: false, location: false, category: false };

// ------------------------------------------------------------------ utils

/**
 * Shows a toast.
 * @param {string} text
 * @param {'info'|'error'|'success'} [kind]
 */
function toast(text, kind = 'info') {
  const el = document.createElement('div');
  el.className = `toast toast-${kind}`;
  el.setAttribute('role', kind === 'error' ? 'alert' : 'status');
  el.textContent = text;
  const box = $('toasts');
  box.appendChild(el);
  while (box.children.length > 2) box.firstElementChild.remove();
  setTimeout(() => el.remove(), kind === 'error' ? 6000 : 3500);
}

/**
 * @param {HTMLElement} el
 * @param {boolean} visible
 */
function show(el, visible) {
  el.classList.toggle('hidden', !visible);
}

/**
 * Puts a button into loading state while `fn` runs.
 * @param {HTMLButtonElement} btn
 * @param {() => Promise<any>} fn
 */
async function withLoading(btn, fn) {
  if (busy) return undefined;
  busy = true;
  btn.disabled = true;
  btn.classList.add('loading');
  btn.setAttribute('aria-busy', 'true');
  try {
    return await fn();
  } finally {
    busy = false;
    btn.disabled = false;
    btn.classList.remove('loading');
    btn.removeAttribute('aria-busy');
  }
}

/** Clears field errors in a form. @param {string[]} ids */
function clearErrors(ids) {
  for (const id of ids) {
    const input = $(id);
    const err = $(`err-${id.replace(/^login-/, '')}`);
    if (input) input.removeAttribute('aria-invalid');
    if (err) err.textContent = '';
  }
}

/**
 * Displays validation errors next to their fields.
 * @param {Object} fields  server or local field errors
 * @param {Record<string, string>} map  field name → input id
 * @returns {boolean} true when at least one field was marked
 */
function showFieldErrors(fields, map) {
  let any = false;
  for (const [name, msg] of Object.entries(fields || {})) {
    const id = map[name];
    if (!id) continue;
    const input = $(id);
    const err = $(`err-${id.replace(/^login-/, '')}`);
    if (input) input.setAttribute('aria-invalid', 'true');
    if (err) err.textContent = Array.isArray(msg) ? msg.join(' ') : String(msg);
    any = true;
  }
  return any;
}

/** @param {unknown} e */
function handleError(e) {
  if (e && e.state) render(e.state);
  toast(errorText(e), 'error');
}

/** @param {string} url */
function hostOf(url) {
  try { return new URL(url).host; } catch { return url; }
}

// ----------------------------------------------------------------- render

const CONN = {
  connected: ['Connected', 'pill-ok'],
  offline: ['Offline', 'pill-bad'],
  revoked: ['Revoked', 'pill-bad'],
  update_required: ['Update required', 'pill-bad'],
  maintenance: ['Maintenance', 'pill-warn'],
  logged_out: ['Signed out', 'pill-muted'],
  unknown: ['Checking…', 'pill-muted'],
};

const STATUS = {
  queued: ['Queued', 'pill-muted'],
  pending: ['Queued', 'pill-muted'],
  running: ['Running', 'pill-info'],
  paused: ['Paused', 'pill-warn'],
  completed: ['Completed', 'pill-ok'],
  failed: ['Failed', 'pill-bad'],
  cancelled: ['Stopped', 'pill-muted'],
};

/** @param {Object} s view state from the worker */
function render(s) {
  state = s;
  const conn = CONN[s.connection] || CONN.unknown;
  const pill = $('conn-pill');
  pill.textContent = conn[0];
  pill.className = `pill ${conn[1]}`;
  pill.dataset.state = s.connection;

  renderVersion(s);
  renderBanner(s);

  show($('loading'), false);
  $('main').setAttribute('aria-busy', 'false');
  show($('login-card'), !s.loggedIn);
  $('login-server').textContent = hostOf(s.serverUrl);
  for (const id of ['user-card', 'extract-card', 'recent-card']) show($(id), s.loggedIn);

  if (s.loggedIn) {
    const u = s.user || {};
    $('user-name').textContent = u.name || 'Signed in';
    $('user-email').textContent = u.email || '';
    $('user-avatar').textContent = (u.name || u.email || '?').trim().split(/\s+/).map((w) => w[0]).slice(0, 2).join('').toUpperCase();
    renderForm(s);
    renderJob(s.activeJob, s.lastSync);
    renderRecent(s.recentJobs || [], s.activeJob);
  } else {
    show($('job-card'), false);
    stopPolling();
  }

  $('link-dashboard').href = s.links.dashboard;
  $('link-data').href = s.links.data;
  $('link-download').href = s.links.download;
}

/** @param {Object} s */
function renderVersion(s) {
  const v = s.version || {};
  $('ver-installed').textContent = s.installedVersion;
  const st = $('ver-state');
  const dl = $('ver-download');
  dl.href = s.links.download;
  if (s.connection === 'update_required') {
    st.textContent = 'Update required';
    st.className = 'badge badge-demo';
    show(dl, true);
  } else if (v.update_available && v.latest) {
    st.textContent = `Update ${v.latest} available`;
    st.className = 'badge badge-update';
    show(dl, true);
  } else if (v.latest) {
    st.textContent = 'Up to date';
    st.className = 'badge badge-ok';
    show(dl, false);
  } else {
    st.textContent = 'Installed';
    st.className = 'badge badge-muted';
    show(dl, false);
  }
  const notes = v.release_notes ? String(v.release_notes) : '';
  show($('ver-notes-wrap'), Boolean(notes));
  $('ver-latest').textContent = v.latest ? `(${v.latest})` : '';
  $('ver-notes').textContent = notes;
}

/** @param {Object} s */
function renderBanner(s) {
  const b = $('banner');
  const retry = $('banner-retry');
  const link = $('banner-link');
  show(retry, false);
  show(link, false);
  let text = '';
  let cls = '';
  if (s.connection === 'revoked') {
    text = 'Access for this browser was revoked by an administrator. Sign in again or contact your admin.';
    cls = 'bad';
  } else if (s.connection === 'update_required') {
    const v = s.version || {};
    text = `Update required: version ${s.installedVersion} is no longer supported${v.min_supported ? ` (minimum ${v.min_supported})` : ''}.`;
    cls = 'bad';
    link.href = s.links.download;
    show(link, true);
  } else if (s.connection === 'offline') {
    text = `Offline — cannot reach ${hostOf(s.serverUrl)}. Retrying automatically every minute.`;
    cls = 'bad';
    show(retry, true);
  } else if (s.connection === 'maintenance') {
    text = 'The website is being updated. Retrying shortly.';
    cls = 'warn';
    show(retry, true);
  }
  b.className = `banner ${cls}`;
  $('banner-text').textContent = text;
  show(b, Boolean(text));
}

/** @param {Object} s */
function renderForm(s) {
  const st = s.status || {};
  const sel = $('category');
  const cats = Array.isArray(st.categories) ? st.categories : [];
  const current = sel.value;
  const key = cats.map((c) => `${c.id}:${c.name}`).join('|');
  if (sel.dataset.key !== key) {
    sel.dataset.key = key;
    sel.replaceChildren(new Option('Any category', ''));
    for (const c of cats) sel.add(new Option(String(c.name), String(c.id)));
    sel.value = current;
    autoCategory();
  }

  const live = Boolean(st.live_available);
  const liveInput = $('mode-live');
  liveInput.disabled = !live;
  $('mode-live-wrap').classList.toggle('disabled', !live);
  $('mode-live-wrap').title = live ? 'Live Mode: real records from the Google Places API' : 'Live Mode is not enabled on this server';
  if (!live && liveInput.checked) $('mode-demo').checked = true;
  updateModeNote();

  const blocked = s.connection === 'update_required' || s.connection === 'revoked';
  $('start-btn').disabled = blocked || $('start-btn').classList.contains('loading');
}

/**
 * Pre-selects the category matching the keyword until the user picks one.
 */
function autoCategory() {
  if (dirty.category) return;
  const cats = Array.isArray(state?.status?.categories) ? state.status.categories : [];
  const m = matchCategory(cats, $('keyword').value.trim());
  $('category').value = m ? String(m.id) : '';
}

function updateModeNote() {
  const live = $('mode-live').checked;
  const n = $('mode-note');
  n.className = `note ${live ? 'note-live' : 'note-demo'}`;
  n.replaceChildren();
  if (live) {
    n.append('Live Mode fetches real business records through the server\'s Google Places API integration (', strong('LIVE'), ' data).');
  } else {
    n.append('Testing Mode creates ', strong('simulated DEMO records'), ' from the server\'s Mock Data Engine. They are not real Google data.');
  }
}

/** @param {string} t */
function strong(t) {
  const e = document.createElement('strong');
  e.textContent = t;
  return e;
}

/**
 * @param {Object|null} job
 * @param {number|null} lastSync
 */
function renderJob(job, lastSync) {
  const card = $('job-card');
  if (!job) {
    show(card, false);
    stopPolling();
    return;
  }
  show(card, true);
  card.dataset.uuid = job.uuid;
  const status = String(job.status || '').toLowerCase();
  card.dataset.status = status;
  $('job-name').textContent = job.name || 'Extraction job';
  const st = STATUS[status] || [status || 'Unknown', 'pill-muted'];
  const sp = $('job-status');
  sp.textContent = st[0];
  sp.className = `pill ${st[1]}`;

  const dt = String(job.data_type || '').toUpperCase();
  const badge = $('data-type-badge');
  badge.textContent = dt || 'UNKNOWN';
  badge.className = `badge ${dt === 'DEMO' ? 'badge-demo' : dt === 'LIVE' ? 'badge-live' : 'badge-muted'}`;
  badge.setAttribute('aria-label', `Data type: ${dt || 'unknown'}`);
  show($('job-demo-note'), dt === 'DEMO');

  const meta = [job.category, job.keyword && job.location ? `${job.keyword} · ${job.location}` : job.keyword].filter(Boolean).join(' · ');
  $('job-meta').textContent = status === 'failed' && job.error ? `${meta ? `${meta} · ` : ''}${job.error}` : meta;

  const pct = jobProgress(job);
  const pctText = `${Math.floor(pct)}%`;
  const fill = $('job-progress-fill');
  fill.style.width = `${pct}%`;
  fill.className = `progress-fill${status === 'completed' ? ' done' : status === 'failed' ? ' failed' : status === 'paused' ? ' paused' : ''}`;
  $('job-progressbar').setAttribute('aria-valuenow', String(Math.floor(pct)));
  $('job-progress-text').textContent = pctText;
  $('job-sync').textContent = timeAgo(lastSync);
  $('stat-processed').textContent = job.total ? `${job.processed ?? 0}/${job.total}` : String(job.processed ?? 0);
  $('stat-failed').textContent = String(job.failed ?? 0);
  $('stat-duplicates').textContent = String(job.duplicates ?? 0);

  const terminal = isTerminal(status);
  show($('btn-pause'), ['running', 'queued', 'pending'].includes(status));
  show($('btn-resume'), status === 'paused');
  show($('btn-stop'), !terminal);
  const blocked = ['update_required', 'revoked'].includes(state?.connection);
  for (const id of ['btn-pause', 'btn-resume', 'btn-stop']) {
    if (!$(id).classList.contains('loading')) $(id).disabled = blocked;
  }
  const key = `${job.uuid}:${status}`;
  if (card.dataset.key !== key) disarmStop();
  card.dataset.key = key;
  $('job-link').href = job.url || `${state.links.jobs}/${encodeURIComponent(job.uuid)}`;

  if (terminal) stopPolling(); else startPolling();
}

/**
 * @param {Object[]} jobs
 * @param {Object|null} active
 */
function renderRecent(jobs, active) {
  const list = $('recent-list');
  list.replaceChildren();
  show($('recent-empty'), jobs.length === 0);
  for (const j of jobs.slice(0, 8)) {
    const li = document.createElement('li');
    const b = document.createElement('button');
    b.type = 'button';
    b.dataset.uuid = j.uuid;
    if (active && active.uuid === j.uuid) b.classList.add('active');
    const name = document.createElement('span');
    name.className = 'jl-name';
    name.textContent = j.name || j.keyword || 'Job';
    const pct = document.createElement('span');
    pct.className = 'jl-pct';
    pct.textContent = `${Math.floor(jobProgress(j))}%`;
    const meta = document.createElement('span');
    meta.className = 'jl-meta';
    const dt = String(j.data_type || '').toUpperCase();
    const tag = document.createElement('b');
    tag.className = dt === 'LIVE' ? 'tag-live' : dt === 'DEMO' ? 'tag-demo' : 'badge badge-muted';
    tag.textContent = dt || '?';
    const st = STATUS[String(j.status || '').toLowerCase()] || [j.status || ''];
    meta.append(tag, `${st[0]} · ${timeAgo(j.created_at)}`);
    b.append(name, pct, meta);
    b.setAttribute('aria-label', `${name.textContent}, ${st[0]}, ${pct.textContent}, ${dt || 'unknown'} data`);
    b.addEventListener('click', () => selectJob(j.uuid));
    li.appendChild(b);
    list.appendChild(li);
  }
}

/** @param {Object} ctx */
function renderContext(ctx) {
  context = ctx;
  $('page-host').textContent = ctx.host || '—';
  const kind = $('page-kind');
  kind.textContent = ctx.isMaps ? 'Google Maps' : ctx.available ? 'Other site' : 'Unavailable';
  kind.className = `badge ${ctx.isMaps ? 'badge-ok' : 'badge-muted'}`;
  $('page-title').textContent = ctx.label || 'Current page';
  const hasSearch = Boolean(ctx.isMaps && (ctx.query || ctx.latitude != null));
  show($('ctx-details'), hasSearch);
  show($('ctx-empty'), !hasSearch);
  if (hasSearch) {
    $('ctx-query').textContent = ctx.query || '—';
    $('ctx-coords').textContent = ctx.latitude != null
      ? `${ctx.latitude.toFixed(5)}, ${ctx.longitude.toFixed(5)}${ctx.zoom ? ` · zoom ${ctx.zoom}` : ''}`
      : '—';
  }
  if (!dirty.keyword && ctx.keyword) $('keyword').value = ctx.keyword;
  if (!dirty.location && ctx.location) $('location').value = ctx.location;
  autoCategory();
}

// ---------------------------------------------------------------- polling

function startPolling() {
  if (pollTimer) return;
  pollTimer = setInterval(pollJob, POLL_MS);
}

function stopPolling() {
  if (pollTimer) clearInterval(pollTimer);
  pollTimer = null;
}

async function pollJob() {
  const job = state?.activeJob;
  if (!job || isTerminal(job.status)) { stopPolling(); return; }
  try {
    const r = await send('getJob', { uuid: job.uuid });
    render(r.state);
  } catch (e) {
    if (e.state) render(e.state);
  }
}

// ---------------------------------------------------------------- actions

async function selectJob(uuid) {
  try {
    render(await send('setActiveJob', { uuid }));
  } catch (e) {
    handleError(e);
  }
}

async function onLogin(ev) {
  ev.preventDefault();
  clearErrors(['login-email', 'login-password']);
  const email = $('login-email').value.trim();
  const password = $('login-password').value;
  const local = {};
  if (!email) local.email = 'Enter your email.';
  if (!password) local.password = 'Enter your password.';
  if (showFieldErrors(local, { email: 'login-email', password: 'login-password' })) return;
  await withLoading($('login-submit'), async () => {
    try {
      const s = await send('login', { email, password });
      $('login-password').value = '';
      render(s);
      toast(`Signed in as ${s.user?.name || email}`, 'success');
      await loadContext();
    } catch (e) {
      $('login-password').value = '';
      if (e.code === 'validation_failed' && showFieldErrors(e.fields, { email: 'login-email', password: 'login-password' })) return;
      if (e.code === 'invalid_credentials') {
        showFieldErrors({ password: errorText(e) }, { password: 'login-password' });
      }
      handleError(e);
    }
  });
}

async function onLogout() {
  stopPolling();
  try {
    render(await send('logout'));
    toast('Logged out');
  } catch (e) {
    handleError(e);
  }
}

async function onStart(ev) {
  ev.preventDefault();
  const ids = ['keyword', 'location', 'limit', 'category'];
  clearErrors(ids);
  $('err-mode').textContent = '';
  const keyword = $('keyword').value.trim();
  const limit = Number($('limit').value);
  const local = {};
  if (keyword.length < 2) local.keyword = 'Enter a keyword (at least 2 characters).';
  if (!Number.isInteger(limit) || limit < 1 || limit > 1000) local.limit = 'Enter a whole number from 1 to 1000.';
  const fieldMap = { keyword: 'keyword', location: 'location', limit: 'limit', category_id: 'category', category: 'category', mode: 'mode' };
  if (showFieldErrors(local, fieldMap)) return;
  const mode = $('mode-live').checked ? 'live' : 'demo';
  await withLoading($('start-btn'), async () => {
    try {
      const r = await send('createJob', {
        tabId,
        keyword,
        location: $('location').value.trim(),
        categoryId: $('category').value ? Number($('category').value) : null,
        mode,
        limit,
      });
      render(r.state);
      const dt = String(r.job?.data_type || '').toUpperCase();
      if (r.duplicate) toast('An identical job is already running — showing it.', 'info');
      else toast(`Extraction started${dt ? ` (${dt} data)` : ''}.`, 'success');
    } catch (e) {
      if (e.code === 'validation_failed') {
        if (e.fields?.mode) $('err-mode').textContent = String(e.fields.mode);
        showFieldErrors(e.fields, fieldMap);
      }
      handleError(e);
    }
  });
}

/**
 * Pause / resume / cancel the active job.
 * @param {'pause'|'resume'|'cancel'} action
 * @param {HTMLButtonElement} btn
 */
async function jobAction(action, btn) {
  const job = state?.activeJob;
  if (!job) return;
  await withLoading(btn, async () => {
    try {
      render(await send('jobAction', { uuid: job.uuid, action }));
      toast({ pause: 'Job paused.', resume: 'Job resumed.', cancel: 'Job stopped.' }[action], 'success');
    } catch (e) {
      handleError(e);
    }
  });
}

function disarmStop() {
  if (stopArmed) clearTimeout(stopArmed);
  stopArmed = null;
  const b = $('btn-stop');
  b.textContent = 'Stop';
  b.classList.remove('confirm');
  b.setAttribute('aria-label', 'Stop job');
}

function onStop() {
  const b = $('btn-stop');
  if (!stopArmed) {
    b.textContent = 'Confirm stop';
    b.classList.add('confirm');
    b.setAttribute('aria-label', 'Click again to confirm stopping the job');
    stopArmed = setTimeout(disarmStop, 4000);
    return;
  }
  disarmStop();
  jobAction('cancel', b);
}

async function refreshAll() {
  try {
    render(await send('status'));
  } catch (e) {
    if (e.state) render(e.state);
    if (!['not_logged_in', 'offline', 'timeout'].includes(e.code)) toast(errorText(e), 'error');
  }
  if (state?.loggedIn) {
    try { render(await send('listJobs')); } catch (e) { if (e.state) render(e.state); }
  }
}

async function loadContext() {
  if (tabId == null) {
    renderContext({ available: false, host: null, label: 'No active tab', isMaps: false });
    return;
  }
  try {
    renderContext(await send('context', { tabId }));
  } catch {
    renderContext({ available: false, host: null, label: 'Page not available', isMaps: false });
  }
}

/** Resolves which tab the popup describes. */
async function resolveTab() {
  const p = new URLSearchParams(location.search).get('tab');
  if (p && /^\d+$/.test(p)) return Number(p);
  try {
    const [tab] = await chrome.tabs.query({ active: true, lastFocusedWindow: true });
    return tab?.id ?? null;
  } catch {
    return null;
  }
}

// ------------------------------------------------------------------- boot

function bind() {
  $('login-form').addEventListener('submit', onLogin);
  $('job-form').addEventListener('submit', onStart);
  $('logout-btn').addEventListener('click', onLogout);
  $('btn-pause').addEventListener('click', (e) => jobAction('pause', e.currentTarget));
  $('btn-resume').addEventListener('click', (e) => jobAction('resume', e.currentTarget));
  $('btn-stop').addEventListener('click', onStop);
  $('recent-refresh').addEventListener('click', async (e) => {
    await withLoading(e.currentTarget, async () => {
      try { render(await send('listJobs')); } catch (err) { handleError(err); }
    });
  });
  $('banner-retry').addEventListener('click', (e) => withLoading(e.currentTarget, refreshAll));
  $('open-options').addEventListener('click', () => chrome.runtime.openOptionsPage());
  $('change-server').addEventListener('click', (e) => { e.preventDefault(); chrome.runtime.openOptionsPage(); });
  $('keyword').addEventListener('input', () => { dirty.keyword = true; autoCategory(); });
  $('location').addEventListener('input', () => { dirty.location = true; });
  $('category').addEventListener('change', () => { dirty.category = true; });
  for (const r of document.querySelectorAll('input[name=mode]')) r.addEventListener('change', updateModeNote);
  window.addEventListener('unload', stopPolling);
}

async function init() {
  bind();
  $('ver-installed').textContent = chrome.runtime.getManifest().version;
  tabId = await resolveTab();
  try {
    render(await send('getState'));
  } catch (e) {
    show($('loading'), false);
    toast(errorText(e), 'error');
    return;
  }
  send('log', { level: 'info', event: 'popup_opened', message: 'Popup opened' }).catch(() => {});
  if (state.loggedIn) await loadContext();
  await refreshAll();
  if (state.loggedIn && !context) await loadContext();
}

init();
