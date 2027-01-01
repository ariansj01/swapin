/* ── Listing View Mobile — gallery, read-more, share/back actions ───────── */

function manageListingDialog(panel, dismiss) {
  if (!panel) return;
  let returnTo;
  const controls = () => [...panel.querySelectorAll('button:not(:disabled), a[href], input:not(:disabled), textarea, select')]
    .filter(el => el.getClientRects().length > 0 && el.tabIndex >= 0);
  function check() {
    if (panel.classList.contains('is-open')) {
      returnTo = document.activeElement;
      controls()[0]?.focus({preventScroll:true});
    } else {
      returnTo?.focus({preventScroll:true});
      returnTo = null;
    }
  }
  new MutationObserver(check).observe(panel, {attributes:true, attributeFilter:['class']});
  if (panel.classList.contains('is-open')) check();
  panel.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
      e.preventDefault();
      e.stopPropagation();
      dismiss();
    }
    if (e.key !== 'Tab') return;
    const items = controls();
    if (document.activeElement === (e.shiftKey ? items[0] : items.at(-1))) {
      e.preventDefault();
      (e.shiftKey ? items.at(-1) : items[0])?.focus();
    }
  });
}

function initListingViewMobile() {
  const root = document.querySelector('.lv-mobile');
  if (root) {
    initLvGallery(root);
    initLvReadMore(root);
    initLvActions(root);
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

  let index = 0;
  let startX = 0;
  let currentX = 0;
  let dragging = false;

  const total = slides.length;

  function step(direction, label, icon, delta) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'lv-gallery__step lv-gallery__step--' + direction;
    button.setAttribute('aria-label', label);
    const arrow = document.createElement('i');
    arrow.className = 'bi bi-chevron-' + icon;
    arrow.setAttribute('aria-hidden', 'true');
    button.append(arrow);
    button.addEventListener('click', () => setIndex(index + delta));
    gallery.append(button);
    return button;
  }
  const prev = step('prev', 'تصویر قبلی', 'right', -1);
  const next = step('next', 'تصویر بعدی', 'left', 1);

  function updateCounter() {
    prev.setAttribute('aria-disabled', String(index === 0));
    next.setAttribute('aria-disabled', String(index === total - 1));
    slides.forEach((slide, i) => { slide.inert = i !== index; });
    if (counter) {
      counter.textContent = `${toPersianNum(index + 1)} از ${toPersianNum(total)}`;
    }
  }

  function setIndex(i) {
    index = Math.max(0, Math.min(total - 1, i));
    track.style.transform = `translateX(-${index * 100}%)`;
    updateCounter();
  }

  function onTouchStart(e) {
    if (e.touches.length !== 1 || e.target.closest('button')) {
      dragging = false;
      track.style.transition = '';
      setIndex(index);
      return;
    }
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
  gallery.addEventListener('touchcancel', () => {
    dragging = false;
    track.style.transition = '';
    setIndex(index);
  });
  gallery.tabIndex = 0;
  gallery.setAttribute('role', 'group');
  slides.forEach((slide, i) => {
    if (!slide.hasAttribute('onclick')) return;
    slide.tabIndex = 0;
    slide.setAttribute('role', 'button');
    slide.setAttribute('aria-label', 'بزرگ‌نمایی تصویر ' + toPersianNum(i + 1));
    slide.addEventListener('keydown', e => {
      if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        slide.click();
      }
    });
  });
  gallery.setAttribute('aria-label', 'تصاویر آگهی');
  counter?.setAttribute('aria-live', 'polite');
  gallery.addEventListener('keydown', e => {
    if (e.target !== gallery || !['ArrowLeft','ArrowRight'].includes(e.key)) return;
    e.preventDefault();
    setIndex(index + (e.key === 'ArrowLeft' ? 1 : -1));
  });

  updateCounter();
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

function initLvActions(root) {
  // Share button
  const shareBtn = root.querySelector('#lv-share-btn');
  shareBtn?.addEventListener('click', () => {
    const title = shareBtn.dataset.title || '';
    if (navigator.share) {
      navigator.share({ title, url: location.href }).catch(() => {});
    } else {
      navigator.clipboard.writeText(location.href).then(() => showToast('لینک کپی شد!', 'success'));
    }
  });

  // Back button
  root.querySelector('.lv-gallery__btn--back')?.addEventListener('click', () => {
    if (history.length > 1) history.back();
    else window.location.href = document.querySelector('meta[name="app-url"]')?.content || '/';
  });
}

function toPersianNum(n) {
  return String(n).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);
}

/* ── Trade disclaimer note ──────────────────────────────────────────────── */
const TRADE_NOTE_KEY = 'swapin_trade_note_ack';
let tradeNoteCallback = null;

let acknowledgedForPage = false;
function tradeNoteAcknowledged() {
  if (acknowledgedForPage) return true;
  try { return localStorage.getItem(TRADE_NOTE_KEY) === '1'; } catch (_) { return false; }
}

function openTradeNote(onAck) {
  const modal = document.getElementById('trade-note');
  if (!modal || modal.classList.contains('is-open')) return;
  tradeNoteCallback = typeof onAck === 'function' ? onAck : null;
  modal.classList.add('is-open');
  document.body.classList.add('lv-modal-open');
}

function closeTradeNote() {
  tradeNoteCallback = null;
  const modal = document.getElementById('trade-note');
  if (!modal) return;
  modal.classList.remove('is-open');
  document.body.classList.remove('lv-modal-open');
}

function initTradeNote() {
  const modal = document.getElementById('trade-note');
  if (!modal) return;

  manageListingDialog(modal, closeTradeNote);
  window.addEventListener('pagehide', closeTradeNote);
  modal.addEventListener('click', (e) => {
    if (!modal.classList.contains('is-open')) return;
    if (e.target.closest('[data-trade-note-close]')) return closeTradeNote();
    if (!e.target.closest('[data-trade-note-confirm]')) return;
    const cb = tradeNoteCallback;
    closeTradeNote();
    if (cb) {
      acknowledgedForPage = true;
      try { localStorage.setItem(TRADE_NOTE_KEY, '1'); } catch (_) {}
      cb();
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
    if (!el || tradeNoteAcknowledged()) return;
    e.preventDefault();
    e.stopPropagation();
    openTradeNote(() => el.click());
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

  manageListingDialog(modal, closeRiskNote);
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
