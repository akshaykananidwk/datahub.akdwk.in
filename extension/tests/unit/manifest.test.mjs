import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFile, stat } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { validateManifest, scanSources, runtimeFiles, referencedFiles, FORBIDDEN_PERMISSIONS } from '../../build/policy.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const manifest = JSON.parse(await readFile(path.join(ROOT, 'manifest.json'), 'utf8'));

test('MV3 manifest basics', () => {
  assert.equal(manifest.manifest_version, 3);
  assert.equal(manifest.name, 'AK DataHub');
  assert.equal(manifest.version, '1.0.0');
  assert.equal(manifest.minimum_chrome_version, '116');
  assert.equal(manifest.homepage_url, 'https://datahub.akdwk.in');
  assert.equal(manifest.action.default_popup, 'popup.html');
  assert.equal(manifest.options_page, 'options.html');
  assert.deepEqual(manifest.background, { service_worker: 'src/background.js', type: 'module' });
  assert.ok(manifest.description.length > 0 && manifest.description.length <= 132);
});

test('exact permission set', () => {
  assert.deepEqual([...manifest.permissions].sort(), ['activeTab', 'alarms', 'storage']);
  assert.deepEqual(manifest.host_permissions, ['https://datahub.akdwk.in/*']);
  assert.deepEqual([...manifest.optional_host_permissions].sort(), ['http://127.0.0.1/*', 'http://localhost/*', 'https://*/*']);
  assert.equal(manifest.optional_permissions, undefined);
});

test('no forbidden permissions, no content scripts, default CSP', () => {
  const all = JSON.stringify(manifest);
  for (const p of ['scripting', 'tabs', '<all_urls>', 'webRequest', 'cookies', 'debugger']) {
    assert.ok(!all.includes(`"${p}"`), `must not request ${p}`);
  }
  assert.ok(FORBIDDEN_PERMISSIONS.includes('scripting'));
  assert.equal(manifest.content_scripts, undefined);
  assert.equal(manifest.content_security_policy, undefined);
  assert.equal(manifest.web_accessible_resources, undefined);
  assert.equal(manifest.externally_connectable, undefined);
  assert.equal(manifest.update_url, undefined);
  assert.deepEqual(validateManifest(manifest), []);
});

test('policy rejects bad manifests', () => {
  const bad = { ...manifest, permissions: [...manifest.permissions, 'tabs', 'scripting'], host_permissions: ['<all_urls>'], content_scripts: [{}] };
  const p = validateManifest(bad);
  assert.ok(p.some((x) => x.includes('forbidden permission: tabs')));
  assert.ok(p.some((x) => x.includes('forbidden permission: scripting')));
  assert.ok(p.some((x) => x.includes('<all_urls>')));
  assert.ok(p.some((x) => x.includes('content_scripts')));
  assert.ok(validateManifest({ ...manifest, manifest_version: 2 }).length > 0);
});

test('icons exist and are PNGs of the declared size', async () => {
  for (const [size, rel] of Object.entries(manifest.icons)) {
    const buf = await readFile(path.join(ROOT, rel));
    assert.equal(buf.subarray(1, 4).toString(), 'PNG', rel);
    assert.equal(buf.readUInt32BE(16), Number(size), `${rel} width`);
    assert.equal(buf.readUInt32BE(20), Number(size), `${rel} height`);
  }
  assert.deepEqual(manifest.action.default_icon, manifest.icons);
});

test('referenced files exist; no remote code, eval, inline scripts or injection APIs', async () => {
  const files = await runtimeFiles(ROOT);
  assert.deepEqual(referencedFiles(manifest, files), []);
  assert.deepEqual(await scanSources(ROOT, files), []);
  for (const f of files) assert.ok((await stat(path.join(ROOT, f))).size > 0, f);
});

test('runtime sources never touch page content or network interception', async () => {
  const files = (await runtimeFiles(ROOT)).filter((f) => f.endsWith('.js'));
  for (const f of files) {
    const t = await readFile(path.join(ROOT, f), 'utf8');
    assert.ok(!/chrome\.(scripting|webRequest|declarativeNetRequest|cookies|debugger)/.test(t), `${f} uses a forbidden API`);
    assert.ok(!/executeScript|insertCSS|content_scripts/.test(t), `${f} injects into pages`);
    assert.ok(!/\btab\.title\b/.test(t), `${f} reads tab titles`);
    assert.ok(!/console\.(log|info|debug)\(/.test(t), `${f} has console logging`);
  }
});
