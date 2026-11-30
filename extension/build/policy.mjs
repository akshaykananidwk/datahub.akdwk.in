/**
 * Chrome Web Store / compliance policy checks shared by the build and tests.
 * @module build/policy
 */
import { readFile, readdir, stat } from 'node:fs/promises';
import path from 'node:path';

export const REQUIRED_PERMISSIONS = Object.freeze(['activeTab', 'alarms', 'storage']);
export const REQUIRED_HOSTS = Object.freeze(['https://datahub.akdwk.in/*']);
export const OPTIONAL_HOSTS = Object.freeze(['http://127.0.0.1/*', 'http://localhost/*', 'https://*/*']);
/** Added only to the --test-build variant (never shipped). */
export const TEST_BUILD_HOSTS = Object.freeze(['http://127.0.0.1/*', 'https://www.google.com/maps/*']);
export const FORBIDDEN_PERMISSIONS = Object.freeze([
  'scripting', 'tabs', '<all_urls>', 'webRequest', 'webRequestBlocking', 'declarativeNetRequest',
  'declarativeNetRequestWithHostAccess', 'cookies', 'history', 'debugger', 'nativeMessaging', 'proxy',
  'webNavigation', 'downloads', 'management', 'clipboardRead', 'tabCapture', 'desktopCapture',
]);

/** Directories / files copied into the package. Everything else stays out. */
export const RUNTIME_ROOTS = Object.freeze(['manifest.json', 'popup.html', 'options.html', 'css', 'src', 'icons']);
/** Extensions allowed inside runtime directories. */
const RUNTIME_EXT = new Set(['.json', '.html', '.css', '.js', '.png']);

/**
 * Lists runtime files (relative, forward slashes, sorted).
 * @param {string} root extension directory
 * @returns {Promise<string[]>}
 */
export async function runtimeFiles(root) {
  const out = [];
  async function walk(rel) {
    const abs = path.join(root, rel);
    const st = await stat(abs);
    if (st.isDirectory()) {
      for (const e of await readdir(abs)) await walk(path.posix.join(rel, e));
    } else if (RUNTIME_EXT.has(path.extname(rel))) {
      out.push(rel.split(path.sep).join('/'));
    }
  }
  for (const r of RUNTIME_ROOTS) await walk(r);
  return out.sort();
}

const sorted = (a) => [...(a || [])].sort();
const same = (a, b) => JSON.stringify(sorted(a)) === JSON.stringify(sorted(b));

/**
 * Validates a manifest object. Returns a list of problems (empty = OK).
 * @param {Object} m
 * @param {{test?: boolean}} [opts]
 * @returns {string[]}
 */
export function validateManifest(m, opts = {}) {
  const p = [];
  if (m.manifest_version !== 3) p.push('manifest_version must be 3');
  if (m.name !== 'AK DataHub' && !opts.test) p.push('name must be "AK DataHub"');
  if (!/^\d+\.\d+\.\d+$/.test(m.version || '')) p.push('version must be MAJOR.MINOR.PATCH');
  if (!m.description || m.description.length > 132) p.push('description required, max 132 chars');
  if (m.minimum_chrome_version !== '116') p.push('minimum_chrome_version must be "116"');
  if (m.homepage_url !== 'https://datahub.akdwk.in') p.push('homepage_url must be https://datahub.akdwk.in');
  for (const s of ['16', '32', '48', '128']) if (!m.icons?.[s]) p.push(`icons.${s} missing`);
  if (m.action?.default_popup !== 'popup.html') p.push('action.default_popup must be popup.html');
  if (m.background?.service_worker !== 'src/background.js' || m.background?.type !== 'module') p.push('background must be module service worker src/background.js');
  if (m.options_page !== 'options.html') p.push('options_page must be options.html');
  if (!same(m.permissions, REQUIRED_PERMISSIONS)) p.push(`permissions must be exactly ${REQUIRED_PERMISSIONS.join(', ')}`);
  const hosts = opts.test ? [...new Set([...REQUIRED_HOSTS, ...TEST_BUILD_HOSTS])] : REQUIRED_HOSTS;
  if (!same(m.host_permissions, hosts)) p.push(`host_permissions must be exactly ${hosts.join(', ')}`);
  if (!same(m.optional_host_permissions, OPTIONAL_HOSTS)) p.push(`optional_host_permissions must be exactly ${OPTIONAL_HOSTS.join(', ')}`);
  const all = [...(m.permissions || []), ...(m.optional_permissions || []), ...(m.host_permissions || []), ...(m.optional_host_permissions || [])];
  for (const f of FORBIDDEN_PERMISSIONS) if (all.includes(f)) p.push(`forbidden permission: ${f}`);
  if (all.some((h) => h === '*://*/*' || h === 'http://*/*')) p.push('broad host pattern not allowed');
  if (m.content_scripts) p.push('content_scripts not allowed');
  if (m.web_accessible_resources) p.push('web_accessible_resources not needed');
  if (m.content_security_policy) p.push('custom content_security_policy not allowed (use MV3 default)');
  if (m.externally_connectable) p.push('externally_connectable not allowed');
  if (m.update_url && !opts.allowUpdateUrl) p.push('update_url must not be set (Web Store manages updates)');
  if (m.key) p.push('manifest key must not be committed');
  return p;
}

