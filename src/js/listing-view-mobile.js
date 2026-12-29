/* ── Listing View Mobile — gallery, sheet modal, offer form ─────────────── */

function initListingViewMobile() {
  const root = document.querySelector('.lv-mobile');
  if (root) {
    initLvGallery(root);
    initLvReadMore(root);
    initLvOfferSheet(root);
  }

  const desktopRoot = document.querySelector('.lv-desktop');
  if (desktopRoot) initLvReadMore(desktopRoot);
}

function initLvGallery(root) {
  const gallery = root.querySelector('.lv-gallery');
  if (!gallery) return;

  const track   = gallery.querySelector('.lv-gallery__track');
  const counter = gallery.querySelector('.lv-gallery__counter');
  const slides  = gallery.querySelectorAll('.lv-gallery__slide');
  if (!track || slides.length <= 1) return;
  slides.forEach((slide, i) => {
    slide.addEventListener('focus', () => setIndex(i));
  });
  gallery.addEventListener('keydown', e => {
    if (!e.target.closest('.lv-gallery__slide') || !['ArrowLeft', 'ArrowRight'].includes(e.key)) return;
    e.preventDefault();
    slides[index + (e.key === 'ArrowRight' ? 1 : -1)]?.focus({preventScroll:true});
  });


  let index = 0;
  let startX = 0;
  let currentX = 0;
  let dragging = false;

  const total = slides.length;

  function updateCounter() {
    if (counter) {
      counter.textContent = `${toPersianNum(index + 1)} از ${toPersianNum(total)}`;
    }
  }

  function setIndex(i) {
    index = Math.max(0, Math.min(total - 1, i));
    track.style.transform = `translateX(-${index * 100}%)`;
    slides.forEach((slide, n) => slide.tabIndex = n === index ? 0 : -1);
    updateCounter();
  }

  function onTouchStart(e) {
    startX = e.touches[0].clientX;
    currentX = startX;
    dragging = true;
    track.style.transition = 'none';
  }

  function onTouchMove(e) {
    if (!dragging) return;
    currentX = e.touches[0].clientX;
    const diff = currentX - startX;
    const offset = (-index * 100) + (diff / gallery.offsetWidth * 100);
    track.style.transform = `translateX(${offset}%)`;
  }

  function onTouchEnd() {
    if (!dragging) return;
    dragging = false;
    track.style.transition = '';
    const diff = currentX - startX;
    const threshold = gallery.offsetWidth * 0.2;
    if (diff < -threshold && index < total - 1) setIndex(index + 1);
    else if (diff > threshold && index > 0) setIndex(index - 1);
    else setIndex(index);
  }

  gallery.addEventListener('touchstart', onTouchStart, { passive: true });
  gallery.addEventListener('touchmove', onTouchMove, { passive: true });
  gallery.addEventListener('touchend', onTouchEnd);
  setIndex(0);
}

let lvExpanded = false;
function initLvReadMore(root) {
  const desc = root.querySelector('.lv-desc, .lv-description');
  const btn = root.querySelector('.lv-read-more');
  if (!desc || !btn) return;
  const label = btn.querySelector('span');
  let needsToggle = false;
  function render() {
    desc.classList.toggle('is-collapsed', needsToggle && !lvExpanded);
    btn.hidden = !needsToggle;
    btn.setAttribute('aria-expanded', String(lvExpanded && needsToggle));
    (label || btn).textContent = lvExpanded ? 'نمایش کمتر' : 'مشاهده کامل توضیحات';
  }
  function measure() {
    if (!desc.clientWidth) return;
    // Measure the actual preview after layout, excluding blank paragraph gaps.
    desc.classList.add('is-collapsed');
    needsToggle = desc.scrollHeight > desc.clientHeight + 1;
    render();
  }
  btn.addEventListener('click', () => {
    const before = btn.getBoundingClientRect().top;
    lvExpanded = !lvExpanded;
    render();
    // Keep the control under the finger when a long explanation folds away.
    if (!lvExpanded && btn.getBoundingClientRect().top < before - 1) {
      window.scrollBy({top: btn.getBoundingClientRect().top - before, behavior: 'instant'});
    }
  });
  let lastWidth;
  new ResizeObserver(([entry]) => {
    if (entry.contentRect.width === lastWidth) return;
    lastWidth = entry.contentRect.width;
    measure();
  }).observe(desc);
  document.fonts.ready.then(measure);
  measure();
}

