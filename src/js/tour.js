/**
 * موتور تور معرفی محصول (Zero Dependency)
 * ------------------------------------------------------------------
 * یک تور گام‌به‌گام سبک برای معرفی بخش‌های داشبورد، بدون هیچ کتابخانه بیرونی.
 * استایل‌ها در src/css/tour.css قرار دارند.
 *
 * استفاده:
 *   window.SwaapinTour.start(steps)   // اجرای دستی (دکمه «راهنمای سایت»)
 *   window.SwaapinTour.stop()
 *   window.SWAAPIN_TOUR = { steps: [...], autoStart: true }  // تنظیم از سمت PHP
 *
 * ساختار هر گام:
 *   { el: 'انتخابگر' | ['انتخابگر۱','انتخابگر۲'], title, body, cta: {label, href} }
 *   el را می‌توان خالی گذاشت تا گام به صورت کارت وسط‌صفحه نمایش داده شود.
 */
(function () {
  'use strict';

  var ROOT_CLASS = 'stp-root';
  var state = null;

  function isVisible(el) {
    if (!el || !el.getBoundingClientRect) return false;
    var r = el.getBoundingClientRect();
    if (r.width <= 0 && r.height <= 0) return false;
    var cs = window.getComputedStyle(el);
    if (cs.display === 'none' || cs.visibility === 'hidden') return false;
    return true;
  }

  /** اولین المان قابل‌مشاهده از میان انتخابگرهای گام را برمی‌گرداند. */
  function resolveTarget(step) {
    if (!step || !step.el) return null;
    var selectors = Array.isArray(step.el) ? step.el : [step.el];
    for (var i = 0; i < selectors.length; i++) {
      var nodes = document.querySelectorAll(selectors[i]);
      for (var j = 0; j < nodes.length; j++) {
        if (isVisible(nodes[j])) return nodes[j];
      }
    }
    return null;
  }

  function el(tag, cls) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    return n;
  }

  function build() {
    var root = el('div', ROOT_CLASS);
    root.setAttribute('dir', 'rtl');
    root.setAttribute('role', 'dialog');
    root.setAttribute('aria-modal', 'true');
    root.setAttribute('aria-label', 'راهنمای سایت');

    var block = el('div', 'stp-block');
    var spot = el('div', 'stp-spot');
    spot.setAttribute('aria-hidden', 'true');

    var tip = el('div', 'stp-tip');
    var head = el('div', 'stp-tip__head');
    var counter = el('span', 'stp-tip__counter');
    var skip = el('button', 'stp-tip__skip');
    skip.type = 'button';
    skip.setAttribute('aria-label', 'بستن راهنما');
    skip.textContent = '×';
    head.appendChild(counter);
    head.appendChild(skip);

    var title = el('p', 'stp-tip__title');
    var body = el('p', 'stp-tip__body');
    var foot = el('div', 'stp-tip__foot');
    var dots = el('div', 'stp-tip__dots');
    var actions = el('div', 'stp-tip__actions');
    var prev = el('button', 'stp-btn stp-btn--ghost');
    prev.type = 'button';
    prev.textContent = 'قبلی';
    var next = el('button', 'stp-btn stp-btn--primary');
    next.type = 'button';
    next.textContent = 'بعدی';
    actions.appendChild(prev);
    actions.appendChild(next);
    foot.appendChild(dots);
    foot.appendChild(actions);

    tip.appendChild(head);
    tip.appendChild(title);
    tip.appendChild(body);
    tip.appendChild(foot);

    root.appendChild(block);
    root.appendChild(spot);
    root.appendChild(tip);
    document.body.appendChild(root);

    return {
      root: root, block: block, spot: spot, tip: tip,
      counter: counter, skip: skip, title: title, body: body,
      dots: dots, prev: prev, next: next,
    };
  }

  function renderDots(nodes, index, total) {
    nodes.innerHTML = '';
    for (var i = 0; i < total; i++) {
      var d = el('span', 'stp-dot' + (i === index ? ' stp-dot--active' : ''));
      nodes.appendChild(d);
    }
  }

  function placeSpot(target) {
    var s = state.nodes.spot;
    if (!target) {
      s.style.display = 'none';
      return;
    }
    var pad = 6;
    var r = target.getBoundingClientRect();
    s.style.display = 'block';
    s.style.top = (r.top - pad) + 'px';
    s.style.left = (r.left - pad) + 'px';
    s.style.width = (r.width + pad * 2) + 'px';
    s.style.height = (r.height + pad * 2) + 'px';
    s.style.borderRadius = Math.min(16, Math.max(8, r.height / 6)) + 'px';
  }

  function placeTip(target) {
    var tip = state.nodes.tip;
    var isMobile = window.innerWidth < 640 || !target;

    if (isMobile) {
      tip.style.top = '';
      tip.style.left = '';
      tip.classList.add('stp-tip--sheet');
      return;
    }

    tip.classList.remove('stp-tip--sheet');
    tip.style.visibility = 'hidden';
    tip.style.top = '0px';
    tip.style.left = '0px';

    var r = target.getBoundingClientRect();
    var t = tip.getBoundingClientRect();
    var gap = 16;
    var margin = 12;

    var top = r.bottom + gap;
    if (top + t.height > window.innerHeight - margin) {
      var above = r.top - gap - t.height;
      top = above >= margin ? above : Math.max(margin, window.innerHeight - t.height - margin);
    }

    var left = r.left + (r.width / 2) - (t.width / 2);
    left = Math.max(margin, Math.min(left, window.innerWidth - t.width - margin));

    tip.style.top = Math.round(top) + 'px';
    tip.style.left = Math.round(left) + 'px';
    tip.style.visibility = 'visible';
  }

  function reposition() {
    if (!state || state.closed) return;
    var step = state.steps[state.index];
    var target = state.target;
    placeSpot(target);
    placeTip(target);
  }

  function scheduleReposition() {
    if (state && state.raf) return;
    state.raf = window.requestAnimationFrame(function () {
      state.raf = null;
      reposition();
    });
  }

  function show(index) {
    if (!state || state.closed) return;
    var steps = state.steps;
    if (index < 0 || index >= steps.length) return finish();

    state.index = index;
    var step = steps[index];
    var target = resolveTarget(step);
    state.target = target;

    var n = state.nodes;
    n.counter.textContent = 'گام ' + (index + 1) + ' از ' + steps.length;
    n.title.textContent = step.title || '';
    n.body.textContent = step.body || '';
    n.body.style.display = step.body ? '' : 'none';
    n.prev.style.display = index === 0 ? 'none' : '';
    renderDots(n.dots, index, steps.length);

    // دکمه پایانی/فراخوان
    if (index === steps.length - 1) {
      n.next.textContent = 'فهمیدم';
      n.next.classList.add('stp-btn--wide');
    } else {
      n.next.textContent = 'بعدی';
      n.next.classList.remove('stp-btn--wide');
    }

    if (state.cta) {
      state.cta.remove();
      state.cta = null;
    }
    if (step.cta && step.cta.href) {
      var a = el('a', 'stp-tip__cta');
      a.href = step.cta.href;
      a.textContent = step.cta.label || 'ادامه';
      n.tip.insertBefore(a, n.tip.lastChild);
      state.cta = a;
    }

    if (target) {
      try {
        target.scrollIntoView({ block: 'center', behavior: 'auto' });
      } catch (e) {
        target.scrollIntoView();
      }
    }

    // پس از اسکرول، موقعیت نهایی محاسبه می‌شود
    window.requestAnimationFrame(reposition);
    window.setTimeout(reposition, 120);

    try { n.tip.focus(); } catch (e) {}
  }

  function onKey(e) {
    if (!state || state.closed) return;
    if (e.key === 'Escape') { e.preventDefault(); finish(); }
    else if (e.key === 'Enter') { e.preventDefault(); next(); }
    else if (e.key === 'ArrowLeft') { e.preventDefault(); next(); }
    else if (e.key === 'ArrowRight') { e.preventDefault(); prev(); }
  }

  function next() {
    if (!state) return;
    if (state.index >= state.steps.length - 1) return finish();
    show(state.index + 1);
  }

  function prev() {
    if (!state) return;
    if (state.index <= 0) return;
    show(state.index - 1);
  }

  function finish() {
    if (!state || state.closed) return;
    state.closed = true;
    if (state.raf) window.cancelAnimationFrame(state.raf);
    window.removeEventListener('scroll', scheduleReposition, true);
    window.removeEventListener('resize', scheduleReposition);
    document.removeEventListener('keydown', onKey);
    if (state.nodes.root.parentNode) state.nodes.root.parentNode.removeChild(state.nodes.root);
    var cb = state.onFinish;
    state = null;
    if (typeof cb === 'function') cb();
  }

  function start(steps, options) {
    if (state) finish();
    if (!Array.isArray(steps) || !steps.length) return;

    options = options || {};
    var nodes = build();
    state = {
      steps: steps,
      index: -1,
      nodes: nodes,
      target: null,
      cta: null,
      raf: null,
      closed: false,
      onFinish: options.onFinish || null,
    };

    nodes.skip.addEventListener('click', finish);
    nodes.prev.addEventListener('click', prev);
    nodes.next.addEventListener('click', next);
    nodes.block.addEventListener('click', function (e) { e.stopPropagation(); });
    nodes.tip.setAttribute('tabindex', '-1');
    window.addEventListener('scroll', scheduleReposition, true);
    window.addEventListener('resize', scheduleReposition);
    document.addEventListener('keydown', onKey);

    show(0);
  }

  function shouldAutoStart() {
    var cfg = window.SWAAPIN_TOUR;
    return !!(cfg && cfg.autoStart && Array.isArray(cfg.steps) && cfg.steps.length);
  }

  function autoStart() {
    if (!shouldAutoStart()) return;
    var cfg = window.SWAAPIN_TOUR;
    cfg.autoStart = false; // فقط یک‌بار در همین بارگذاری
    window.SwaapinTour.start(cfg.steps, { onFinish: cfg.onFinish });
  }

  window.SwaapinTour = {
    start: function (steps, options) {
      if (!steps) {
        var cfg = window.SWAAPIN_TOUR;
        steps = cfg && cfg.steps;
      }
      start(steps, options);
    },
    stop: finish,
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', autoStart);
  } else {
    autoStart();
  }
})();
