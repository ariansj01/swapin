'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync(require('node:path').join(__dirname, '../src/js/behavior.js'), 'utf8');

function run({ search, pageClass, visible = true, fallback = false, interactive = '', position = 1, serverRecorded = false }) {
  const listeners = {};
  const sent = [];
  const observers = [];
  const card = {
    closest(selector) {
      if (selector === '.all-listings-grid') return {};
      if (selector === '.fallback-listings') return fallback ? {} : null;
      return null;
    },
    getAttribute(name) {
      return name === 'data-listing-id' ? '42' : name === 'data-category-id' ? '7'
        : name === 'data-navigate' ? 'https://swaapin.ir/listings/42' : '';
    },
  };
  const precedingCards = Array.from({ length: position - 1 }, () => ({
    closest(selector) { return selector === '.all-listings-grid' ? {} : null; },
  }));
  const document = {
    readyState: 'complete',
    body: { classList: { contains: name => name === pageClass } },
    getElementById: () => ({ textContent: JSON.stringify({ app_url: 'https://swaapin.ir',
      search_request_id: serverRecorded ? 'a'.repeat(32) : undefined,
      search_recorded: serverRecorded }) }),
    querySelector: () => null,
    querySelectorAll: selector => selector === '.listing-card[data-listing-id]' ? [...precedingCards, card] : [],
    addEventListener: (name, callback) => { listeners[name] = callback; },
  };
  const window = {
    location: { search },
    crypto: { getRandomValues: bytes => { bytes.forEach((_, i) => { bytes[i] = i + 1; }); return bytes; } },
    IntersectionObserver: function (callback) {
      const observer = { trigger: callback, observed: [], observe(target) { this.observed.push(target); }, unobserve: () => {} };
      observers.push(observer);
      return observer;
    },
    setTimeout: () => 1,
    clearTimeout: () => {},
    addEventListener: (name, callback) => { listeners[name] = callback; },
  };
  vm.runInNewContext(source, {
    document, window, navigator: { sendBeacon: () => false },
    fetch: (_url, options) => { sent.push(JSON.parse(options.body)); return Promise.resolve(); },
    URLSearchParams,
  });
  for (const observer of observers.filter(item => item.observed.includes(card))) {
    const entry = { target: card, isIntersecting: visible, intersectionRatio: visible ? 0.6 : 0.2 };
    observer.trigger([entry]);
    observer.trigger([entry]);
  }
  const nested = interactive === 'favorite'
    ? { tagName: 'BUTTON', getAttribute: () => null }
    : interactive === 'other-link'
    ? { tagName: 'A', getAttribute: name => name === 'href' ? 'https://swaapin.ir/other' : null }
    : interactive === 'listing-link'
    ? { tagName: 'A', getAttribute: name => name === 'href' ? 'https://swaapin.ir/listings/42' : null }
    : null;
  listeners.click({ target: { closest: selector => selector === '[data-listing-id]' ? card
    : selector.startsWith('a, button') ? nested : null } });
  listeners.pagehide();
  return sent.flatMap(batch => batch.events);
}

const searched = run({ search: '?q=private+query', pageClass: 'page-listings' });
assert.deepEqual(searched.map(e => e.event_type), ['search', 'search_result_impression', 'click_listing', 'search_result_click']);
assert.equal(searched[3].object_id, 42);
assert.equal(searched[3].category_id, 7);
assert.equal('keywords' in searched[3], false);
assert.match(searched[0].meta.search_request_id, /^[a-f0-9]{32}$/);
assert.equal(searched[0].meta.search_request_id, searched[1].meta.search_request_id);
assert.equal(searched[1].meta.search_request_id, searched[3].meta.search_request_id);
assert.equal(searched[1].meta.result_position, 1);
assert.equal(searched[3].meta.result_position, 1);
console.log('PASS search, viewport impression and click share an opaque request ID without query text');

const ranked = run({ search: '?q=item', pageClass: 'page-listings', position: 3 });
assert.equal(ranked.find(e => e.event_type === 'search_result_impression').meta.result_position, 3);
assert.equal(ranked.find(e => e.event_type === 'search_result_click').meta.result_position, 3);
console.log('PASS impression and click preserve the rendered page-local rank');

const serverSearch = run({ search: '?q=item', pageClass: 'page-listings', serverRecorded: true });
assert.equal(serverSearch.some(e => e.event_type === 'search'), false);
assert.equal(serverSearch.find(e => e.event_type === 'search_result_click').meta.search_request_id, 'a'.repeat(32));
console.log('PASS server-recorded search is not duplicated by a client beacon');

const notVisible = run({ search: '?q=private+query', pageClass: 'page-listings', visible: false });
assert.equal(notVisible.some(e => e.event_type === 'search_result_impression'), false);
console.log('PASS a result outside the viewport is not counted as an impression');

const browsing = run({ search: '', pageClass: 'page-listings' });
assert.equal(browsing.some(e => e.event_type === 'search_result_click'), false);
console.log('PASS ordinary listing click is not a search result click');

const fallbackCard = run({ search: '?q=item', pageClass: 'page-listings', fallback: true });
assert.equal(fallbackCard.some(e => e.event_type === 'search_result_impression' || e.event_type === 'search_result_click'), false);
console.log('PASS fallback listings are not attributed to the primary search results');

for (const interactive of ['favorite', 'other-link']) {
  const ignored = run({ search: '?q=item', pageClass: 'page-listings', interactive });
  assert.equal(ignored.some(e => e.event_type === 'click_listing' || e.event_type === 'search_result_click'), false);
}
const listingLink = run({ search: '?q=item', pageClass: 'page-listings', interactive: 'listing-link' });
assert.equal(listingLink.some(e => e.event_type === 'search_result_click'), true);
console.log('PASS nested controls do not count as result navigation, listing links do');

const otherPage = run({ search: '?q=anything', pageClass: 'page-dashboard' });
assert.equal(otherPage.some(e => e.event_type === 'search_result_click'), false);
assert.equal(otherPage.some(e => e.event_type === 'search'), false);
console.log('PASS unrelated page query does not create search events');