function initLvOfferSheet(root) {
  const sheet     = document.getElementById('lv-offer-sheet');
  const openBtn   = document.getElementById('lv-open-offer');
  const closeBtn  = sheet?.querySelector('.lv-sheet__close');
  const backdrop  = sheet?.querySelector('.lv-sheet__backdrop');
  if (!sheet) return;

  // باز شدن شیت یک ورودی به تاریخچه اضافه می‌کند تا دکمه Back مرورگر/گوشی
  // به جای ترک صفحه اگهی، فقط شیت را ببندد.
  let historyPushed = false;

  function hideSheet() {
    sheet.classList.remove('is-open');
    document.body.classList.remove('lv-modal-open');
  }

  function pushSheetHistory() {
    if (historyPushed) return;
    history.pushState({ lvOfferSheet: true }, '', location.href);
    historyPushed = true;
  }

  function openSheet() {
    sheet.classList.add('is-open');
    document.body.classList.add('lv-modal-open');
    pushSheetHistory();
  }

  function closeSheet() {
    if (historyPushed) {
      history.back(); // popstate ورودی تاریخچه را برمی‌دارد و شیت را می‌بندد
      return;
    }
    hideSheet();
  }

  window.addEventListener('popstate', () => {
    historyPushed = false;
    if (sheet.classList.contains('is-open')) hideSheet();
  });

  // شیت ممکن است قبل از init به صورت خودکار باز شده باشد (بازگشت با خطای اعتبارسنجی)
  if (sheet.classList.contains('is-open')) pushSheetHistory();

  openBtn?.addEventListener('click', (e) => {
    e.preventDefault();
    if (openBtn.hasAttribute('data-login-required')) {
      const appUrl = document.querySelector('meta[name="app-url"]')?.content?.replace(/\/$/, '') || '';
      window.location.href = appUrl + '/auth/login?redirect=' + encodeURIComponent(window.location.pathname + window.location.search);
      return;
    }
    openSheet();
  });

  closeBtn?.addEventListener('click', closeSheet);
  backdrop?.addEventListener('click', closeSheet);

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && sheet.classList.contains('is-open')) closeSheet();
  });

  matchMedia('(max-width: 768px)').addEventListener('change', () => {
    if (sheet.classList.contains('is-open')) closeSheet();
  });
}

function lvAmount(value, digits) {
  const ascii = value.replace(/[۰-۹٠-٩]/g, c => String(c.charCodeAt(0) & 15));
  const match = /^[ \u00a0]*([0-9]+|[0-9]{1,3}([,٬])[0-9]{3}(?:\2[0-9]{3})*)[ \u00a0]*(?:تومان)?[ \u00a0]*$/u.exec(ascii);
  if (!match) return '';
  const amount = match[1].replace(/[,٬]/g, '').replace(/^0+/, '');
  return amount.length <= digits ? amount : '';
}

// Drafts live only in this document. Never persist messages between accounts.
function initListingForm(form) {
  const fields = form.elements;
  const mode = fields.offer_type;
  const choices = form.querySelectorAll('[data-mode], .lv-offer-type');
  const item = form.querySelector('[data-item-fields], #lv-offer-item-section');
  const input = form.querySelector('[data-credit-input]');
  const limit = Number(input?.closest('fieldset').dataset.creditDigits);
  const submit = form.querySelector('[type=submit]');
  const group = fields.as_group;
  function update() {
    if (!mode) return true;
    const message = mode.value === 'message';
    const needsAmount = !message && ['pay','receive'].includes(fields.credit_direction?.value);
    const selected = form.querySelector('select[name=offer_listing_id],input[name=offer_listing_id]:checked');
    let valid = message ? !!fields.message.value.trim() : !!selected?.value;
    form.querySelectorAll('.lv-offer-item').forEach(el =>
      el.classList.toggle('is-selected', !!el.querySelector('input:checked')));
    if (input) {
      const amount = needsAmount ? lvAmount(input.value, limit) : '';
      input.closest('.lv-credit-amount').classList.toggle('is-visible', needsAmount);
      input.disabled = !needsAmount;
      if (!needsAmount) input.value = '';
      fields.credit_amount.value = amount;
      const invalid = needsAmount && !amount;
      input.setAttribute('aria-invalid', String(invalid));
      form.querySelector('.lv-credit-amount__hint').textContent = amount
        ? Number(amount).toLocaleString('fa-IR') + ' تومان'
        : limit ? 'مبلغ مثبت به تومان، حداکثر ' + toPersianNum(limit) + ' رقم' : 'ثبت اختلاف قیمت در دسترس نیست';
      valid = valid && !invalid;
    }
    submit.disabled = !valid || form.getAttribute('aria-busy') === 'true';
    return valid;
  }
  function select(type) {
    const message = type === 'message';
    mode.value = type;
    choices.forEach(btn => {
      const active = (btn.dataset.mode || btn.dataset.type) === type;
      btn.classList.toggle('active', active);
      btn.setAttribute('aria-pressed', String(active));
    });
    fields.message.required = message;
    if (group) {
      if (message) group.checked = false;
      group.disabled = message;
      group.closest('.form-check').hidden = message;
    }
    if (item) {
      item.hidden = message;
      item.querySelectorAll('input,select').forEach(el => {
        el.disabled = message;
        if (!message) return;
        if (el.type === 'radio') el.checked = el.value === 'none';
        else el.value = '';
      });
    }
    update();
  }
  if (mode) {
    choices.forEach(btn => btn.addEventListener('click', () => select(btn.dataset.mode || btn.dataset.type)));
    form.addEventListener('input', update);
    form.addEventListener('reset', () => requestAnimationFrame(() => select(mode.value)));
    form.addEventListener('change', update);
    select(mode.value);
  }
  form.addEventListener('submit', event => {
    if (event.defaultPrevented || form.getAttribute('aria-busy') === 'true' || !update()) {
      event.preventDefault();
      return;
    }
    if (mode && !acknowledged) {
      event.preventDefault();
      openTradeNote(() => { if (form.offsetWidth && !submit.disabled) form.requestSubmit(); });
      return;
    }
    form.setAttribute('aria-busy','true');
    submit.disabled = true;
  });
  window.addEventListener('pageshow', () => {
    form.removeAttribute('aria-busy');
    submit.disabled = false;
    update();
  });
}

