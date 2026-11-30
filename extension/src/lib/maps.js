/**
 * Pure, dependency-free parser for Google Maps URLs.
 *
 * COMPLIANCE: this module only ever looks at a URL string that the browser
 * reports for the active tab (the user's own search). It never reads page
 * content and performs no network access.
 *
 * @module lib/maps
 */

/**
 * @typedef {Object} MapsContext
 * @property {boolean} isMaps        true when the URL is a Google Maps URL
 * @property {('search'|'place'|'map'|null)} kind
 * @property {string|null} query     full decoded query ("hotels in dwarka")
 * @property {string|null} keyword   business keyword ("hotels")
 * @property {string|null} location  free-text location ("dwarka")
 * @property {number|null} latitude
 * @property {number|null} longitude
 * @property {number|null} zoom
 */

/** Hostnames accepted as Google. Anchored: rejects google.evil.com, evilgoogle.com, google.com.evil.com. */
const GOOGLE_HOST_RE = /^(?:(www|maps)\.)?google\.(?:com|cat|[a-z]{2}|co\.[a-z]{2}|com\.[a-z]{2})$/;

/** Words that separate the keyword from the location in a search query. */
const SPLIT_RE = /^(.+?)\s+(?:in|near|nearby|around|at)\s+(.+)$/i;

/** Locations that do not name a place ("near me"). */
const NON_LOCATIONS = new Set(['me', 'my location', 'current location', 'here', 'you']);

/** `@lat,lng,13z` / `@lat,lng,13.5z` / `@lat,lng,1234m` (zoom unknown for metres). */
const AT_RE = /^@(-?\d{1,3}(?:\.\d+)?),(-?\d{1,3}(?:\.\d+)?)(?:,(\d{1,2}(?:\.\d+)?)z|,(\d+(?:\.\d+)?)m)?/;

