import { test } from 'node:test';
import assert from 'node:assert/strict';
import { compareVersions, parseVersion, isUpdateAvailable, isBelowMinimum } from '../../src/lib/version.js';

test('compareVersions basic ordering', () => {
  assert.equal(compareVersions('1.0.0', '1.0.0'), 0);
  assert.equal(compareVersions('1.0.1', '1.0.0'), 1);
  assert.equal(compareVersions('1.0.0', '1.0.1'), -1);
  assert.equal(compareVersions('1.10.0', '1.9.9'), 1);
  assert.equal(compareVersions('2.0.0', '10.0.0'), -1);
  assert.equal(compareVersions('1.0', '1.0.0'), 0);
  assert.equal(compareVersions('v1.2.3', '1.2.3'), 0);
  assert.equal(compareVersions('1.2.3+build.5', '1.2.3'), 0);
  assert.equal(compareVersions('1.0.0.1', '1.0.0'), 1);
});

test('prereleases', () => {
  assert.equal(compareVersions('1.0.0-beta', '1.0.0'), -1);
  assert.equal(compareVersions('1.0.0', '1.0.0-rc.1'), 1);
  assert.equal(compareVersions('1.0.0-alpha', '1.0.0-alpha.1'), -1);
  assert.equal(compareVersions('1.0.0-alpha.1', '1.0.0-alpha.beta'), -1);
  assert.equal(compareVersions('1.0.0-beta.2', '1.0.0-beta.11'), -1);
  assert.equal(compareVersions('1.0.0-rc.1', '1.0.0-beta.11'), 1);
});

test('invalid input', () => {
  assert.equal(parseVersion('abc'), null);
  assert.equal(parseVersion(''), null);
  assert.equal(compareVersions('abc', '1.0.0'), -1);
  assert.equal(compareVersions('1.0.0', null), 1);
  assert.equal(compareVersions('x', 'y'), 0);
});

test('update helpers', () => {
  assert.equal(isUpdateAvailable('1.0.0', '1.0.1'), true);
  assert.equal(isUpdateAvailable('1.0.1', '1.0.1'), false);
  assert.equal(isUpdateAvailable('1.0.1', '1.0.0'), false);
  assert.equal(isUpdateAvailable('1.0.0', null), false);
  assert.equal(isUpdateAvailable('1.0.0', 'garbage'), false);
  assert.equal(isBelowMinimum('1.0.0', '1.1.0'), true);
  assert.equal(isBelowMinimum('1.1.0', '1.1.0'), false);
  assert.equal(isBelowMinimum('1.0.0', undefined), false);
});