document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('#lv-offer-form,#offer-form,#lv-report-modal form,.lv-seller-actions form,.lv-owner-mobile form').forEach(initListingForm);
  document.querySelectorAll('#lv-share-btn,#share-listing-btn').forEach(btn =>
    btn.addEventListener('click', async () => {
      try {
        if (navigator.share) await navigator.share({ title: document.title, url: location.href });
        else {
          await navigator.clipboard.writeText(location.href);
          showToast('لینک کپی شد', 'success');
        }
      } catch (error) {
        if (error.name !== 'AbortError') showToast('اشتراک‌گذاری انجام نشد. لینک صفحه را کپی کنید.', 'error');
      }
    }));
  const root = document.querySelector('.lv-mobile');
  // Back button
  root?.querySelector('.lv-gallery__btn--back')?.addEventListener('click', () => {
    if (history.length > 1) history.back();
    else window.location.href = document.querySelector('meta[name="app-url"]')?.content || '/';
  });
});
function toPersianNum(n) {
  return String(n).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);
}

/* ── Trade disclaimer note ──────────────────────────────────────────────── */

let tradeNoteCallback = null;
let acknowledged = false;
function openTradeNote(onAck) {
  const modal = document.getElementById('trade-note');
  if (!modal) return;
  tradeNoteCallback = typeof onAck === 'function' ? onAck : null;
  modal.classList.add('is-open');
  document.body.classList.add('lv-modal-open');
}

function closeTradeNote() {
  const modal = document.getElementById('trade-note');
  if (!modal) return;
  modal.classList.remove('is-open');
  document.body.classList.remove('lv-modal-open');
}

function initTradeNote() {
  const modal = document.getElementById('trade-note');
  if (!modal) return;


  function cancel() {
    tradeNoteCallback = null;
    closeTradeNote();
  }
  window.addEventListener('popstate', () => { if (modal.classList.contains('is-open')) cancel(); });
  modal.addEventListener('click', e => {
    if (e.target.closest('[data-trade-note-close]')) return cancel();
    if (!e.target.closest('[data-trade-confirm]') || !modal.classList.contains('is-open')) return;
    const cb = tradeNoteCallback;
    cancel();
    if (cb) {
      acknowledged = true;
      queueMicrotask(cb);
    }
  });
  // آیکون «!» — همیشه مودال را نشان می‌دهد
  document.querySelectorAll('[data-disclaimer-open]').forEach((btn) => {
    btn.addEventListener('click', (e) => {
      e.preventDefault();
      openTradeNote();
    });
  });

  // اولین کلیک روی چت/درخواست معاوضه → اول مودال، بعد انجام عمل اصلی
  document.addEventListener('click', (e) => {
    const el = e.target.closest('[data-trade-gate]');
    if (!el || acknowledged) return;
    e.preventDefault();
    e.stopPropagation();
    openTradeNote(() => { if (el.isConnected && el.offsetWidth && !el.disabled) el.click(); });
  }, true);
}