/** Plain coordinate pair as a query ("22.24,68.96"). */
const COORD_PAIR_RE = /^\s*(-?\d{1,3}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/;

/** @returns {MapsContext} */
function empty() {
  return { isMaps: false, kind: null, query: null, keyword: null, location: null, latitude: null, longitude: null, zoom: null };
}

/**
 * Decodes a path segment or query value: '+' means space, then %xx.
 * Malformed escapes fall back to the raw text instead of throwing.
 * @param {string} s
 * @returns {string}
 */
export function decodeComponent(s) {
  const plus = String(s).replace(/\+/g, ' ');
  try {
    return decodeURIComponent(plus);
  } catch {
    return plus.replace(/%([0-9a-f]{2})/gi, (m, h) => {
      try { return decodeURIComponent(m); } catch { return String.fromCharCode(parseInt(h, 16)); }
    });
  }
}

/**
 * Collapses whitespace and trims. Returns null for empty strings.
 * @param {string|null|undefined} s
 * @returns {string|null}
 */
function clean(s) {
  if (s == null) return null;
  const t = String(s).replace(/[\u0000-\u001f\u007f]/g, ' ').replace(/\s+/g, ' ').trim();
  return t === '' ? null : t;
}

/**
 * Whether a hostname is a Google host that can serve Maps.
 * @param {string} hostname
 * @returns {boolean}
 */
export function isGoogleHost(hostname) {
  return GOOGLE_HOST_RE.test(String(hostname || '').toLowerCase());
}

/**
 * Splits a search query into keyword + location.
 * "hotels in dwarka" → {keyword:"hotels", location:"dwarka"};
 * "restaurants near ahmedabad" → {keyword:"restaurants", location:"ahmedabad"};
 * "cafes, Pune" → {keyword:"cafes", location:"Pune"}; "pizza near me" → location null.
 * @param {string|null} query
 * @returns {{keyword: string|null, location: string|null}}
 */
export function splitQuery(query) {
  const q = clean(query);
  if (!q) return { keyword: null, location: null };
  let keyword = q;
  let location = null;
  const m = SPLIT_RE.exec(q);
  if (m) {
    keyword = m[1];
    location = m[2];
  } else {
    const comma = q.indexOf(',');
    if (comma > 0 && comma < q.length - 1) {
      keyword = q.slice(0, comma);
      location = q.slice(comma + 1);
    }
  }
  keyword = clean(keyword);
  location = clean(location);
  if (location && NON_LOCATIONS.has(location.toLowerCase())) location = null;
  return { keyword, location };
}

/**
 * @param {string} a
 * @param {string} b
 * @returns {{latitude:number, longitude:number}|null}
 */
function coords(a, b) {
  const lat = Number(a);
  const lng = Number(b);
  if (!Number.isFinite(lat) || !Number.isFinite(lng)) return null;
  if (lat < -90 || lat > 90 || lng < -180 || lng > 180) return null;
  return { latitude: lat, longitude: lng };
}

/**
 * Parses a URL string and returns the Google Maps search context it encodes.
 * Non-Google or non-Maps URLs (including Google web search with tbm=lcl)
 * return `{isMaps:false, ...}`.
 * @param {string} rawUrl
 * @returns {MapsContext}
 */
export function parseMapsUrl(rawUrl) {
  const out = empty();
  if (typeof rawUrl !== 'string' || rawUrl.length > 8192) return out;
  let u;
  try {
    u = new URL(rawUrl);
  } catch {
    return out;
  }
  if (u.protocol !== 'https:' && u.protocol !== 'http:') return out;
  if (u.username || u.password || (u.port && u.port !== '443' && u.port !== '80')) return out;
  const host = u.hostname.toLowerCase();
  const hm = GOOGLE_HOST_RE.exec(host);
  if (!hm) return out;
  const sub = hm[1] || '';

  let segments = u.pathname.split('/').filter((s) => s !== '');
  if (segments[0] === 'maps') {
    segments = segments.slice(1);
  } else if (sub !== 'maps') {
    return out; // www.google.com/search?tbm=lcl, google.com/ etc. are not Maps
  }
  // maps.google.com/maps/..., maps.google.com/?q=..., www.google.com/maps/...
  out.isMaps = true;
  out.kind = 'map';

  // Coordinates and zoom from any "@lat,lng,zoom" segment.
  let atIndex = -1;
  for (let i = 0; i < segments.length; i += 1) {
    const m = AT_RE.exec(segments[i]);
    if (m) {
      const c = coords(m[1], m[2]);
      if (c) {
        out.latitude = c.latitude;
        out.longitude = c.longitude;
        if (m[3] !== undefined) out.zoom = Number(m[3]);
      }
      atIndex = i;
      break;
    }
  }

  let query = null;
  const head = segments[0];
  if ((head === 'search' || head === 'place') && segments.length > 1 && segments[1][0] !== '@' && atIndex !== 1) {
    query = clean(decodeComponent(segments[1]));
    out.kind = head;
  } else if (head === 'search' || head === 'place') {
    out.kind = head === 'place' ? 'place' : 'search';
  }

  const params = u.searchParams;
  const pq = clean(params.get('q')) || clean(params.get('query'));
  if (!query && pq) {
    query = pq;
    if (out.kind === 'map') out.kind = 'search';
  }

  if (out.latitude === null) {
    const ll = params.get('ll') || params.get('center');
    const m = ll ? COORD_PAIR_RE.exec(ll) : null;
    const c = m ? coords(m[1], m[2]) : null;
    if (c) {
      out.latitude = c.latitude;
      out.longitude = c.longitude;
    }
    const z = Number(params.get('z') || params.get('zoom'));
    if (c && Number.isFinite(z) && z > 0 && z <= 22) out.zoom = z;
  }

  if (query) {
    const cm = COORD_PAIR_RE.exec(query);
    if (cm && coords(cm[1], cm[2])) {
      // The "query" is just a dropped pin.
      const c = coords(cm[1], cm[2]);
      if (out.latitude === null) {
        out.latitude = c.latitude;
        out.longitude = c.longitude;
      }
      out.kind = 'map';
      return out;
    }
    out.query = query;
    if (out.kind === 'place') {
      out.keyword = query;
    } else {
      const s = splitQuery(query);
      out.keyword = s.keyword;
      out.location = s.location;
    }
  }
  return out;
}

/**
 * Returns the parts of a Maps URL that may be sent to the server
 * (protocol, host, path and query — never the fragment).
 * @param {string} rawUrl
 * @returns {string|null} null when the URL is not a Google Maps URL
 */
export function sanitizeMapsUrl(rawUrl) {
  if (!parseMapsUrl(rawUrl).isMaps) return null;
  const u = new URL(rawUrl);
  return `${u.protocol}//${u.hostname}${u.pathname}${u.search}`;
}

/**
 * A short, title-less description of the page for the popup.
 * @param {string|null|undefined} rawUrl
 * @returns {{host: string|null, label: string}}
 */
export function describePage(rawUrl) {
  if (!rawUrl) return { host: null, label: 'Page not available' };
  let u;
  try {
    u = new URL(rawUrl);
  } catch {
    return { host: null, label: 'Page not available' };
  }
  const host = u.hostname || null;
  const ctx = parseMapsUrl(rawUrl);
  if (!ctx.isMaps) {
    if (u.protocol === 'chrome:' || u.protocol === 'chrome-extension:' || u.protocol === 'about:') {
      return { host: null, label: 'Browser page' };
    }
    return { host, label: 'Not a Google Maps page' };
  }
  const labels = { search: 'Google Maps search', place: 'Google Maps place', map: 'Google Maps' };
  return { host, label: labels[ctx.kind] || 'Google Maps' };
}
