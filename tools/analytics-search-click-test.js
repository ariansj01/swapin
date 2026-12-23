'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync(require('node:path').join(__dirname, '../src/js/behavior.js'), 'utf8');

function run({ search, pageClass }) {
  const listeners = {};
  const sent = [];
  const card = {
    getAttribute(name) {
      return name === 'data-listing-id' ? '42' : name === 'data-category-id' ? '7' : '';
    },
  };
  const document = {
    readyState: 'complete',
    body: { classList: { contains: name => name === pageClass } },
    getElementById: () => ({ textContent: '{"app_url":"https://swaapin.ir"}' }),
    querySelector: () => null,
    addEventListener: (name, callback) => { listeners[name] = callback; },
  };
  const window = {
    location: { search },
    setTimeout: () => 1,
    clearTimeout: () => {},
    addEventListener: (name, callback) => { listeners[name] = callback; },
  };
  vm.runInNewContext(source, {
    document, window, navigator: { sendBeacon: () => false },
    fetch: (_url, options) => { sent.push(JSON.parse(options.body)); return Promise.resolve(); },
    URLSearchParams,
  });
  listeners.click({ target: { closest: selector => selector === '[data-listing-id]' ? card : null } });
  listeners.pagehide();
  return sent.flatMap(batch => batch.events);
}

const searched = run({ search: '?q=private+query', pageClass: 'page-listings' });
assert.deepEqual(searched.map(e => e.event_type), ['search', 'click_listing', 'search_result_click']);
assert.equal(searched[2].object_id, 42);
assert.equal(searched[2].category_id, 7);
assert.equal('keywords' in searched[2], false);
console.log('PASS searched listing click has result attribution without query text');

const browsing = run({ search: '', pageClass: 'page-listings' });
assert.equal(browsing.some(e => e.event_type === 'search_result_click'), false);
console.log('PASS ordinary listing click is not a search result click');

const otherPage = run({ search: '?q=anything', pageClass: 'page-dashboard' });
assert.equal(otherPage.some(e => e.event_type === 'search_result_click'), false);
console.log('PASS unrelated page query does not create search result attribution');
