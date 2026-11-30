#!/usr/bin/env node
/**
 * E2E against a real AK DataHub backend (PHP).
 *
 *   AKDH_SERVER=http://127.0.0.1:8099 AKDH_EMAIL=admin@example.com AKDH_PASSWORD=... \
 *   EVIDENCE=/path/to/evidence [AKDH_CLI="php /path/ci/akdh-cli.php"] \
 *   NODE_PATH=$(npm root -g) node tests/e2e/run-real.mjs
 *
 * Optional:
 *   AKDH_CLI            shell command prefix; when set, after each job step the runner executes
 *                       `$AKDH_CLI $AKDH_CLI_JOB_CMD <job-uuid>` and stores its stdout (JSON) as
 *                       EVIDENCE/<step>.json. If the output is JSON with "data_type" or "source_type",
 *                       they are asserted to be DEMO / CHROME_EXTENSION.
 *   AKDH_CLI_JOB_CMD    sub-command name (default "extension-job")
 *   AKDH_LIMIT1 / AKDH_LIMIT2   record limits for job 1 (completes) / job 2 (paused/stopped), defaults 20 / 500
 *   AKDH_TIMEOUT_MS     time allowed for job 1 to reach 100% (default 300000; the backend worker must run)
 *   HEADED=1            show the browser
 *
 * The run uses the TEST-ONLY build (extra host permissions for 127.0.0.1 and the stubbed
 * www.google.com/maps). No real Google request is made.
 *
 * For custom suites import { runUserJourney, ... } from './helpers.mjs' and pass a `hook`.
 */
import { execSync } from 'node:child_process';
import { writeFile } from 'node:fs/promises';
import path from 'node:path';
import assert from 'node:assert/strict';
import { buildTestExtension, launchExtension, runUserJourney, evidenceDir, EXT_ROOT } from './helpers.mjs';

const env = process.env;
for (const k of ['AKDH_SERVER', 'AKDH_EMAIL', 'AKDH_PASSWORD']) {
  if (!env[k]) { console.error(`missing env ${k}`); process.exit(2); }
}
const evidence = await evidenceDir(env.EVIDENCE || path.join(EXT_ROOT, 'dist', 'e2e-evidence-real'));
const cliCmd = env.AKDH_CLI_JOB_CMD || 'extension-job';

/**
 * Default hook: optional CLI evidence per step.
 * @param {string} name
 * @param {{uuid: string}} data
 */
async function hook(name, data) {
  if (!env.AKDH_CLI) return;
  const cmd = `${env.AKDH_CLI} ${cliCmd} ${data.uuid}`;
  const out = execSync(cmd, { encoding: 'utf8', timeout: 60000 });
  await writeFile(path.join(evidence, `${name}.json`), out);
  let json = null;
  try { json = JSON.parse(out); } catch { /* not JSON: stored only */ }
  if (json && typeof json === 'object') {
    if ('data_type' in json) assert.equal(json.data_type, 'DEMO', `${name}: data_type`);
    if ('source_type' in json) assert.equal(json.source_type, 'CHROME_EXTENSION', `${name}: source_type`);
  }
  console.log(`    (cli evidence ${name}.json)`);
}

const started = Date.now();
const extDir = await buildTestExtension();
const { ctx, extId } = await launchExtension({ extDir, headless: !env.HEADED });
console.log(`extension ${extId} → ${env.AKDH_SERVER}`);
let failed = false;
let result = null;
try {
  result = await runUserJourney({
    ctx, extId, server: env.AKDH_SERVER, email: env.AKDH_EMAIL, password: env.AKDH_PASSWORD, evidence,
    limit1: Number(env.AKDH_LIMIT1 || 20), limit2: Number(env.AKDH_LIMIT2 || 500),
    completeTimeout: Number(env.AKDH_TIMEOUT_MS || 300000), hook,
    log: (m) => console.log(`  ✓ ${m}`),
  });
  await writeFile(path.join(evidence, 'result.json'), JSON.stringify({ job1: result.job1, job2: result.job2, server: env.AKDH_SERVER, extension_id: extId }, null, 2));
} catch (e) {
  failed = true;
  console.error('\nE2E FAILED:', e);
  for (const pg of ctx.pages()) {
    if (pg.url().startsWith('chrome-extension://')) await pg.screenshot({ path: path.join(evidence, `zz-failure-${Date.now()}.png`), fullPage: true }).catch(() => {});
  }
} finally {
  await ctx.close();
}
if (failed) process.exit(1);
console.log(`\nreal-backend E2E passed in ${((Date.now() - started) / 1000).toFixed(1)}s — evidence in ${evidence}`);
