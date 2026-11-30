import { test } from 'node:test';
import assert from 'node:assert/strict';
import { badgeFor, isTerminal, jobProgress, matchCategory, sanitizeLogEntry, timeAgo, BADGE_COLORS } from '../../src/lib/jobs.js';
import { Store, createMemoryArea, normalizeServerUrl, originPattern, uuidv4, DEFAULT_SERVER_URL } from '../../src/lib/storage.js';

test('job status helpers', () => {
  assert.equal(isTerminal('completed'), true);
  assert.equal(isTerminal('CANCELLED'), true);
  assert.equal(isTerminal('running'), false);
  assert.equal(jobProgress({ progress: 62.5 }), 62.5);
  assert.equal(jobProgress({ total: 40, processed: 10 }), 25);
  assert.equal(jobProgress({ status: 'completed', progress: 98 }), 100);
  assert.equal(jobProgress({ progress: 140 }), 100);
  assert.equal(jobProgress(null), 0);
});

test('badgeFor', () => {
  assert.deepEqual(badgeFor({ status: 'running', progress: 62.5, data_type: 'DEMO' }, 'connected'), { text: '62%', color: BADGE_COLORS.running, title: 'AK DataHub — 62% (DEMO data)' });
  assert.equal(badgeFor({ status: 'completed', progress: 100 }, 'connected').color, BADGE_COLORS.completed);
  assert.equal(badgeFor({ status: 'completed', progress: 100 }, 'connected').text, '100%');
  assert.deepEqual([badgeFor({ status: 'failed' }, 'connected').text, badgeFor({ status: 'failed' }, 'connected').color], ['!', BADGE_COLORS.error]);
  assert.equal(badgeFor({ status: 'running', progress: 10 }, 'offline').color, BADGE_COLORS.error);
  assert.equal(badgeFor({ status: 'paused', progress: 10 }, 'connected').color, BADGE_COLORS.paused);
  assert.deepEqual([badgeFor(null, 'offline').text, badgeFor(null, 'offline').color], ['off', BADGE_COLORS.error]);
  assert.equal(badgeFor(null, 'revoked').text, '!');
  assert.equal(badgeFor(null, 'connected').text, '');
  assert.equal(badgeFor({ status: 'cancelled' }, 'connected').text, '');
});

test('matchCategory', () => {
  const cats = [{ id: 1, name: 'Hotels' }, { id: 2, name: 'Restaurants' }, { id: 3, name: 'Pharmacies' }, { id: 4, name: 'Car Dealers' }];
  assert.equal(matchCategory(cats, 'hotels')?.id, 1);
  assert.equal(matchCategory(cats, 'Hotel')?.id, 1);
  assert.equal(matchCategory(cats, 'restaurant')?.id, 2);
  assert.equal(matchCategory(cats, 'pharmacy')?.id, 3);
  assert.equal(matchCategory(cats, 'car dealers')?.id, 4);
  assert.equal(matchCategory(cats, 'schools'), null);
  assert.equal(matchCategory(cats, ''), null);
  assert.equal(matchCategory(null, 'hotels'), null);
});

test('sanitizeLogEntry strips tokens, emails, urls and long numbers', () => {
  const e = sanitizeLogEntry({ level: 'debug', event: 'Login Failed!', message: 'user a.b@example.com token akdx_abc123 Bearer xyz https://www.google.com/maps/search/x phone 9876543210' });
  assert.equal(e.level, 'info');
  assert.equal(e.event, 'login_failed_');
  assert.ok(!e.message.includes('example.com'));
  assert.ok(!e.message.includes('akdx_'));
  assert.ok(!e.message.includes('xyz'));
  assert.ok(!e.message.includes('google'));
  assert.ok(!e.message.includes('9876543210'));
  assert.equal(sanitizeLogEntry({ message: 'x'.repeat(1000) }).message.length, 300);
});

test('timeAgo', () => {
  const now = Date.parse('2026-11-30T10:00:00Z');
  assert.equal(timeAgo(null, now), 'never');
  assert.equal(timeAgo(now - 3000, now), 'just now');
  assert.equal(timeAgo(now - 30000, now), '30s ago');
  assert.equal(timeAgo(now - 5 * 60000, now), '5 min ago');
  assert.equal(timeAgo(new Date(now - 2 * 3600e3).toISOString(), now), '2 h ago');
});

test('normalizeServerUrl: https anywhere, http only on loopback', () => {
  assert.equal(normalizeServerUrl('https://datahub.akdwk.in/'), 'https://datahub.akdwk.in');
  assert.equal(normalizeServerUrl(' https://example.com/sub/path/ '), 'https://example.com/sub/path');
  assert.equal(normalizeServerUrl('http://127.0.0.1:8099'), 'http://127.0.0.1:8099');
  assert.equal(normalizeServerUrl('http://localhost:8080/'), 'http://localhost:8080');
  assert.equal(normalizeServerUrl('http://example.com'), null);
  assert.equal(normalizeServerUrl('http://192.168.1.5'), null);
  assert.equal(normalizeServerUrl('ftp://example.com'), null);
  assert.equal(normalizeServerUrl('https://user:pw@example.com'), null);
  assert.equal(normalizeServerUrl('https://example.com/?x=1'), null);
  assert.equal(normalizeServerUrl('javascript:alert(1)'), null);
  assert.equal(normalizeServerUrl(''), null);
});

test('originPattern', () => {
  assert.equal(originPattern('http://127.0.0.1:8099'), 'http://127.0.0.1/*');
  assert.equal(originPattern('https://example.com/sub'), 'https://example.com/*');
});

test('Store: installation id is generated once; tokens split across areas', async () => {
  const local = createMemoryArea();
  const session = createMemoryArea();
  const s = new Store({ local, session });
  const id = await s.getInstallationId();
  assert.match(id, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
  assert.equal(await s.getInstallationId(), id);
  assert.equal(await s.getServerUrl(), DEFAULT_SERVER_URL);
  await s.saveTokens({ access_token: 'akdx_1', access_expires_at: 'x', refresh_token: 'akdy_1' });
  assert.deepEqual(session.dump(), { accessToken: 'akdx_1', accessExpiresAt: 'x' });
  assert.equal(local.dump().refreshToken, 'akdy_1');
  await s.setLocal({ user: { name: 'u' }, serverUrl: 'http://127.0.0.1:1', deviceName: 'd' });
  await s.clearAccount();
  assert.deepEqual(Object.keys(local.dump()).sort(), ['deviceName', 'installationId', 'serverUrl']);
  assert.deepEqual(session.dump(), {});
  await s.clearAll();
  assert.deepEqual(local.dump(), {});
});

test('uuidv4 fallback path', () => {
  const orig = globalThis.crypto.randomUUID;
  try {
    Object.defineProperty(globalThis.crypto, 'randomUUID', { value: undefined, configurable: true });
    assert.match(uuidv4(), /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
  } finally {
    Object.defineProperty(globalThis.crypto, 'randomUUID', { value: orig, configurable: true });
  }
});
