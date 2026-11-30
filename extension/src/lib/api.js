/**
 * HTTP client for the AK DataHub Extension API v1 (docs/EXTENSION_API.md).
 *
 * - JSON envelope `{success, data}` / `{success:false, error:{code,message,...}}`
 * - `X-Extension-Version` on every request
 * - Bearer access token; expired tokens are refreshed once (single-flight,
 *   shared by concurrent callers) and the request retried once
 * - `invalid_token` / `extension_revoked` clear all tokens
 * - 426 / 429 (Retry-After) / 503 surfaced as typed errors
 * - timeouts via AbortController; network failures become code `offline`
 *
 * Tokens are never logged or included in error messages.
 *
 * @module lib/api
 */

export const API_PREFIX = '/api/v1';
export const DEFAULT_TIMEOUT_MS = 15000;
/** Refresh this many ms before the server-announced expiry. */
export const EXPIRY_SKEW_MS = 60000;

/** Error codes that mean the session is gone for good. */
const SESSION_DEAD = new Set(['invalid_token', 'extension_revoked']);

/**
 * Typed API error.
 */
export class ApiError extends Error {
  /**
   * @param {string} code    contract error code, or one of: offline, timeout, not_logged_in, bad_response, http_error
   * @param {string} message human readable
   * @param {Object} [extra]
   * @param {number} [extra.status]       HTTP status (0 for network errors)
   * @param {Object} [extra.fields]       validation_failed field errors
   * @param {string} [extra.jobUuid]      duplicate_job existing job
   * @param {string} [extra.minVersion]   upgrade_required
   * @param {string} [extra.latestVersion]upgrade_required
   * @param {number} [extra.retryAfter]   seconds (429/503)
   */
  constructor(code, message, extra = {}) {
    super(message || code);
    this.name = 'ApiError';
    this.code = code;
    this.status = extra.status ?? 0;
    this.fields = extra.fields ?? null;
    this.jobUuid = extra.jobUuid ?? null;
    this.minVersion = extra.minVersion ?? null;
    this.latestVersion = extra.latestVersion ?? null;
    this.retryAfter = extra.retryAfter ?? null;
  }

  /** True for errors where retrying later may succeed (offline, timeout, 429, 503, 5xx). */
  get retryable() {
    return ['offline', 'timeout', 'rate_limited', 'maintenance'].includes(this.code) || this.status >= 500;
  }

  /** True when the user has to sign in again. */
  get sessionEnded() {
    return SESSION_DEAD.has(this.code) || this.code === 'not_logged_in';
  }

  /** Plain, structured-clone-safe representation (for chrome.runtime messaging). */
  toJSON() {
    return {
      code: this.code, message: this.message, status: this.status, fields: this.fields,
      job_uuid: this.jobUuid, min_version: this.minVersion, latest_version: this.latestVersion,
      retry_after: this.retryAfter,
    };
  }
}

/**
 * Parses a Retry-After header (delta-seconds or HTTP-date).
 * @param {string|null} value
 * @param {number} [now] ms epoch
 * @returns {number|null} seconds, >= 0
 */
export function parseRetryAfter(value, now = Date.now()) {
  if (value == null || value === '') return null;
  const s = String(value).trim();
  if (/^\d+$/.test(s)) return Number(s);
  const t = Date.parse(s);
  if (Number.isNaN(t)) return null;
  return Math.max(0, Math.ceil((t - now) / 1000));
}

/**
 * @typedef {Object} RequestOptions
 * @property {Object} [body]          JSON body
 * @property {boolean} [auth=true]    send the bearer token
 * @property {number} [timeoutMs]
 * @property {boolean} [_retried]     internal: already retried after refresh
 */

export class ApiClient {
  /**
   * @param {string|(() => Promise<string>)} baseUrl server root (e.g. https://datahub.akdwk.in) or async getter
   * @param {import('./storage.js').Store} storage token store
   * @param {typeof fetch} [fetchImpl]
   * @param {Object} [opts]
   * @param {string} [opts.version]   extension version for X-Extension-Version
   * @param {number} [opts.timeoutMs]
   * @param {() => number} [opts.now]
   * @param {(event: {type: string, error?: ApiError}) => (void|Promise<void>)} [opts.onEvent] hook for session_ended / upgrade_required / rate_limited
   */
  constructor(baseUrl, storage, fetchImpl, opts = {}) {
    this._baseUrl = baseUrl;
    this.storage = storage;
    this.fetch = fetchImpl || ((...a) => globalThis.fetch(...a));
    this.version = opts.version || '0.0.0';
    this.timeoutMs = opts.timeoutMs || DEFAULT_TIMEOUT_MS;
    this.now = opts.now || (() => Date.now());
    this.onEvent = opts.onEvent || (() => {});
    /** @type {Promise<string>|null} in-flight refresh (single-flight) */
    this._refreshing = null;
    /** ms epoch before which requests fail fast with rate_limited */
    this.blockedUntil = 0;
  }

