const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function worker(entry) {
  const listeners = {};
  const cache = new Map();
  const calls = [];
  let online = true;
  const key = (req) => typeof req === 'string' ? req : req.url;
  const caches = {
    open: async () => ({
      put: async (req, res) => cache.set(key(req), res),
      addAll: async () => {},
      keys: async () => [],
      delete: async (req) => cache.delete(key(req)),
    }),
    match: async (req) => cache.get(key(req)),
    keys: async () => [],
    delete: async () => true,
  };
  const self = {
    addEventListener: (name, fn) => { listeners[name] = fn; },
    skipWaiting: () => {},
    clients: { claim: () => {} },
  };
  const context = {
    self, caches, URL, Promise,
    location: { origin: 'https://swaapin.ir' },
    console: { debug: () => {} },
    importScripts: () => {},
    fetch: async (req, options) => {
      calls.push({ url: key(req), cache: options?.cache || '' });
      if (!online) throw new Error('offline');
      return { status: 200, value: 'fresh', headers: new Headers(), clone() { return this; } };
    },
  };
  vm.runInNewContext(fs.readFileSync('sw-core.js', 'utf8'), context);
  vm.runInNewContext(fs.readFileSync(entry, 'utf8'), context);
  return {
    self, cache, calls,
    offline: () => { online = false; },
    request: (path, mode = 'same-origin') => ({
      url: `https://swaapin.ir${path}`, method: 'GET', mode,
    }),
    dispatch: async (req) => {
      let response;
      listeners.fetch({ request: req, respondWith: (p) => { response = p; } });
      return response && await response;
    },
  };
}

async function main() {
  for (const entry of ['sw.js', 'sw-android.js', 'sw-ios.js']) {
    const w = worker(entry);
    const css = w.request('/src/css/main.css?v=release-2');
    w.cache.set(css.url, { status: 200, value: 'stale' });
    assert.equal((await w.dispatch(css)).value, 'fresh', `${entry}: CSS must revalidate`);
    assert.equal(w.calls.at(-1).cache, 'no-cache', `${entry}: HTTP cache must revalidate`);
    w.offline();
    assert.equal((await w.dispatch(css)).value, 'fresh', `${entry}: updated offline CSS fallback`);

    for (const path of ['/api/v1/user', '/meta/base/api/dashboard/1', '/trades', '/orders/1',
      '/auth/login', '/my', '/my.php', '/listings/offers', '/listings/saved.php', '/profile', '/chat']) {
      assert.equal(await w.dispatch(w.request(path, 'navigate')), undefined,
        `${entry}: private route must bypass the service worker: ${path}`);
    }
    const legacy = w.request('/', 'navigate');
    w.cache.set(legacy.url, {status:200, headers:new Headers({'Cache-Control':'private, no-store'})});
    w.cache.set('/offline.html', {value:'offline'});
    assert.equal((await w.dispatch(legacy)).value, 'offline', 'do not replay a private page after logout');
    assert.equal(w.self.SwaapinSWCore.isAdminRoute(new URL('https://swaapin.ir/iran/electronics')), false);
  }

  const ios = worker('sw-ios.js');
  const home = ios.request('/', 'navigate');
  ios.cache.set(home.url, { status: 200, value: 'stale' });
  assert.equal((await ios.dispatch(home)).value, 'fresh', 'iOS navigation must use the network first');

  const nginx = fs.readFileSync('ops/nginx/swaapin.ir.conf', 'utf8');
  assert.match(nginx, /location ~\* \^\/sw.*?Cache-Control "no-cache, no-store, must-revalidate"/s);
  assert.match(nginx, /location ~\* \\.\(\?:css\|js\|mjs\).*?max-age=0, must-revalidate/s);
  assert.match(fs.readFileSync('includes/admin_layout.php', 'utf8'), /main\.css\?v=\{\$mainCssV\}/);
  assert.match(fs.readFileSync('src/js/pwa/pwa-core.js', 'utf8'), /updateViaCache:\s*'none'/);
  console.log('PASS PWA cache contract: fresh assets, offline fallback, private bypass, iOS update');
}

main().catch((error) => { console.error(error); process.exitCode = 1; });
