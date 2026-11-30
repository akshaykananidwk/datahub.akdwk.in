/**
 * Page → service-worker messaging helper used by the popup and options page.
 * @module lib/messaging
 */

/** Error returned by the service worker. */
export class WorkerError extends Error {
  /**
   * @param {{code: string, message: string, fields?: Object, job_uuid?: string, min_version?: string, latest_version?: string, retry_after?: number}} e
   * @param {Object|null} state view state at the time of the error
   */
  constructor(e, state = null) {
    super(e?.message || 'Unexpected error.');
    this.name = 'WorkerError';
    this.code = e?.code || 'internal';
    this.fields = e?.fields || null;
    this.retryAfter = e?.retry_after || null;
    this.detail = e || {};
    this.state = state;
  }
}

/**
 * Sends a typed message to the service worker and unwraps `{ok, data}`.
 * @param {string} type
 * @param {Object} [payload]
 * @returns {Promise<any>}
 */
export async function send(type, payload = {}) {
  let res;
  try {
    res = await chrome.runtime.sendMessage({ type, ...payload });
  } catch (e) {
    throw new WorkerError({ code: 'internal', message: 'The extension background is restarting. Please try again.' });
  }
  if (!res) throw new WorkerError({ code: 'internal', message: 'No response from the extension background.' });
  if (!res.ok) throw new WorkerError(res.error, res.state || null);
  return res.data;
}

/**
 * Human-readable text for an error code.
 * @param {WorkerError|{code: string, message?: string}} e
 * @returns {string}
 */
export function errorText(e) {
  const map = {
    offline: 'Cannot reach the AK DataHub server. Check your connection — the extension will retry automatically.',
    timeout: 'The server did not respond in time. The extension will retry automatically.',
    invalid_credentials: 'Incorrect email or password.',
    invalid_token: 'Your session has ended. Please sign in again.',
    not_logged_in: 'Please sign in.',
    extension_revoked: 'Access for this browser was revoked by an administrator.',
    forbidden: 'Your account does not have permission for this action.',
    upgrade_required: 'This extension version is no longer supported. Please update.',
    maintenance: 'The website is being updated. Please try again shortly.',
    provider_not_configured: 'Live Mode is not configured on the server (no Google Places key).',
    permission_required: 'Allow access to this server first.',
  };
  if (e?.code === 'rate_limited') {
    const s = e.retryAfter || e.retry_after;
    return s ? `Too many requests. Try again in ${s}s.` : 'Too many requests. Please wait a moment.';
  }
  return map[e?.code] || e?.message || 'Something went wrong.';
}