/**
 * Scans runtime sources for remote code / unsafe constructs.
 * @param {string} root
 * @param {string[]} files runtime files
 * @returns {Promise<string[]>} problems
 */
export async function scanSources(root, files) {
  const p = [];
  const fileSet = new Set(files);
  for (const f of files) {
    const ext = path.extname(f);
    if (ext !== '.js' && ext !== '.html') continue;
    const text = await readFile(path.join(root, f), 'utf8');
    if (ext === '.js') {
      if (/\beval\s*\(/.test(text)) p.push(`${f}: eval()`);
      if (/new\s+Function\s*\(/.test(text)) p.push(`${f}: new Function()`);
      if (/\bimportScripts\s*\(/.test(text)) p.push(`${f}: importScripts()`);
      if (/\.innerHTML\s*=|insertAdjacentHTML|document\.write/.test(text)) p.push(`${f}: HTML injection API`);
      if (/chrome\.scripting|executeScript|webRequest|chrome\.cookies/.test(text)) p.push(`${f}: forbidden chrome API`);
      for (const m of text.matchAll(/(?:import|export)\s[^'"]*?from\s+['"]([^'"]+)['"]|import\s*\(\s*['"]([^'"]+)['"]\s*\)/g)) {
        const spec = m[1] || m[2];
        if (!spec.startsWith('.')) { p.push(`${f}: non-relative import ${spec}`); continue; }
        const target = path.posix.normalize(path.posix.join(path.posix.dirname(f), spec));
        if (!fileSet.has(target)) p.push(`${f}: import ${spec} not packaged`);
      }
    } else {
      for (const m of text.matchAll(/<script\b([^>]*)>([\s\S]*?)<\/script>/gi)) {
        const attrs = m[1];
        if (m[2].trim()) p.push(`${f}: inline script`);
        const src = /src=["']([^"']+)["']/.exec(attrs)?.[1];
        if (!src) continue;
        if (/^(https?:)?\/\//.test(src)) p.push(`${f}: remote script ${src}`);
        else if (!fileSet.has(src)) p.push(`${f}: script ${src} not packaged`);
      }
      for (const m of text.matchAll(/<link\b[^>]*href=["']([^"']+)["']/gi)) {
        if (/^(https?:)?\/\//.test(m[1])) p.push(`${f}: remote stylesheet ${m[1]}`);
        else if (!fileSet.has(m[1])) p.push(`${f}: ${m[1]} not packaged`);
      }
      if (/\son[a-z]+\s*=\s*["']/i.test(text)) p.push(`${f}: inline event handler`);
    }
  }
  return p;
}

/**
 * Checks files referenced by the manifest exist in the package.
 * @param {Object} m
 * @param {string[]} files
 * @returns {string[]}
 */
export function referencedFiles(m, files) {
  const refs = [
    ...Object.values(m.icons || {}), ...Object.values(m.action?.default_icon || {}),
    m.action?.default_popup, m.background?.service_worker, m.options_page,
  ].filter(Boolean);
  const set = new Set(files);
  return refs.filter((r) => !set.has(r)).map((r) => `manifest references missing file ${r}`);
}