document.addEventListener('DOMContentLoaded', initListingViewMobile);
document.addEventListener('DOMContentLoaded', initTradeNote);

/* ── Risk warning modal (زنگ خطرهای قبل از معامله) ──────────────────────── */
let riskNoteHistoryPushed = false;

function openRiskNote() {
  const modal = document.getElementById('risk-note');
  if (!modal) return;
  if (!riskNoteHistoryPushed) {
    history.pushState({ lvRiskNote: true }, '', location.href);
    riskNoteHistoryPushed = true;
  }
  modal.classList.add('is-open');
  document.body.classList.add('lv-modal-open');
}

function closeRiskNote() {
  const modal = document.getElementById('risk-note');
  if (!modal) return;
  modal.classList.remove('is-open');
  document.body.classList.remove('lv-modal-open');
  if (riskNoteHistoryPushed) {
    riskNoteHistoryPushed = false;
    history.back();
  }
}

function initRiskNote() {
  const modal = document.getElementById('risk-note');
  if (!modal) return;

  document.querySelectorAll('[data-risk-open]').forEach((btn) => {
    btn.addEventListener('click', (e) => {
      e.preventDefault();
      openRiskNote();
    });
  });

  modal.querySelectorAll('[data-risk-close]').forEach((el) => {
    el.addEventListener('click', () => closeRiskNote());
  });

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && modal.classList.contains('is-open')) closeRiskNote();
  });

  // دکمه بازگشت مرورگر فقط مودال را می‌بندد و صفحه را ترک نمی‌کند
  window.addEventListener('popstate', () => {
    riskNoteHistoryPushed = false;
    if (modal.classList.contains('is-open')) {
      modal.classList.remove('is-open');
      document.body.classList.remove('lv-modal-open');
    }
  });
}

document.addEventListener('DOMContentLoaded', initRiskNote);

