import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { createHash } from 'node:crypto';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { build } from '../../build/build.mjs';
import { readZip, createZip, crc32 } from '../../build/zip.mjs';
import { runtimeFiles, validateManifest } from '../../build/policy.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const manifest = JSON.parse(await readFile(path.join(ROOT, 'manifest.json'), 'utf8'));

test('zip writer round-trips and crc32 matches a known value', () => {
  assert.equal(crc32(Buffer.from('123456789')), 0xcbf43926);
  const entries = [{ name: 'b.txt', data: Buffer.from('hello '.repeat(100)) }, { name: 'a/x.bin', data: Buffer.from([0, 1, 2, 3]) }];
  const out = readZip(createZip(entries));
  assert.deepEqual(out.map((e) => e.name), ['a/x.bin', 'b.txt']);
  assert.equal(out[1].data.toString(), 'hello '.repeat(100));
  assert.ok(createZip(entries).equals(createZip(entries)), 'deterministic output');
});

test('release build contains exactly the runtime files', async () => {
  const out = await mkdtemp(path.join(os.tmpdir(), 'akdh-build-'));
  try {
    const r = await build({ outDir: out, quiet: true });
    assert.equal(path.basename(r.zip), `akdatahub-chrome-extension-${manifest.version}.zip`);
    const buf = await readFile(r.zip);
    assert.equal(createHash('sha256').update(buf).digest('hex'), r.sha256);
    assert.equal(buf.length, r.size);
    const entries = readZip(buf);
    const names = entries.map((e) => e.name).sort();
    assert.deepEqual(names, await runtimeFiles(ROOT));
    for (const must of ['manifest.json', 'popup.html', 'options.html', 'src/background.js', 'src/popup.js', 'src/options.js', 'src/lib/maps.js', 'src/lib/api.js', 'icons/icon128.png']) {
      assert.ok(names.includes(must), must);
    }
    for (const n of names) {
      assert.ok(!/^(tests|build|tools|dist|node_modules)\//.test(n), `dev file packaged: ${n}`);
      assert.ok(!/(README|package\.json|\.md$|\.mjs$|\.svg$)/.test(n), `non-runtime file packaged: ${n}`);
    }
    const m = JSON.parse(entries.find((e) => e.name === 'manifest.json').data.toString());
    assert.equal(m.version, manifest.version);
    assert.deepEqual(m, manifest);
    assert.deepEqual(validateManifest(m), []);
    const sumFile = await readFile(`${r.zip}.sha256`, 'utf8');
    assert.equal(sumFile.trim(), `${r.sha256}  ${path.basename(r.zip)}`);
    // packaged files are byte-identical to sources
    for (const e of entries.filter((x) => x.name !== 'manifest.json')) {
      assert.ok(e.data.equals(await readFile(path.join(ROOT, e.name))), e.name);
    }
  } finally {
    await rm(out, { recursive: true, force: true });
  }
});

test('--test-build is separate, clearly named and only adds the two test hosts', async () => {
  const out = await mkdtemp(path.join(os.tmpdir(), 'akdh-build-'));
  try {
    const r = await build({ outDir: out, test: true, quiet: true });
    assert.equal(path.relative(out, r.zip), path.join('test', `akdatahub-chrome-extension-${manifest.version}-TEST-ONLY.zip`));
    const m = JSON.parse(readZip(await readFile(r.zip)).find((e) => e.name === 'manifest.json').data.toString());
    assert.match(m.name, /TEST BUILD/);
    assert.deepEqual([...m.host_permissions].sort(), ['http://127.0.0.1/*', 'https://datahub.akdwk.in/*', 'https://www.google.com/maps/*']);
    assert.deepEqual(m.permissions, manifest.permissions);
    assert.deepEqual(m.optional_host_permissions, manifest.optional_host_permissions);
    assert.ok(validateManifest(m).length > 0, 'test manifest must fail release validation');
    assert.deepEqual(validateManifest(m, { test: true }), []);
  } finally {
    await rm(out, { recursive: true, force: true });
  }
});