  /** @returns {Promise<string>} API root, e.g. https://datahub.akdwk.in/api/v1 */
  async apiRoot() {
    const base = typeof this._baseUrl === 'function' ? await this._baseUrl() : this._baseUrl;
    return String(base).replace(/\/+$/, '') + API_PREFIX;
  }

  /**
   * Low-level request without token handling.
   * @param {string} method
   * @param {string} path    e.g. "/extension/status"
   * @param {Object|undefined} body
   * @param {string|null} token
   * @param {number} timeoutMs
   * @returns {Promise<any>} envelope `data`
   */
  async _send(method, path, body, token, timeoutMs) {
    const now = this.now();
    if (this.blockedUntil > now) {
      const secs = Math.ceil((this.blockedUntil - now) / 1000);
      throw new ApiError('rate_limited', `Too many requests. Try again in ${secs}s.`, { status: 429, retryAfter: secs });
    }
    const url = (await this.apiRoot()) + path;
    const headers = { Accept: 'application/json', 'X-Extension-Version': this.version };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (token) headers.Authorization = `Bearer ${token}`;

    const ctrl = new AbortController();
    let timedOut = false;
    const timer = setTimeout(() => { timedOut = true; ctrl.abort(); }, timeoutMs);
    let res;
    let text;
    try {
      res = await this.fetch(url, {
        method,
        headers,
        body: body !== undefined ? JSON.stringify(body) : undefined,
        signal: ctrl.signal,
        credentials: 'omit',
        cache: 'no-store',
        redirect: 'error',
      });
      text = await res.text();
    } catch (e) {
      if (timedOut) throw new ApiError('timeout', 'The server did not respond in time.', { status: 0 });
      throw new ApiError('offline', 'Cannot reach the AK DataHub server.', { status: 0 });
    } finally {
      clearTimeout(timer);
    }

    let json = null;
    try {
      json = text ? JSON.parse(text) : null;
    } catch {
      json = null;
    }

    const retryAfter = parseRetryAfter(res.headers?.get?.('Retry-After') ?? null, this.now());
    if (json && json.success === true && res.ok) return json.data;

    const err = json && json.success === false && json.error ? json.error : null;
    if (!err) {
      if (res.status === 429) return this._throw(new ApiError('rate_limited', 'Too many requests.', { status: 429, retryAfter }));
      if (res.status === 503) return this._throw(new ApiError('maintenance', 'The website is being updated. Please try again shortly.', { status: 503, retryAfter }));
      if (res.ok) throw new ApiError('bad_response', 'Unexpected response from the server.', { status: res.status });
      throw new ApiError('http_error', `Server error (HTTP ${res.status}).`, { status: res.status });
    }
    let code = String(err.code || 'http_error');
    if (res.status === 426 && code === 'http_error') code = 'upgrade_required';
    return this._throw(new ApiError(code, String(err.message || code), {
      status: res.status,
      fields: err.fields || null,
      jobUuid: err.job_uuid || null,
      minVersion: err.min_version || null,
      latestVersion: err.latest_version || null,
      retryAfter,
    }));
  }

  /**
   * Applies side-effects of an error then throws it.
   * @param {ApiError} e
   */
  _throw(e) {
    if (e.code === 'rate_limited' && e.retryAfter) {
      this.blockedUntil = Math.max(this.blockedUntil, this.now() + e.retryAfter * 1000);
    }
    if (e.code === 'upgrade_required') this.onEvent({ type: 'upgrade_required', error: e });
    if (e.code === 'rate_limited') this.onEvent({ type: 'rate_limited', error: e });
    throw e;
  }

  /**
   * Ends the local session: clears tokens and notifies the owner.
   * @param {ApiError} e
   */
  async _endSession(e) {
    await this.storage.clearTokens();
    await this.onEvent({ type: 'session_ended', error: e });
  }

  /**
   * Returns a usable access token, refreshing first when it is missing
   * (e.g. after a browser restart wiped storage.session) or about to expire.
   * @returns {Promise<string>}
   */
  async _accessToken() {
    const t = await this.storage.getTokens();
    if (!t.refreshToken && !t.accessToken) throw new ApiError('not_logged_in', 'Please sign in.', { status: 401 });
    const exp = t.accessExpiresAt ? Date.parse(t.accessExpiresAt) : NaN;
    const stale = !t.accessToken || (!Number.isNaN(exp) && exp - EXPIRY_SKEW_MS <= this.now());
    if (stale && t.refreshToken) return this.refresh();
    if (!t.accessToken) throw new ApiError('not_logged_in', 'Please sign in.', { status: 401 });
    return t.accessToken;
  }

