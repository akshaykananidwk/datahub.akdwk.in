import { test } from 'node:test';
import assert from 'node:assert/strict';
import { parseMapsUrl, splitQuery, sanitizeMapsUrl, describePage, isGoogleHost, decodeComponent } from '../../src/lib/maps.js';

const pick = (r) => ({ isMaps: r.isMaps, kind: r.kind, query: r.query, keyword: r.keyword, location: r.location, latitude: r.latitude, longitude: r.longitude, zoom: r.zoom });

test('search URL with coordinates and zoom', () => {
  assert.deepEqual(pick(parseMapsUrl('https://www.google.com/maps/search/hotels+in+dwarka/@22.2442,68.9685,13z?entry=ttu')), {
    isMaps: true, kind: 'search', query: 'hotels in dwarka', keyword: 'hotels', location: 'dwarka', latitude: 22.2442, longitude: 68.9685, zoom: 13,
  });
});

test('search near + percent-encoding + data segment', () => {
  const r = parseMapsUrl('https://www.google.co.in/maps/search/restaurants%20near%20Ahmedabad/@23.0225,72.5714,12.5z/data=!3m1!4b1');
  assert.equal(r.kind, 'search');
  assert.equal(r.keyword, 'restaurants');
  assert.equal(r.location, 'Ahmedabad');
  assert.equal(r.zoom, 12.5);
  assert.equal(r.latitude, 23.0225);
});

test('search without coordinates', () => {
  const r = parseMapsUrl('https://www.google.com/maps/search/cafes+in+Pune');
  assert.deepEqual([r.kind, r.keyword, r.location, r.latitude, r.zoom], ['search', 'cafes', 'Pune', null, null]);
});

test('metre-based altitude leaves zoom null', () => {
  const r = parseMapsUrl('https://www.google.com/maps/search/schools/@19.07,72.87,3000m/data=!3m1!1e3');
  assert.equal(r.zoom, null);
  assert.equal(r.latitude, 19.07);
  assert.equal(r.keyword, 'schools');
  assert.equal(r.location, null);
});

test('place URL', () => {
  const r = parseMapsUrl('https://www.google.com/maps/place/The+Grand+Hotel/@22.24,68.96,17z/data=!4m6');
  assert.deepEqual([r.kind, r.query, r.keyword, r.location, r.latitude, r.longitude, r.zoom], ['place', 'The Grand Hotel', 'The Grand Hotel', null, 22.24, 68.96, 17]);
});

test('plain map view', () => {
  const r = parseMapsUrl('https://www.google.com/maps/@22.2442,-68.9685,15z');
  assert.deepEqual([r.isMaps, r.kind, r.query, r.latitude, r.longitude, r.zoom], [true, 'map', null, 22.2442, -68.9685, 15]);
});

test('bare /maps', () => {
  const r = parseMapsUrl('https://www.google.com/maps');
  assert.deepEqual([r.isMaps, r.kind, r.query], [true, 'map', null]);
});

test('?q= and ?query= forms', () => {
  let r = parseMapsUrl('https://maps.google.com/?q=hotels+in+goa');
  assert.deepEqual([r.isMaps, r.kind, r.keyword, r.location], [true, 'search', 'hotels', 'goa']);
  r = parseMapsUrl('https://www.google.com/maps/search/?api=1&query=pharmacies%20in%20Surat');
  assert.deepEqual([r.kind, r.keyword, r.location], ['search', 'pharmacies', 'Surat']);
  r = parseMapsUrl('https://maps.google.co.uk/maps?q=pubs+near+london&ll=51.5,-0.12&z=11');
  assert.deepEqual([r.keyword, r.location, r.latitude, r.longitude, r.zoom], ['pubs', 'london', 51.5, -0.12, 11]);
});

test('other Google ccTLDs', () => {
  for (const h of ['www.google.de', 'www.google.com.au', 'google.co.jp', 'maps.google.fr', 'www.google.cat']) {
    assert.equal(parseMapsUrl(`https://${h}/maps/search/bakery/`).isMaps, true, h);
  }
});

test('query that is a coordinate pair is a map view', () => {
  const r = parseMapsUrl('https://www.google.com/maps/search/22.24,68.96');
  assert.deepEqual([r.kind, r.query, r.keyword, r.latitude, r.longitude], ['map', null, null, 22.24, 68.96]);
});

test('near me is not a location', () => {
  const r = parseMapsUrl('https://www.google.com/maps/search/pizza+near+me/');
  assert.deepEqual([r.keyword, r.location], ['pizza', null]);
});

