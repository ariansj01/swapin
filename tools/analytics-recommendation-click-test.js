'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../src/js/behavior.js'), 'utf8');

function run({ visible = true, navigation = true, logId = 101 } = {}) {
  const listeners = {};
  const sent = [];
  const observers = [];
  const card = {
    closest: () => null,
    getAttribute(name) {
      return name === 'data-listing-id' ? '42'
        : name === 'data-category-id' ? '7'
        : name === 'data-recommendation-log-id' ? String(logId)
        : name === 'data-navigate' ? 'https://swaapin.ir/listings/42' : '';
    },
  };
  const document = {
    readyState: 'complete',
    body: { classList: { contains: () => false } },
    getElementById: () => ({ textContent: JSON.stringify({ app_url: 'https://swaapin.ir' }) }),
    querySelector: () => null,
    querySelectorAll: selector => selector === '.listing-card[data-recommendation-log-id]' && logId > 0 ? [card] : [],
    addEventListener: (name, callback) => { listeners[name] = callback; },
  };
  const window = {
    location: { search: '' },
    IntersectionObserver: function (callback) {
      const observer = { trigger: callback, observed: [], observe(target) { this.observed.push(target); }, unobserve: () => {} };
      observers.push(observer);
      return observer;
    },
    setTimeout: () => 1, clearTimeout: () => {},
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
  const nested = navigation ? null : { tagName: 'BUTTON', getAttribute: () => null };
  listeners.click({ target: { closest: selector => selector === '[data-listing-id]' ? card
    : selector.startsWith('a, button') ? nested : null } });
  listeners.pagehide();
  return sent.flatMap(batch => batch.events);
}

const observed = run();
assert.deepEqual(observed.map(event => event.event_type), [
  'view_page', 'recommendation_impression', 'click_listing', 'recommendation_click',
]);
assert.equal(observed[1].meta.recommendation_log_id, observed[3].meta.recommendation_log_id);
assert.equal(observed[1].object_id, 42);
console.log('PASS viewport impression and navigation click share an exact recommendation row');

const outsideViewport = run({ visible: false });
assert.equal(outsideViewport.some(event => event.event_type === 'recommendation_impression'), false);
console.log('PASS offscreen render does not become an impression');

const favorite = run({ navigation: false });
assert.equal(favorite.some(event => event.event_type === 'recommendation_click'), false);
console.log('PASS nested controls do not become recommendation clicks');

const noLog = run({ logId: 0 });
assert.equal(noLog.some(event => event.event_type.startsWith('recommendation_')), false);
console.log('PASS failed logging does not create unattributed observations');