  /**
   * Rotates the refresh token. Concurrent callers share one network call,
   * so a rotated refresh token is never presented twice.
   * @returns {Promise<string>} new access token
   */
  refresh() {
    if (!this._refreshing) {
      this._refreshing = (async () => {
        const { refreshToken } = await this.storage.getTokens();
        if (!refreshToken) throw new ApiError('not_logged_in', 'Please sign in.', { status: 401 });
        try {
          const data = await this._send('POST', '/extension/auth/refresh', { refresh_token: refreshToken }, null, this.timeoutMs);
          if (!data || !data.access_token) throw new ApiError('bad_response', 'Unexpected response from the server.', { status: 200 });
          await this.storage.saveTokens(data);
          return data.access_token;
        } catch (e) {
          if (e instanceof ApiError && (SESSION_DEAD.has(e.code) || e.code === 'token_expired' || e.code === 'invalid_credentials')) {
            const ended = SESSION_DEAD.has(e.code) ? e : new ApiError('invalid_token', 'Your session has ended. Please sign in again.', { status: 401 });
            await this._endSession(ended);
            throw ended;
          }
          throw e;
        }
      })().finally(() => { this._refreshing = null; });
    }
    return this._refreshing;
  }

  /**
   * Authenticated (by default) JSON request with refresh + single retry.
   * @param {string} method
   * @param {string} path
   * @param {RequestOptions} [opts]
   * @returns {Promise<any>}
   */
  async request(method, path, opts = {}) {
    const { body, auth = true, timeoutMs = this.timeoutMs } = opts;
    if (!auth) return this._send(method, path, body, null, timeoutMs);
    if (this._refreshing) await this._refreshing.catch(() => {});
    const token = await this._accessToken();
    try {
      return await this._send(method, path, body, token, timeoutMs);
    } catch (e) {
      if (!(e instanceof ApiError)) throw e;
      if (e.code === 'token_expired' && !opts._retried) {
        const current = (await this.storage.getTokens()).accessToken;
        // Another caller may already have rotated the token.
        if (!current || current === token) await this.refresh();
        return this.request(method, path, { ...opts, _retried: true });
      }
      // Any other 401 on an authenticated call (e.g. "unauthenticated") also means the session is gone.
      const other401 = e.status === 401 && !SESSION_DEAD.has(e.code);
      if (SESSION_DEAD.has(e.code) || other401) {
        const ended = SESSION_DEAD.has(e.code) ? e : new ApiError('invalid_token', 'Your session has ended. Please sign in again.', { status: 401 });
        await this._endSession(ended);
        throw ended;
      }
      throw e;
    }
  }

  // ---------------------------------------------------------------- endpoints

  /**
   * POST /extension/auth/login. Stores tokens on success.
   * @param {string} email
   * @param {string} password  sent once, never stored
   * @param {Object} device    installation_id, name, browser, browser_version, os, extension_version
   */
  async login(email, password, device) {
    const data = await this._send('POST', '/extension/auth/login', { email, password, device }, null, this.timeoutMs);
    if (!data || !data.access_token) throw new ApiError('bad_response', 'Unexpected response from the server.', { status: 200 });
    await this.storage.saveTokens(data);
    return data;
  }

  /** POST /extension/auth/logout, then clears local tokens whatever the outcome. */
  async logout() {
    try {
      const t = await this.storage.getTokens();
      if (t.accessToken || t.refreshToken) return await this.request('POST', '/extension/auth/logout', { body: {}, timeoutMs: 8000 });
      return { logged_out: true };
    } finally {
      await this.storage.clearTokens();
    }
  }

  /** GET /extension/status (also a heartbeat). */
  status() { return this.request('GET', '/extension/status'); }

  /** GET /extension/version (no auth). */
  getVersionInfo() { return this.request('GET', '/extension/version', { auth: false }); }

  /** POST /extension/jobs */
  createJob(payload) { return this.request('POST', '/extension/jobs', { body: payload }); }

  /** GET /extension/jobs → recent jobs of this installation. */
  listJobs() { return this.request('GET', '/extension/jobs'); }

  /** GET /extension/jobs/{uuid} */
  getJob(uuid) { return this.request('GET', `/extension/jobs/${encodeURIComponent(uuid)}`); }

  /**
   * POST /extension/jobs/{uuid}/{pause|resume|cancel}
   * @param {string} uuid
   * @param {'pause'|'resume'|'cancel'} action
   */
  jobAction(uuid, action) {
    if (!['pause', 'resume', 'cancel'].includes(action)) throw new ApiError('validation_failed', 'Unknown job action.', { status: 0 });
    return this.request('POST', `/extension/jobs/${encodeURIComponent(uuid)}/${action}`, { body: {} });
  }

  /** POST /extension/logs (max 50 entries). */
  sendLogs(entries) { return this.request('POST', '/extension/logs', { body: { entries: entries.slice(0, 50) } }); }
}