test('non-maps Google pages are not detected', () => {
  for (const u of [
    'https://www.google.com/search?q=hotels+in+dwarka&tbm=lcl',
    'https://www.google.com/search?q=hotels',
    'https://www.google.com/',
    'https://www.google.com/mapsfoo/search/x',
    'https://mail.google.com/maps/search/x',
    'https://docs.google.com/maps/search/x',
  ]) assert.equal(parseMapsUrl(u).isMaps, false, u);
});

test('look-alike and malicious hosts are rejected', () => {
  for (const u of [
    'https://google.evil.com/maps/search/hotels',
    'https://evilgoogle.com/maps/search/hotels',
    'https://www.google.com.evil.com/maps/search/hotels',
    'https://maps.google.com.attacker.net/?q=x',
    'https://www.google.co.in.example/maps',
    'https://user:pass@www.google.com/maps/search/x',
    'https://www.google.com:8443/maps/search/x',
    'ftp://www.google.com/maps/search/x',
    'javascript:alert(1)//www.google.com/maps',
    'chrome://extensions',
    'not a url',
    '',
  ]) assert.equal(parseMapsUrl(u).isMaps, false, u);
  assert.equal(parseMapsUrl(undefined).isMaps, false);
  assert.equal(parseMapsUrl('https://www.google.com/maps/search/' + 'a'.repeat(9000)).isMaps, false);
});

test('isGoogleHost', () => {
  assert.equal(isGoogleHost('www.google.com'), true);
  assert.equal(isGoogleHost('WWW.GOOGLE.CO.IN'), true);
  assert.equal(isGoogleHost('google.evil.com'), false);
  assert.equal(isGoogleHost('notgoogle.com'), false);
  assert.equal(isGoogleHost(''), false);
});

test('invalid coordinates are ignored', () => {
  const r = parseMapsUrl('https://www.google.com/maps/search/hotels/@99.5,200.1,13z');
  assert.equal(r.latitude, null);
  assert.equal(r.keyword, 'hotels');
});

test('malformed percent escapes do not throw', () => {
  const r = parseMapsUrl('https://www.google.com/maps/search/caf%E9+in+paris%zz/');
  assert.equal(r.isMaps, true);
  assert.equal(r.location?.startsWith('paris'), true);
  assert.equal(decodeComponent('a+b%20c'), 'a b c');
});

test('unicode queries', () => {
  const r = parseMapsUrl('https://www.google.com/maps/search/%E0%A4%B9%E0%A5%8B%E0%A4%9F%E0%A4%B2+in+%E0%A4%A6%E0%A5%8D%E0%A4%B5%E0%A4%BE%E0%A4%B0%E0%A4%95%E0%A4%BE/');
  assert.equal(r.keyword, 'होटल');
  assert.equal(r.location, 'द्वारका');
});

test('splitQuery', () => {
  assert.deepEqual(splitQuery('hotels in dwarka'), { keyword: 'hotels', location: 'dwarka' });
  assert.deepEqual(splitQuery('Restaurants NEAR Ahmedabad, Gujarat'), { keyword: 'Restaurants', location: 'Ahmedabad, Gujarat' });
  assert.deepEqual(splitQuery('bed and breakfast in new delhi'), { keyword: 'bed and breakfast', location: 'new delhi' });
  assert.deepEqual(splitQuery('cafes, Pune'), { keyword: 'cafes', location: 'Pune' });
  assert.deepEqual(splitQuery('  hospitals   '), { keyword: 'hospitals', location: null });
  assert.deepEqual(splitQuery('in'), { keyword: 'in', location: null });
  assert.deepEqual(splitQuery(''), { keyword: null, location: null });
  assert.deepEqual(splitQuery(null), { keyword: null, location: null });
});

test('sanitizeMapsUrl strips fragment and rejects non-maps', () => {
  assert.equal(sanitizeMapsUrl('https://www.google.com/maps/search/x/@1,2,3z?entry=ttu#frag'), 'https://www.google.com/maps/search/x/@1,2,3z?entry=ttu');
  assert.equal(sanitizeMapsUrl('https://example.com/maps/search/x'), null);
});

test('describePage', () => {
  assert.deepEqual(describePage('https://www.google.com/maps/search/hotels/'), { host: 'www.google.com', label: 'Google Maps search' });
  assert.deepEqual(describePage('https://www.google.com/maps/place/X/'), { host: 'www.google.com', label: 'Google Maps place' });
  assert.deepEqual(describePage('https://www.google.com/maps/@1,2,3z'), { host: 'www.google.com', label: 'Google Maps' });
  assert.deepEqual(describePage('https://example.com/page'), { host: 'example.com', label: 'Not a Google Maps page' });
  assert.deepEqual(describePage('chrome://newtab'), { host: null, label: 'Browser page' });
  assert.deepEqual(describePage(undefined), { host: null, label: 'Page not available' });
});
