/* ── Listing View Mobile — gallery, sheet modal, offer form ─────────────── */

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

function initLvOfferSheet(root) {
  const sheet     = document.getElementById('lv-offer-sheet');
  const openBtn   = document.getElementById('lv-open-offer');
  const closeBtn  = sheet?.querySelector('.lv-sheet__close');
  const backdrop  = sheet?.querySelector('.lv-sheet__backdrop');
  const form      = document.getElementById('lv-offer-form');
  const submitBtn = sheet?.querySelector('.lv-sheet__submit');

  if (!sheet) return;
  manageListingDialog(sheet, closeSheet);

  const listingId = root.dataset.listingId || '';
  const storageKey = `lv_offer_${listingId}`;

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
    restoreFormState();
    updateSubmitState();
  }

  function closeSheet() {
    saveFormState();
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

  // Offer item selection
  sheet.querySelectorAll('.lv-offer-item').forEach(item => {
    item.addEventListener('click', (e) => {
      if (e.target.matches('input[type="radio"]')) return;
      const radio = item.querySelector('input[type="radio"]');
      if (radio) {
        radio.checked = true;
        selectOfferItem(radio.value);
      }
    });
  });

  sheet.querySelectorAll('.lv-offer-item__radio').forEach(radio => {
    radio.addEventListener('change', () => {
      if (radio.checked) selectOfferItem(radio.value);
    });
  });

  function selectOfferItem(id) {
    sheet.querySelectorAll('.lv-offer-item').forEach(el => {
      el.classList.toggle('is-selected', el.dataset.listingId === id);
    });
    updateSubmitState();
    saveFormState();
  }

  // Credit direction
  const creditRadios = sheet.querySelectorAll('input[name="credit_direction"]');
  const creditWrap   = sheet.querySelector('.lv-credit-amount');
  const creditInput  = sheet.querySelector('#lv-credit-amount');

  creditRadios.forEach(radio => {
    radio.addEventListener('change', () => {
      const direction = sheet.querySelector('input[name="credit_direction"]:checked')?.value;
      const show = direction === 'pay' || direction === 'receive';
      creditWrap?.classList.toggle('is-visible', show);
      if (!show && creditInput) creditInput.value = '';
      updateSubmitState();
      saveFormState();
    });
  });

  if (creditInput) {
    creditInput.addEventListener('input', () => {
      formatTomanInput(creditInput);
      updateSubmitState();
      saveFormState();
    });
  }

  // Initial submit state when first item is pre-selected
  updateSubmitState();

  const messageInput = sheet.querySelector('textarea[name="message"]');
  messageInput?.addEventListener('input', saveFormState);

  function updateSubmitState() {
    if (!submitBtn) return;
    const selected = sheet.querySelector('.lv-offer-item__radio:checked');
    const direction = sheet.querySelector('input[name="credit_direction"]:checked')?.value;
    const amountRaw = creditInput?.value.replace(/[^\d]/g, '') || '';

    let valid = !!selected;
    if (direction === 'pay' || direction === 'receive') {
      valid = valid && parseInt(amountRaw, 10) > 0;
    }
    submitBtn.disabled = !valid;
  }

  function saveFormState() {
    if (!listingId) return;
    const selected = sheet.querySelector('.lv-offer-item__radio:checked');
    const direction = sheet.querySelector('input[name="credit_direction"]:checked');
    try {
      sessionStorage.setItem(storageKey, JSON.stringify({
        listingId: selected?.value || '',
        creditDirection: direction?.value || 'none',
        creditAmount: creditInput?.value || '',
        message: messageInput?.value || '',
      }));
    } catch (_) { /* quota */ }
  }

  function restoreFormState() {
    try {
      const raw = sessionStorage.getItem(storageKey);
      if (!raw) return;
      const data = JSON.parse(raw);

      if (data.listingId) {
        const radio = sheet.querySelector(`.lv-offer-item__radio[value="${data.listingId}"]`);
        if (radio) {
          radio.checked = true;
          selectOfferItem(data.listingId);
        }
      }

      if (data.creditDirection) {
        const dirRadio = sheet.querySelector(`input[name="credit_direction"][value="${data.creditDirection}"]`);
        if (dirRadio) {
          dirRadio.checked = true;
          dirRadio.dispatchEvent(new Event('change'));
        }
      }

      if (data.creditAmount && creditInput) {
        creditInput.value = data.creditAmount;
        formatTomanInput(creditInput);
      }

      if (data.message && messageInput) messageInput.value = data.message;
    } catch (_) { /* ignore */ }

    updateSubmitState();
  }

  form?.addEventListener('submit', (e) => {
    const selected = sheet.querySelector('.lv-offer-item__radio:checked');
    if (!selected) {
      e.preventDefault();
      showToast('لطفاً یکی از کالاهای خود را انتخاب کنید', 'error');
      return;
    }

    const direction = sheet.querySelector('input[name="credit_direction"]:checked')?.value;
    const amountRaw = creditInput?.value.replace(/[^\d]/g, '') || '';
    if ((direction === 'pay' || direction === 'receive') && parseInt(amountRaw, 10) <= 0) {
      e.preventDefault();
      showToast('لطفاً مبلغ اختلاف قیمت را وارد کنید', 'error');
      return;
    }

    if (creditInput) {
      const hidden = form.querySelector('input[name="credit_amount"]');
      if (hidden) hidden.value = amountRaw;
    }

    sessionStorage.removeItem(storageKey);
    if (submitBtn) submitBtn.disabled = true;
  });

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

function formatTomanInput(input) {
  const digits = input.value.replace(/[^\d]/g, '');
  if (!digits) {
    input.value = '';
    return;
  }
  input.value = parseInt(digits, 10).toLocaleString('fa-IR') + ' تومان';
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
