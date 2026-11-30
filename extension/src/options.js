/**
 * AK DataHub options page: server URL, device name, local data, version info.
 * A custom server's host permission is requested here, inside the click
 * (a user gesture), via chrome.permissions.request — never at install time.
 */

import { send, errorText } from './lib/messaging.js';
import { DEFAULT_SERVER_URL, normalizeServerUrl, originPattern } from './lib/storage.js';

const $ = (id) => document.getElementById(id);
let clearArmed = null;

/**
 * @param {string} text
 * @param {'info'|'error'|'success'} [kind]
 */
function toast(text, kind = 'info') {
  const el = document.createElement('div');
  el.className = `toast toast-${kind}`;
  el.setAttribute('role', kind === 'error' ? 'alert' : 'status');
  el.textContent = text;
  $('toasts').appendChild(el);
  setTimeout(() => el.remove(), 5000);
}

const CONN = {
  connected: ['Connected', 'pill-ok'], offline: ['Offline', 'pill-bad'], revoked: ['Revoked', 'pill-bad'],
  update_required: ['Update required', 'pill-bad'], maintenance: ['Maintenance', 'pill-warn'],
  logged_out: ['Signed out', 'pill-muted'], unknown: ['Checking…', 'pill-muted'],
};

/** @param {Object} s */
function render(s) {
  const c = CONN[s.connection] || CONN.unknown;
  $('conn-pill').textContent = c[0];
  $('conn-pill').className = `pill ${c[1]}`;
  if (document.activeElement !== $('server-url')) $('server-url').value = s.serverUrl;
  if (document.activeElement !== $('device-name')) $('device-name').value = s.deviceName || '';
  const v = s.version || {};
  $('v-installed').textContent = s.installedVersion;
  $('v-latest').textContent = v.latest ? `${v.latest}${v.update_available ? ' — update available' : ''}` : '–';
  $('v-min').textContent = v.min_supported || '–';
  $('v-install-id').textContent = s.installationId || '–';
  $('v-notes').textContent = v.release_notes || '';
  $('v-notes').classList.toggle('hidden', !v.release_notes);
  $('v-download').href = s.links.download;
}

/**
 * Requests the optional host permission for a custom server.
 * Must be called from a user gesture.
 * @param {string} url normalised server URL
 * @returns {Promise<boolean>}
 */
async function ensurePermission(url) {
  if (url === DEFAULT_SERVER_URL) return true;
  const origins = [originPattern(url)];
  try {
    if (await chrome.permissions.contains({ origins })) return true;
    return await chrome.permissions.request({ origins });
  } catch {
    return false;
  }
}

async function onSave(ev) {
  ev.preventDefault();
  $('err-server-url').textContent = '';
  $('server-url').removeAttribute('aria-invalid');
  const raw = $('server-url').value.trim() || DEFAULT_SERVER_URL;
  const url = normalizeServerUrl(raw);
  if (!url) {
    $('server-url').setAttribute('aria-invalid', 'true');
    $('err-server-url').textContent = 'Enter an https:// URL (http:// only for localhost or 127.0.0.1).';
    return;
  }
  // Ask for access first, while we still have the user gesture.
  const granted = await ensurePermission(url);
  if (!granted) {
    $('server-url').setAttribute('aria-invalid', 'true');
    $('err-server-url').textContent = 'Access to this server was not granted, so it cannot be used.';
    return;
  }
  const btn = $('save-btn');
  btn.disabled = true;
  btn.classList.add('loading');
  try {
    const s = await send('saveSettings', { serverUrl: url, deviceName: $('device-name').value });
    render(s);
    $('save-status').textContent = `Saved · ${new Date().toLocaleTimeString()}`;
    toast('Settings saved.', 'success');
    await removeUnusedPermissions(url);
  } catch (e) {
    if (e.fields?.serverUrl) {
      $('server-url').setAttribute('aria-invalid', 'true');
      $('err-server-url').textContent = String(e.fields.serverUrl);
    }
    toast(errorText(e), 'error');
  } finally {
    btn.disabled = false;
    btn.classList.remove('loading');
  }
}

/**
 * Drops optional host permissions for servers no longer in use.
 * @param {string} current
 */
async function removeUnusedPermissions(current) {
  try {
    const all = await chrome.permissions.getAll();
    const required = new Set(chrome.runtime.getManifest().host_permissions || []);
    const keep = current === DEFAULT_SERVER_URL ? null : originPattern(current);
    const drop = (all.origins || []).filter((o) => !required.has(o) && o !== keep);
    if (drop.length) await chrome.permissions.remove({ origins: drop });
  } catch { /* not critical */ }
}

function onReset() {
  $('server-url').value = DEFAULT_SERVER_URL;
  $('settings-form').requestSubmit();
}

async function onClear() {
  const b = $('clear-btn');
  if (!clearArmed) {
    b.textContent = 'Click again to clear everything';
    clearArmed = setTimeout(() => { clearArmed = null; b.textContent = 'Clear local data'; }, 4000);
    return;
  }
  clearTimeout(clearArmed);
  clearArmed = null;
  b.textContent = 'Clear local data';
  try {
    render(await send('clearLocalData'));
    await removeUnusedPermissions(DEFAULT_SERVER_URL);
    $('clear-status').textContent = 'Local data cleared. You are signed out.';
    toast('Local data cleared.', 'success');
  } catch (e) {
    toast(errorText(e), 'error');
  }
}

async function init() {
  $('settings-form').addEventListener('submit', onSave);
  $('reset-btn').addEventListener('click', onReset);
  $('clear-btn').addEventListener('click', onClear);
  try {
    render(await send('getState'));
  } catch (e) {
    toast(errorText(e), 'error');
  }
}

init();
