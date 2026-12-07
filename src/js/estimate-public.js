/**
 * سواپین — موتور تخمین عمومی (مرحله ۹): لایه‌ی کلاینت.
 *
 * فرم‌های سایت «متن آزاد» می‌گیرند، اما Pipeline تخمین «ورودی ساختاریافته» می‌خواهد.
 * این ماژول دو فاز را پشت‌سرهم انجام می‌دهد:
 *   ۱) استخراج مشخصات: POST به /api/estimate_public.php، سپس تکمیل پیام LLM از IP کاربر
 *      (با swaapinBrowserCompleteChat) و ترکیب با fallback قاعدمند سرور.
 *   ۲) تخمین: POST مشخصات ساختاریافته به /api/estimate_pipeline.php و تبدیل پاسخ به
 *      شکل استانداردی که رابط‌های کاربری مصرف می‌کنند.
 *
 * خروجی swaapinEstimatePublicFromText:
 *   { handled:false }                                       → مسیر قبلی AI ادامه یابد (هیبرید)
 *   { handled:true, ok:true, data:{...} }                   → تخمین معتبر Pipeline
 *   { handled:true, ok:false, insufficient:true, message }  → داده کافی نیست (پیام صادقانه)
 *
 * اصول: هیچ قیمت ساختگی تولید نمی‌شود؛ نبود داده ⇒ پیام صادقانه.
 * پیش‌نیاز: بارگذاری بعد از app.js (استفاده از توابع سراسری آن در زمان اجرا).
 */
