#!/usr/bin/env node
/**
 * Builds the AK DataHub Chrome extension package.
 *
 *   node build/build.mjs               → dist/akdatahub-chrome-extension-<v>/ + .zip
 *   node build/build.mjs --test-build  → dist/test/akdatahub-chrome-extension-<v>-TEST-ONLY/ + .zip
 *                                        (adds http://127.0.0.1/* and https://www.google.com/maps/*
 *                                        host permissions for automation; NEVER ship it)
 *   --out <dir>                        → alternative dist directory
 *
 * Validates the manifest and sources first; copies only runtime files.
 */
import { createHash } from 'node:crypto';
import { mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createZip } from './zip.mjs';
import { referencedFiles, runtimeFiles, scanSources, TEST_BUILD_HOSTS, validateManifest } from './policy.mjs';

export const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

/**
 * @param {{test?: boolean, outDir?: string, root?: string, quiet?: boolean}} [opts]
 * @returns {Promise<{dir: string, zip: string, sha256: string, size: number, files: string[], version: string}>}
 */
export async function build(opts = {}) {
  const root = opts.root || ROOT;
  const test = Boolean(opts.test);
  const dist = opts.outDir || path.join(root, 'dist');
  const log = opts.quiet ? () => {} : (...a) => console.log(...a);

  const manifest = JSON.parse(await readFile(path.join(root, 'manifest.json'), 'utf8'));
  const problems = validateManifest(manifest);
  const files = await runtimeFiles(root);
  problems.push(...referencedFiles(manifest, files));
  problems.push(...(await scanSources(root, files)));
  if (problems.length) throw new Error(`Validation failed:\n - ${problems.join('\n - ')}`);

  const version = manifest.version;
  const base = test ? `akdatahub-chrome-extension-${version}-TEST-ONLY` : `akdatahub-chrome-extension-${version}`;
  const outBase = test ? path.join(dist, 'test') : dist;
  const dir = path.join(outBase, base);
  const zip = `${dir}.zip`;
  await rm(dir, { recursive: true, force: true });
  await rm(zip, { force: true });
  await mkdir(dir, { recursive: true });

  const entries = [];
  for (const f of files) {
    let data;
    if (f === 'manifest.json') {
      const m = { ...manifest };
      if (test) {
        m.name = 'AK DataHub (TEST BUILD - not for distribution)';
        m.description = 'TEST-ONLY automation build of AK DataHub. Never publish or distribute.';
        m.host_permissions = [...new Set([...(m.host_permissions || []), ...TEST_BUILD_HOSTS])];
        const tp = validateManifest(m, { test: true });
        if (tp.length) throw new Error(`Test manifest invalid: ${tp.join('; ')}`);
      }
      data = Buffer.from(`${JSON.stringify(m, null, 2)}\n`);
    } else {
      data = await readFile(path.join(root, f));
    }
    entries.push({ name: f, data });
    await mkdir(path.dirname(path.join(dir, f)), { recursive: true });
    await writeFile(path.join(dir, f), data);
  }
  const buf = createZip(entries);
  await writeFile(zip, buf);
  const sha256 = createHash('sha256').update(buf).digest('hex');
  await writeFile(`${zip}.sha256`, `${sha256}  ${path.basename(zip)}\n`);
  log(`${test ? 'TEST-ONLY build' : 'Release build'} ${version}`);
  log(`  dir:    ${path.relative(root, dir)}`);
  log(`  zip:    ${path.relative(root, zip)} (${buf.length} bytes, ${files.length} files)`);
  log(`  sha256: ${sha256}`);
  return { dir, zip, sha256, size: buf.length, files, version };
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const args = process.argv.slice(2);
  const outIdx = args.indexOf('--out');
  build({ test: args.includes('--test-build'), outDir: outIdx >= 0 ? path.resolve(args[outIdx + 1]) : undefined })
    .catch((e) => { console.error(e.message); process.exit(1); });
}
