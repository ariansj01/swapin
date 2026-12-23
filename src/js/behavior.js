/*
 * رفتار کاربران — ثبت رخدادهای رفتاری (فاز ۱ سیستم هوشمند سواپین)
 *
 * - رخداد صفحه را از context سرور (یا پارامترهای URL) تشخیص می‌دهد.
 * - کلیک روی کارت/لینک آگهی را ثبت می‌کند.
 * - رخدادها را دسته‌ای و به‌صورت non-blocking به /api/track می‌فرستد.
 * - API عمومی: window.swaapinTrack(eventType, payload)
 */
(function () {
  'use strict';

  var ctx = {};
  var ctxEl = document.getElementById('swaapin-behavior-context');
  if (ctxEl) {
    try { ctx = JSON.parse(ctxEl.textContent || '{}') || {}; } catch (e) { ctx = {}; }
  }

  // غیرفعال‌سازی: پرچم جهانی یا انتخاب کاربر (opt-out)
  if (window.__SWAAPIN_TRACK_OFF) return;
  try {
    if (window.localStorage && window.localStorage.getItem('swapin_optout') === '1') return;
  } catch (e) { /* دسترسی به localStorage ممکن نیست */ }

  var metaUrl = document.querySelector('meta[name="app-url"]');
  var appUrl = ctx.app_url || (metaUrl ? metaUrl.getAttribute('content') : '') || '';
  var endpoint = appUrl + '/api/track';

  var metaCsrf = document.querySelector('meta[name="csrf-token"]');
  var csrf = metaCsrf ? (metaCsrf.getAttribute('content') || '') : '';

  var queue = [];
  var timer = null;
  var searchQuery = '';
  var isSearchPage = !!(document.body && document.body.classList.contains('page-listings'));
  if (isSearchPage) {
    try { searchQuery = (new URLSearchParams(window.location.search).get('q') || '').trim(); } catch (e) { searchQuery = ''; }
  }
  var searchRequestId = typeof ctx.search_request_id === 'string'
    && /^[a-f0-9]{32}$/.test(ctx.search_request_id) ? ctx.search_request_id : null;
  if (searchQuery && !searchRequestId && window.crypto && window.crypto.getRandomValues) {
    try {
      var bytes = new Uint8Array(16);
      window.crypto.getRandomValues(bytes);
      searchRequestId = Array.prototype.map.call(bytes, function (n) { return n.toString(16).padStart(2, '0'); }).join('');
    } catch (e) { searchRequestId = null; }
  }
  function isPrimarySearchResult(card) {
    return !!(card && card.closest && card.closest('.all-listings-grid')
      && !card.closest('.fallback-listings'));
  }
  // Position is the ordinal among primary results on this rendered page.
  // Fallback recommendations are never part of the search ranking.
  function searchResultPosition(card) {
    if (!isPrimarySearchResult(card)) return null;
    var cards = document.querySelectorAll('.listing-card[data-listing-id]');
    var position = 0;
    for (var i = 0; i < cards.length; i++) {
      if (!isPrimarySearchResult(cards[i])) continue;
      position++;
      if (cards[i] === card) return position;
    }
    return null;
  }
  function isListingNavigationClick(el, card) {
    var destination = card.getAttribute('data-navigate') || '';
    if (!destination) return false;
    var interactive = el.closest('a, button, input, select, textarea, label, [data-save-toggle], [data-bs-toggle]');
    if (!interactive) return true;
    return interactive.tagName === 'A' && interactive.getAttribute('href') === destination;
  }

  function flush() {
    if (!queue.length) return;
    var payload = { events: queue.splice(0, 25), _csrf: csrf };
    var body = JSON.stringify(payload);
    try {
      if (navigator.sendBeacon) {
        var blob = new Blob([body], { type: 'application/json' });
        if (navigator.sendBeacon(endpoint, blob)) return;
      }
    } catch (e) { /* ادامه با fetch */ }
    try {
      fetch(endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: body,
        keepalive: true,
        credentials: 'same-origin'
      });
    } catch (e) { /* نادیده */ }
  }

  function schedule() {
    if (timer) return;
    timer = window.setTimeout(function () { timer = null; flush(); }, 2500);
  }

  function track(type, data) {
    if (!type) return;
    var ev = { event_type: type };
    if (data && typeof data === 'object') {
      for (var k in data) {
        if (Object.prototype.hasOwnProperty.call(data, k)) ev[k] = data[k];
      }
      ev.event_type = type;
    }
    queue.push(ev);
    if (queue.length >= 25) {
      if (timer) { clearTimeout(timer); timer = null; }
      flush();
    } else {
      schedule();
    }
  }

  window.swaapinTrack = track;

  // ─── رخداد صفحه: از context سرور، در غیر این صورت از پارامترهای URL ───
  function pageEvent() {
    var payload = {};
    var type = searchQuery ? 'search' : (ctx.default_event || '');

    if (ctx.listing_id) {
      type = type || 'view_listing';
      payload.object_type = 'listing';
      payload.object_id = ctx.listing_id;
    }
    if (ctx.category_id) payload.category_id = ctx.category_id;
    if (ctx.brand_id) payload.brand_id = ctx.brand_id;
    if (ctx.model_id) payload.model_id = ctx.model_id;

    if (type === 'search') {
        var meta = {};
        var qs;
        try { qs = new URLSearchParams(window.location.search); } catch (e) { qs = null; }
        if (qs) {
          if (qs.get('city')) meta.city = qs.get('city');
          if (qs.get('cat')) meta.cat = qs.get('cat');
        }
        if (searchRequestId) meta.search_request_id = searchRequestId;
        if (Object.keys(meta).length) payload.meta = meta;
    } else if (!type) {
      type = 'view_page';
    }
    if (type !== 'search' || ctx.search_recorded !== true) track(type, payload);
  }

  // ─── ثبت کلیک روی کارت/لینک آگهی ───
  document.addEventListener('click', function (e) {
    var el = e.target;
    if (!el || !el.closest) return;

    var card = el.closest('[data-listing-id]');
    if (card) {
      var id = parseInt(card.getAttribute('data-listing-id') || '0', 10);
      if (id > 0) {
        // Favorite buttons and other nested controls do not navigate to the
        // listing, so they cannot count as a listing or search-result click.
        if (!isListingNavigationClick(el, card)) return;
        var catId = parseInt(card.getAttribute('data-category-id') || '0', 10);
        var payload = { object_type: 'listing', object_id: id };
        if (catId > 0) payload.category_id = catId;
        track('click_listing', payload);
        var recommendationLogId = parseInt(card.getAttribute('data-recommendation-log-id') || '0', 10);
        if (recommendationLogId > 0) {
          track('recommendation_click', {
            object_type: 'listing', object_id: id,
            meta: { recommendation_log_id: recommendationLogId }
          });
        }
        // Only a click on a listing card within a search-result page belongs
        // to the search journey. The search text is never sent with this event.
        if (searchQuery && isPrimarySearchResult(card)) {
          payload.meta = {};
          if (searchRequestId) payload.meta.search_request_id = searchRequestId;
          var clickPosition = searchResultPosition(card);
          if (clickPosition !== null) payload.meta.result_position = clickPosition;
          track('search_result_click', payload);
        }
        return;
      }
    }

    var link = el.closest('a[href*="/listings/"]');
    if (link) {
      track('click_listing', { object_type: 'listing', meta: { href: link.getAttribute('href') || '' } });
    }
  }, true);

  // A search result is counted only after at least half the actual card enters
  // the viewport. Server rendering alone is not a user-visible impression.
  function observeSearchResults() {
    if (!searchQuery || !window.IntersectionObserver || !document.querySelectorAll) return;
    var seen = {};
    var observer = new window.IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting || entry.intersectionRatio < 0.5) return;
        var card = entry.target;
        var id = parseInt(card.getAttribute('data-listing-id') || '0', 10);
        if (id <= 0 || seen[id] || !isPrimarySearchResult(card)) return;
        seen[id] = true;
        var categoryId = parseInt(card.getAttribute('data-category-id') || '0', 10);
        var event = { object_type: 'listing', object_id: id };
        if (categoryId > 0) event.category_id = categoryId;
        event.meta = {};
        if (searchRequestId) event.meta.search_request_id = searchRequestId;
        var impressionPosition = searchResultPosition(card);
        if (impressionPosition !== null) event.meta.result_position = impressionPosition;
        track('search_result_impression', event);
        observer.unobserve(card);
      });
    }, { threshold: [0.5] });
    Array.prototype.forEach.call(document.querySelectorAll('.listing-card[data-listing-id]'), function (card) {
      if (isPrimarySearchResult(card)) observer.observe(card);
    });
  }

  // Rendering a recommendation is not a viewport impression. Observe the
  // actual card, and let the server verify its session-scoped log identifier.
  function observeRecommendations() {
    if (!window.IntersectionObserver || !document.querySelectorAll) return;
    var seen = {};
    var observer = new window.IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting || entry.intersectionRatio < 0.5) return;
        var card = entry.target;
        var id = parseInt(card.getAttribute('data-listing-id') || '0', 10);
        var logId = parseInt(card.getAttribute('data-recommendation-log-id') || '0', 10);
        if (id <= 0 || logId <= 0 || seen[logId]) return;
        seen[logId] = true;
        track('recommendation_impression', {
          object_type: 'listing', object_id: id,
          meta: { recommendation_log_id: logId }
        });
        observer.unobserve(card);
      });
    }, { threshold: [0.5] });
    Array.prototype.forEach.call(document.querySelectorAll('.listing-card[data-recommendation-log-id]'), function (card) {
      observer.observe(card);
    });
  }

  // ─── ارسال باقی‌مانده هنگام ترک صفحه ───
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') flush();
  });
  window.addEventListener('pagehide', flush);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', pageEvent);
    document.addEventListener('DOMContentLoaded', observeSearchResults);
    document.addEventListener('DOMContentLoaded', observeRecommendations);
  } else {
    pageEvent();
    observeSearchResults();
    observeRecommendations();
  }
})();
