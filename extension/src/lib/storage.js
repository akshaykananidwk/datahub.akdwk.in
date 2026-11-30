/**
 * Thin, injectable wrappers over chrome.storage.
 *
 * Where things live:
 * - `session` (memory only, cleared when the browser closes): access token + expiry.
 * - `local`   (disk): refresh token, installation id, server URL, device name,
 *   cached non-secret state (user summary, status, jobs, log queue).
 * The password is never stored anywhere.
 *
 * @module lib/storage
 */

export const DEFAULT_SERVER_URL = 'https://datahub.akdwk.in';

/** Keys in storage.session. */
export const SESSION_KEYS = Object.freeze({
  accessToken: 'accessToken',
  accessExpiresAt: 'accessExpiresAt',
});

/** Keys in storage.local. */
export const LOCAL_KEYS = Object.freeze({
  serverUrl: 'serverUrl',
  deviceName: 'deviceName',
  installationId: 'installationId',
  refreshToken: 'refreshToken',
  deviceId: 'deviceId',
  user: 'user',
  status: 'status',
  version: 'version',
  connection: 'connection',
  activeJob: 'activeJob',
  recentJobs: 'recentJobs',
  lastSync: 'lastSync',
  retryAt: 'retryAt',
  logQueue: 'logQueue',
});

/**
 * @typedef {Object} StorageArea
 * @property {(keys?: string|string[]|null) => Promise<Object>} get
 * @property {(items: Object) => Promise<void>} set
 * @property {(keys: string|string[]) => Promise<void>} remove
 * @property {() => Promise<void>} clear
 */

/**
 * In-memory StorageArea (used by tests and as a fallback).
 * @param {Object} [initial]
 * @returns {StorageArea & {dump: () => Object}}
 */
export function createMemoryArea(initial = {}) {
  const data = new Map(Object.entries(initial));
  const clone = (v) => (v === undefined ? undefined : JSON.parse(JSON.stringify(v)));
  return {
    async get(keys) {
      const out = {};
      const list = keys == null ? [...data.keys()] : Array.isArray(keys) ? keys : [keys];
      for (const k of list) if (data.has(k)) out[k] = clone(data.get(k));
      return out;
    },
    async set(items) {
      for (const [k, v] of Object.entries(items)) data.set(k, clone(v));
    },
    async remove(keys) {
      for (const k of Array.isArray(keys) ? keys : [keys]) data.delete(k);
    },
    async clear() {
      data.clear();
    },
    dump() {
      return Object.fromEntries([...data.entries()].map(([k, v]) => [k, clone(v)]));
    },
  };
}

/**
 * Typed accessors over a local + session StorageArea pair.
 */
export class Store {
  /**
   * @param {{local: StorageArea, session: StorageArea}} areas
   */
  constructor({ local, session }) {
    this.local = local;
    this.session = session;
  }

  /** @param {string} key */
  async getLocal(key) {
    return (await this.local.get(key))[key];
  }

  /** @param {Object} items */
  async setLocal(items) {
    await this.local.set(items);
  }

  /** @param {string|string[]} keys */
  async removeLocal(keys) {
    await this.local.remove(keys);
  }

  /** @returns {Promise<string>} base server URL without trailing slash */
  async getServerUrl() {
    const v = await this.getLocal(LOCAL_KEYS.serverUrl);
    return normalizeServerUrl(v || DEFAULT_SERVER_URL) || DEFAULT_SERVER_URL;
  }

  /**
   * Returns the installation id, generating a UUID v4 once.
   * @returns {Promise<string>}
   */
  async getInstallationId() {
    let id = await this.getLocal(LOCAL_KEYS.installationId);
    if (!id) {
      id = uuidv4();
      await this.setLocal({ [LOCAL_KEYS.installationId]: id });
    }
    return id;
  }

  /** @returns {Promise<{accessToken: string|null, accessExpiresAt: string|null, refreshToken: string|null}>} */
  async getTokens() {
    const s = await this.session.get([SESSION_KEYS.accessToken, SESSION_KEYS.accessExpiresAt]);
    const l = await this.local.get(LOCAL_KEYS.refreshToken);
    return {
      accessToken: s[SESSION_KEYS.accessToken] || null,
      accessExpiresAt: s[SESSION_KEYS.accessExpiresAt] || null,
      refreshToken: l[LOCAL_KEYS.refreshToken] || null,
    };
  }

  /**
   * Persists a token set returned by login/refresh.
   * @param {{access_token: string, access_expires_at?: string, refresh_token?: string}} t
   */
  async saveTokens(t) {
    await this.session.set({
      [SESSION_KEYS.accessToken]: t.access_token,
      [SESSION_KEYS.accessExpiresAt]: t.access_expires_at || null,
    });
    if (t.refresh_token) await this.local.set({ [LOCAL_KEYS.refreshToken]: t.refresh_token });
  }

  /** Removes every token (memory and disk). */
  async clearTokens() {
    await this.session.remove([SESSION_KEYS.accessToken, SESSION_KEYS.accessExpiresAt]);
    await this.local.remove([LOCAL_KEYS.refreshToken]);
  }

  /** Removes tokens and all cached account state, keeping server URL, device name and installation id. */
  async clearAccount() {
    await this.clearTokens();
    await this.local.remove([
      LOCAL_KEYS.deviceId, LOCAL_KEYS.user, LOCAL_KEYS.status, LOCAL_KEYS.activeJob,
      LOCAL_KEYS.recentJobs, LOCAL_KEYS.lastSync, LOCAL_KEYS.retryAt, LOCAL_KEYS.logQueue,
    ]);
  }

  /** Wipes everything, including the installation id. */
  async clearAll() {
    await this.session.clear();
    await this.local.clear();
  }
}

/**
 * Validates and normalises a server URL: https anywhere, or http only for
 * loopback hosts (localhost, 127.0.0.1). Returns the origin (+ path prefix,
 * no trailing slash) or null when invalid.
 * @param {string} raw
 * @returns {string|null}
 */
export function normalizeServerUrl(raw) {
  let u;
  try {
    u = new URL(String(raw || '').trim());
  } catch {
    return null;
  }
  if (u.username || u.password || u.search || u.hash) return null;
  const loopback = u.hostname === 'localhost' || u.hostname === '127.0.0.1';
  if (u.protocol === 'http:' && !loopback) return null;
  if (u.protocol !== 'https:' && u.protocol !== 'http:') return null;
  const path = u.pathname.replace(/\/+$/, '');
  return `${u.protocol}//${u.host}${path}`;
}

/**
 * The host-permission match pattern needed for a server URL.
 * @param {string} serverUrl normalised server URL
 * @returns {string} e.g. "https://example.com/*" or "http://127.0.0.1/*"
 */
export function originPattern(serverUrl) {
  const u = new URL(serverUrl);
  return `${u.protocol}//${u.hostname}/*`;
}

/**
 * RFC 4122 v4 UUID using crypto.getRandomValues.
 * @returns {string}
 */
export function uuidv4() {
  if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();
  const b = new Uint8Array(16);
  globalThis.crypto.getRandomValues(b);
  b[6] = (b[6] & 0x0f) | 0x40;
  b[8] = (b[8] & 0x3f) | 0x80;
  const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('');
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

/**
 * Store backed by the real chrome.storage areas.
 * @returns {Store}
 */
export function chromeStore() {
  return new Store({ local: chrome.storage.local, session: chrome.storage.session });
}