(function () {
  'use strict';

  var CONDITION_ALIASES = {
    'new': 'new', 'like_new': 'like_new', 'used': 'used', 'fair': 'fair', 'poor': 'poor',
    'good': 'used', 'excellent': 'like_new', 'ok': 'fair', 'bad': 'poor'
  };

  function str(v) {
    if (v == null || typeof v === 'object') return '';
    return String(v).trim();
  }

  function num(v) {
    if (v == null || v === '') return 0;
    var s = String(v).trim();
    s = s.replace(/[۰-۹]/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'.indexOf(d); });
    s = s.replace(/[٠-٩]/g, function (d) { return '٠١٢٣٤٥٦٧٨٩'.indexOf(d); });
    s = s.replace(/[^\d.-]/g, '');
    var n = Number(s);
    return isFinite(n) ? Math.round(n) : 0;
  }

  function normCondition(v, fallback) {
    var c = str(v).toLowerCase();
    if (CONDITION_ALIASES[c]) return CONDITION_ALIASES[c];
    return fallback || 'used';
  }

  function intOrNull(v) {
    if (v == null || v === '') return null;
    var n = num(v);
    return n > 0 ? n : null;
  }

  function fmtCredit(amount) {
    if (typeof swaapinFormatCreditLocal === 'function') {
      return swaapinFormatCreditLocal(amount);
    }
    return String(amount);
  }

  /**
   * پاک‌سازی/ادغام نتیجه‌ی استخراج (AI یا fallback) به ورودی امن Pipeline.
   * نسخه‌ی کلاینتی متعادل با estimate_public_sanitize_input سمت سرور.
   */
  function sanitizeInput(raw, base) {
    raw  = (raw && typeof raw === 'object') ? raw : {};
    base = (base && typeof base === 'object') ? base : {};

    function pick(k) {
      if (k in raw && raw[k] !== '' && raw[k] != null) return raw[k];
      if (k in base && base[k] !== '' && base[k] != null) return base[k];
      return null;
    }

    var sub   = str(pick('subcategory')).toLowerCase();
    var brand = str(pick('brand')).toLowerCase().replace(/[^\p{L}\p{N}\-. ]+/gu, '').trim();
    var model = str(pick('model'));
    var cond  = normCondition(pick('condition'), 'used');

    var out = { subcategory: sub, brand: brand, model: model, condition: cond };

    var storage = intOrNull(pick('storage_gb'));
    if (storage !== null && storage >= 8 && storage <= 8192) out.storage_gb = storage;

    var ram = intOrNull(pick('ram_gb'));
    if (ram !== null && ram >= 1 && ram <= 128) out.ram_gb = ram;

    var featRaw = raw.features;
    if (featRaw && typeof featRaw === 'object' && !Array.isArray(featRaw)) {
      var feat = {};
      Object.keys(featRaw).forEach(function (k) {
        var val = str(featRaw[k]);
        if (val) feat[k] = val;
      });
      if (Object.keys(feat).length) out.features = feat;
    }

    return out;
  }

  /** تبدیل پاسخ Pipeline به شکل استاندارد UI. اگر قیمت معتبر نبود، null. */
  function normalisePipeline(data) {
    if (!data || data.ok !== true) return null;

    var mid = num(data.estimated_price);
    if (mid <= 0) return null;

    var pr = (data.price_range && typeof data.price_range === 'object') ? data.price_range : {};
    var low  = num(pr.low);
    var high = num(pr.high);
    if (low <= 0)  low  = Math.round(mid * 0.9);
    if (high <= 0) high = Math.round(mid * 1.1);
    if (low > high) { var t = low; low = high; high = t; }

    var conf = Number(data.confidence_score);
    if (!isFinite(conf) || conf < 0) conf = 0;
    if (conf > 0 && conf <= 1) conf = conf * 100; // احتیاط: اگر مقیاس ۰..۱ بود
    var confPct = Math.round(Math.max(0, Math.min(100, conf)));
    var uncertain = confPct < 60;

    var reasons = [];
    var seen = {};
    function push(list) {
      (Array.isArray(list) ? list : []).forEach(function (x) {
        var s = str(x);
        if (s && !seen[s]) { seen[s] = 1; reasons.push(s); }
      });
    }
    var samples = Number(data.sample_count) || 0;
    if (samples > 0) reasons.push('بر پایه‌ی ' + samples + ' نمونه‌ی مشابه در بازار سواپین.');
    push(data.warnings);
    push(data.limitations);
    if (reasons.length === 0) {
      reasons.push('ارزش‌گذاری بر اساس آگهی‌های تأییدشده‌ی سواپین.');
    }

    return {
      ok: true,
      value: mid,
      value_fmt: fmtCredit(mid),
      range_low: low,
      range_high: high,
      range_fmt: fmtCredit(low) + ' — ' + fmtCredit(high),
      confidence: confPct,
      uncertain: uncertain,
      reasons: reasons,
      note: uncertain
        ? 'ارزش‌گذاری با اطمینان پایین — این عدد فقط راهنمای تقریبی است.'
        : 'ارزش‌گذاری هوشمند سواپین بر اساس داده‌های بازار داخلی.',
      ai_source: 'pipeline',
      engine: 'pipeline',
      fallback: false
    };
  }

  /**
   * اجرای کامل فاز استخراج + فاز تخمین برای یک متن آزاد.
   * @param {string} appUrl
   * @param {{title:string,description?:string,condition?:string}} opts
   * @returns {Promise<{handled:boolean,ok?:boolean,data?:object,insufficient?:boolean,message?:string,input?:object}>}
   */
  async function fromText(appUrl, opts) {
    opts = opts || {};
    var title       = str(opts.title);
    var description = str(opts.description);
    var condition   = normCondition(opts.condition, 'used');

    if (title.length < 3) return { handled: false };

    var csrfHeaders = (typeof withCsrfHeaders === 'function') ? withCsrfHeaders() : {};

    // ── فاز ۱: درخواست استخراج مشخصات ──────────────────────────────────────
    var fd = new FormData();
    fd.append('title', title);
    fd.append('description', description);
    fd.append('condition', condition);
    if (typeof appendCsrf === 'function') appendCsrf(fd);

    var prep = null;
    try {
      var res = await fetch(appUrl + '/api/estimate_public.php', {
        method: 'POST',
        body: fd,
        credentials: 'same-origin',
        headers: csrfHeaders
      });
      prep = await res.json();
    } catch (_e) {
      return { handled: false };
    }

    if (!prep || prep.ok !== true || prep.type === 'disabled') {
      return { handled: false };
    }

    // تکمیل پیام استخراج از IP کاربر (سرور غالباً 403 می‌شود).
    var extracted = null;
    if (prep.type === 'client_prepare' && typeof swaapinBrowserCompleteChat === 'function') {
      try {
        var done = await swaapinBrowserCompleteChat(prep, appUrl);
        if (done && done.content && typeof swaapinExtractJsonFromText === 'function') {
          extracted = swaapinExtractJsonFromText(done.content);
        }
      } catch (_e2) {
        extracted = null;
      }
    }

    var input = sanitizeInput(extracted || {}, prep.fallback_input || {});
    var supported = Array.isArray(prep.supported) ? prep.supported : [];
    if (!input.subcategory || supported.indexOf(input.subcategory) === -1) {
      // زیردسته پشتیبانی نمی‌شود ⇒ مسیر قبلی AI (هیبرید).
      return { handled: false, extracted: input };
    }

    // ── فاز ۲: تخمین از Pipeline ───────────────────────────────────────────
    var data = null;
    try {
      var jsonHeaders = Object.assign({ 'Content-Type': 'application/json' }, csrfHeaders);
      var pres = await fetch(appUrl + '/api/estimate_pipeline.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: jsonHeaders,
        body: JSON.stringify(input)
      });
      data = await pres.json();
    } catch (_e3) {
      return { handled: false, extracted: input };
    }

    var normalised = normalisePipeline(data);
    if (normalised) {
      return { handled: true, ok: true, data: normalised, input: input };
    }

    return {
      handled: true,
      ok: false,
      insufficient: true,
      message: 'داده‌ی کافی برای تخمین دقیق این کالا در بازار سواپین موجود نیست. لطفاً مشخصات را دقیق‌تر وارد کنید.',
      input: input,
      raw: data
    };
  }

  window.swaapinEstimatePublicFromText = fromText;
  window.swaapinEstimatePublicSanitize = sanitizeInput;
})();
