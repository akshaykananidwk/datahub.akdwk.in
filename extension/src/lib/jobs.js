/**
 * Pure helpers shared by the service worker and the popup:
 * job state, badge rendering, category matching and log sanitising.
 * @module lib/jobs
 */

export const TERMINAL_STATUSES = Object.freeze(['completed', 'failed', 'cancelled']);
export const ACTIVE_STATUSES = Object.freeze(['queued', 'pending', 'running', 'paused']);

/** @param {string|null|undefined} status */
export function isTerminal(status) {
  return TERMINAL_STATUSES.includes(String(status || '').toLowerCase());
}

/**
 * Job progress clamped to 0..100 (uses `progress`, falling back to processed/total).
 * @param {Object|null} job
 * @returns {number}
 */
export function jobProgress(job) {
  if (!job) return 0;
  let p = Number(job.progress);
  if (!Number.isFinite(p)) {
    const total = Number(job.total);
    const done = Number(job.processed);
    p = total > 0 && Number.isFinite(done) ? (done / total) * 100 : 0;
  }
  if (String(job.status).toLowerCase() === 'completed') p = 100;
  return Math.max(0, Math.min(100, p));
}

export const BADGE_COLORS = Object.freeze({
  running: '#1d4ed8',
  paused: '#d97706',
  completed: '#16a34a',
  error: '#dc2626',
});

/**
 * Computes the toolbar badge for the active job and connection state.
 * @param {Object|null} job
 * @param {string} connection  connected|offline|revoked|update_required|logged_out|maintenance
 * @returns {{text: string, color: string, title: string}}
 */
export function badgeFor(job, connection) {
  if (connection === 'revoked' || connection === 'update_required') {
    return { text: '!', color: BADGE_COLORS.error, title: connection === 'revoked' ? 'AK DataHub — access revoked' : 'AK DataHub — update required' };
  }
  if (!job) {
    if (connection === 'offline') return { text: 'off', color: BADGE_COLORS.error, title: 'AK DataHub — offline' };
    return { text: '', color: BADGE_COLORS.running, title: 'AK DataHub' };
  }
  const status = String(job.status || '').toLowerCase();
  const pct = Math.floor(jobProgress(job));
  const demo = String(job.data_type || '').toUpperCase() === 'DEMO' ? ' (DEMO data)' : '';
  if (status === 'failed') return { text: '!', color: BADGE_COLORS.error, title: `AK DataHub — job failed${demo}` };
  if (status === 'cancelled') return { text: '', color: BADGE_COLORS.running, title: 'AK DataHub' };
  if (status === 'completed') return { text: '100%', color: BADGE_COLORS.completed, title: `AK DataHub — job completed${demo}` };
  if (connection === 'offline') return { text: `${pct}%`, color: BADGE_COLORS.error, title: `AK DataHub — offline, last known ${pct}%` };
  if (status === 'paused') return { text: `${pct}%`, color: BADGE_COLORS.paused, title: `AK DataHub — paused at ${pct}%${demo}` };
  return { text: `${pct}%`, color: BADGE_COLORS.running, title: `AK DataHub — ${pct}%${demo}` };
}

/**
 * Picks the category whose name best matches a keyword ("hotels" → "Hotels",
 * "hotel" → "Hotels", "restaurant" → "Restaurants"). Returns null when unsure.
 * @param {{id: number, name: string}[]} categories
 * @param {string|null} keyword
 * @returns {{id: number, name: string}|null}
 */
export function matchCategory(categories, keyword) {
  if (!Array.isArray(categories) || !keyword) return null;
  const stem = (s) => String(s).toLowerCase().trim().replace(/(ies)$/, 'y').replace(/(es|s)$/, '');
  const k = stem(keyword);
  if (!k) return null;
  let best = null;
  for (const c of categories) {
    const n = stem(c.name);
    if (n === k) return c;
    if (!best && n && (k.split(/\s+/).includes(n) || n.split(/\s+/).includes(k))) best = c;
  }
  return best;
}

const MAX_MESSAGE = 300;

/**
 * Removes anything that could be secret or personal from a log entry:
 * tokens, bearer strings, e-mail addresses, URLs and long digit runs.
 * @param {{level?: string, event?: string, message?: string}} entry
 * @returns {{level: string, event: string, message: string}}
 */
export function sanitizeLogEntry(entry) {
  const level = ['info', 'warning', 'error'].includes(entry?.level) ? entry.level : 'info';
  const event = String(entry?.event || 'event').toLowerCase().replace(/[^a-z0-9_.-]/g, '_').slice(0, 64);
  const message = String(entry?.message || '')
    .replace(/akd[xy]_[A-Za-z0-9_\-.]+/g, '[token]')
    .replace(/Bearer\s+\S+/gi, 'Bearer [token]')
    .replace(/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/gi, '[email]')
    .replace(/\bhttps?:\/\/\S+/gi, '[url]')
    .replace(/\d{7,}/g, '[number]')
    .replace(/\s+/g, ' ')
    .trim()
    .slice(0, MAX_MESSAGE);
  return { level, event, message };
}

/**
 * "just now", "5 min ago", "2 h ago", or a date.
 * @param {number|string|null} ts ms epoch or ISO string
 * @param {number} [now]
 * @returns {string}
 */
export function timeAgo(ts, now = Date.now()) {
  if (!ts) return 'never';
  const t = typeof ts === 'number' ? ts : Date.parse(ts);
  if (!Number.isFinite(t)) return 'never';
  const s = Math.max(0, Math.round((now - t) / 1000));
  if (s < 10) return 'just now';
  if (s < 60) return `${s}s ago`;
  if (s < 3600) return `${Math.floor(s / 60)} min ago`;
  if (s < 86400) return `${Math.floor(s / 3600)} h ago`;
  return new Date(t).toLocaleDateString();
}
