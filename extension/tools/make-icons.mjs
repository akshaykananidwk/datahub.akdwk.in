#!/usr/bin/env node
/**
 * Dev-only: renders the AK DataHub mark (same as web/public/assets/img/favicon.svg)
 * to icons/icon{16,32,48,128}.png using Playwright's Chromium.
 *
 *   NODE_PATH=$(npm root -g) node tools/make-icons.mjs
 *
 * The PNGs are committed; this script is not part of the runtime or the ZIP.
 */
import { createRequire } from 'node:module';
import { writeFile, mkdir } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

/** @param {number} size */
function svg(size) {
  // Small sizes get a slightly larger, heavier glyph for legibility.
  const fs = size <= 16 ? 31 : size <= 32 ? 28 : 26;
  const y = size <= 16 ? 43 : 41.5;
  return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="${size}" height="${size}">
<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#1d4ed8"/><stop offset="1" stop-color="#06b6d4"/></linearGradient></defs>
<rect width="64" height="64" rx="14" fill="url(#g)"/>
<text x="32" y="${y}" font-family="Segoe UI,DejaVu Sans,Arial,sans-serif" font-size="${fs}" font-weight="800" text-anchor="middle" fill="#fff" letter-spacing="-0.5">AK</text></svg>`;
}

const browser = await chromium.launch({ channel: 'chromium', headless: true });
const page = await browser.newPage();
await mkdir(path.join(root, 'icons'), { recursive: true });
for (const size of [16, 32, 48, 128]) {
  await page.setViewportSize({ width: size, height: size });
  await page.setContent(`<html><body style="margin:0;background:transparent">${svg(size)}</body></html>`);
  const buf = await page.locator('svg').screenshot({ omitBackground: true });
  await writeFile(path.join(root, 'icons', `icon${size}.png`), buf);
  console.log(`icons/icon${size}.png ${buf.length} bytes`);
}
await writeFile(path.join(root, 'icons', 'icon.svg'), svg(128));
await browser.close();