document.addEventListener('DOMContentLoaded', () => {
  const bar = document.querySelector('.lv-bottom-bar');
  const html = document.documentElement;
  function geometry() {
    const rect = bar?.getBoundingClientRect();
    html.style.setProperty('--lv-action-h', Math.ceil(rect?.height || 0) + 'px');
    html.style.setProperty('--lv-view-top', (window.visualViewport?.offsetTop || 0) + 'px');
    html.style.setProperty('--lv-view-h', (window.visualViewport?.height || innerHeight) + 'px');
  }
  if (bar) new ResizeObserver(geometry).observe(bar);
  function revealField() {
    const field = document.activeElement;
    if (!field?.matches('.lv-sheet input:not([type=radio]),.lv-sheet textarea,.lv-report-modal textarea')) return;
    requestAnimationFrame(() => field.scrollIntoView({block:'center', behavior:'instant'}));
  }
  document.addEventListener('focusin', revealField);
  window.visualViewport?.addEventListener('resize', revealField);
  window.visualViewport?.addEventListener('resize', geometry);
  window.visualViewport?.addEventListener('scroll', geometry);
  window.addEventListener('resize', geometry);
  geometry();

  const main = document.querySelector('#lv-gallery-main-img');
  const thumbs = [...document.querySelectorAll('.lv-gallery-thumb')];
  thumbs.forEach((thumb, i) => {
    thumb.addEventListener('click', () => {
      main.src = thumb.querySelector('img').src;
      thumbs.forEach(other => {
        other.classList.toggle('active', other === thumb);
        other.setAttribute('aria-pressed', String(other === thumb));
      });
    });
    thumb.addEventListener('keydown', e => {
      if (!['ArrowLeft','ArrowRight'].includes(e.key)) return;
      e.preventDefault();
      const next = thumbs[i + (e.key === 'ArrowLeft' ? 1 : -1)];
      next?.focus();
      next?.click();
    });
  });
  const box = document.querySelector('#image-lightbox');
  document.querySelectorAll('#lv-gallery-main,.lv-gallery__slide').forEach(btn =>
    btn.addEventListener('click', () => {
      const image = btn.querySelector('img');
      const zoom = box.querySelector('img');
      zoom.src = image.src;
      zoom.alt = image.alt;
      box.hidden = false;
    }));
  box?.addEventListener('click', e => {
    if (e.target === box || e.target.closest('[data-lightbox-close]')) box.hidden = true;
  });

  // Synchronize only after the normal save handler acknowledges a change.
  const saves = [...document.querySelectorAll('.lv-gallery [data-save-toggle],.lv-action-row [data-save-toggle]')];
  const sync = new MutationObserver(([{target}]) => {
    const saved = target.dataset.saveToggle === 'true';
    for (const btn of saves) {
      if (btn.dataset.listingId !== target.dataset.listingId) continue;
      if (btn.dataset.saveToggle !== target.dataset.saveToggle) btn.dataset.saveToggle = target.dataset.saveToggle;
      btn.setAttribute('aria-pressed', String(saved));
      btn.setAttribute('aria-label', target.getAttribute('aria-label'));
      btn.classList.toggle('is-saved', saved);
      if (btn.closest('.lv-gallery')) btn.classList.toggle('lv-gallery__btn--saved', saved);
      btn.querySelector('i').className = saved ? 'bi bi-heart-fill' : 'bi bi-heart';
    }
  });
  for (const btn of saves) sync.observe(btn, {attributes:true, attributeFilter:['data-save-toggle']});
  document.querySelectorAll('.lv-related .lc-badges-row').forEach(row => {
    new ResizeObserver(() => {
      row.tabIndex = row.scrollWidth > row.clientWidth ? 0 : -1;
    }).observe(row);
    row.addEventListener('click', e => e.stopPropagation());
  });

  // Keep the original close handlers (including sheet and risk history).
  const selectors = '#trade-note.is-open,#risk-note.is-open,.lv-report-modal.is-open,.lv-sheet.is-open,' +
    '#image-lightbox:not([hidden]),[data-swap-offer-modal]:not([hidden]),[data-nearby-sheet]:not([hidden]),#search-modal.show,#notif-modal.show';
  let active, origin, trigger;
  const blocked = new Set();
  const focusable = () => [...active.querySelectorAll('button,a[href],input,select,textarea,[tabindex]')]
    .filter(el => el.tabIndex >= 0 && !el.disabled && el.getClientRects().length && getComputedStyle(el).visibility === 'visible');
  document.addEventListener('click', e => {
    if (!active) trigger = e.target.closest('#mobile-drawer') && e.target.closest('#mobile-search-link')
      ? document.getElementById('nav-hamburger') : e.target.closest('button,a,[tabindex]');
  }, true);
  function refresh() {
    const next = document.querySelector('#trade-note.is-open') ||
      [...document.querySelectorAll(selectors)].filter(el => el.getClientRects().length).at(-1);
    if (next === active) return;
    blocked.forEach(node => node.inert = false);
    blocked.clear();
    if (!active) origin = trigger || document.activeElement;
    active = next;
    html.classList.toggle('lv-locked', !!active);
    if (!active) {
      if (origin?.offsetWidth) origin.focus({preventScroll:true});
      trigger = null;
      return;
    }
    for (let node = active; node && node !== document.body; node = node.parentElement) {
      for (const other of node.parentElement.children) {
        if (other !== node && other instanceof HTMLElement && !other.inert && !other.matches('script,style,link')) {
          other.inert = true;
          blocked.add(other);
        }
      }
    }
    if (!active.contains(document.activeElement)) {
      const first = active.querySelector("#search-modal-input") || focusable().find(el => !el.className.includes('backdrop'));
      (first || focusable()[0])?.focus({preventScroll:true});
    }
  }
  new MutationObserver(refresh).observe(document.body, {
    attributes:true, attributeFilter:['hidden','class'], subtree:true, childList:true
  });
  matchMedia('(max-width: 768px)').addEventListener('change', () => {
    document.querySelector('#lv-offer-modal.is-open [data-offer-close]')?.click();
    document.querySelector('[data-nearby-sheet]:not([hidden]) [data-nearby-sheet-close]')?.click();
    refresh();
  });
  refresh();
  document.addEventListener('keydown', e => {
    if (!active) return;
    if (e.key === 'Escape') {
      const close = active.querySelector('[data-trade-note-close],[data-risk-close],[data-report-close],' +
        '[data-offer-close],.lv-sheet__close,[data-lightbox-close],[data-swap-offer-close],[data-nearby-sheet-close],#search-modal-close,#notif-modal-close');
      if (close) { e.preventDefault(); e.stopImmediatePropagation(); close.click(); }
      return;
    }
    if (e.key !== 'Tab') return;
    const items = focusable();
    const i = items.indexOf(document.activeElement);
    if (i === -1 || (e.shiftKey ? i === 0 : i === items.length - 1)) {
      e.preventDefault();
      items[e.shiftKey ? items.length - 1 : 0]?.focus();
    }
  }, true);
});
