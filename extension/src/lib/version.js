/**
 * Minimal semantic-version helpers (MAJOR.MINOR.PATCH[-prerelease][+build]).
 * @module lib/version
 */

const SEMVER_RE = /^v?(\d+)(?:\.(\d+))?(?:\.(\d+))?(?:\.(\d+))?(?:-([0-9A-Za-z.-]+))?(?:\+[0-9A-Za-z.-]+)?$/;

/**
 * @typedef {Object} ParsedVersion
 * @property {number[]} nums  numeric core (missing parts are 0)
 * @property {string[]} pre   prerelease identifiers (empty for releases)
 */

/**
 * Parses a version string. Returns null when it is not a version.
 * @param {string} v
 * @returns {ParsedVersion|null}
 */
export function parseVersion(v) {
  const m = SEMVER_RE.exec(String(v ?? '').trim());
  if (!m) return null;
  return {
    nums: [m[1], m[2], m[3], m[4]].map((x) => (x === undefined ? 0 : Number(x))),
    pre: m[5] ? m[5].split('.') : [],
  };
}

/**
 * Compares two versions.
 * @param {string} a
 * @param {string} b
 * @returns {-1|0|1} -1 when a < b, 0 when equal, 1 when a > b.
 *   Unparseable versions sort before valid ones (two invalid ones are equal).
 */
export function compareVersions(a, b) {
  const pa = parseVersion(a);
  const pb = parseVersion(b);
  if (!pa || !pb) {
    if (!pa && !pb) return 0;
    return pa ? 1 : -1;
  }
  for (let i = 0; i < 4; i += 1) {
    if (pa.nums[i] !== pb.nums[i]) return pa.nums[i] > pb.nums[i] ? 1 : -1;
  }
  // A release is newer than any of its prereleases.
  if (pa.pre.length === 0 && pb.pre.length === 0) return 0;
  if (pa.pre.length === 0) return 1;
  if (pb.pre.length === 0) return -1;
  const n = Math.max(pa.pre.length, pb.pre.length);
  for (let i = 0; i < n; i += 1) {
    const x = pa.pre[i];
    const y = pb.pre[i];
    if (x === undefined) return -1;
    if (y === undefined) return 1;
    const xn = /^\d+$/.test(x);
    const yn = /^\d+$/.test(y);
    if (xn && yn) {
      if (Number(x) !== Number(y)) return Number(x) > Number(y) ? 1 : -1;
    } else if (xn !== yn) {
      return xn ? -1 : 1;
    } else if (x !== y) {
      return x > y ? 1 : -1;
    }
  }
  return 0;
}

/**
 * True when `latest` is strictly newer than `installed`.
 * @param {string} installed
 * @param {string|null|undefined} latest
 * @returns {boolean}
 */
export function isUpdateAvailable(installed, latest) {
  if (!latest || !parseVersion(latest)) return false;
  return compareVersions(latest, installed) > 0;
}

/**
 * True when `installed` is below `minSupported`.
 * @param {string} installed
 * @param {string|null|undefined} minSupported
 * @returns {boolean}
 */
export function isBelowMinimum(installed, minSupported) {
  if (!minSupported || !parseVersion(minSupported)) return false;
  return compareVersions(installed, minSupported) < 0;
}
