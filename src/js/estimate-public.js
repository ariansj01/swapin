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

  function intInRange(v, min, max) {
    if (v == null || v === '') return null;
    var n = num(v);
    if (!isFinite(n)) return null;
    if (n < min || n > max) return null;
    return n;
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
   * @param {object} raw      نتیجه‌ی خام (AI یا rules)
   * @param {object} base     مقادیر پایه برای پرکردن جاهای خالی
   * @param {object} fieldMap نقشه‌ی «زیردسته → فیلدهای ویژگی» از سرور (config-driven)
   */
  function sanitizeInput(raw, base, fieldMap) {
    raw  = (raw && typeof raw === 'object') ? raw : {};
    base = (base && typeof base === 'object') ? base : {};
    fieldMap = (fieldMap && typeof fieldMap === 'object') ? fieldMap : {};

    function pick(k) {
      if (k in raw && raw[k] !== '' && raw[k] != null) return raw[k];
      var rf = raw.features;
      if (rf && typeof rf === 'object' && k in rf && rf[k] !== '' && rf[k] != null) return rf[k];
      if (k in base && base[k] !== '' && base[k] != null) return base[k];
      var bf = base.features;
      if (bf && typeof bf === 'object' && k in bf && bf[k] !== '' && bf[k] != null) return bf[k];
      return null;
    }

    var sub   = str(pick('subcategory')).toLowerCase();
    var brand = str(pick('brand')).toLowerCase().replace(/[^\p{L}\p{N}\-. ]+/gu, '').trim();
    var model = str(pick('model'));
    var cond  = normCondition(pick('condition'), 'used');

    var out = { subcategory: sub, brand: brand, model: model, condition: cond };

    var storage = intInRange(pick('storage_gb'), 8, 8192);
    if (storage !== null) out.storage_gb = storage;

    var ram = intInRange(pick('ram_gb'), 1, 128);
    if (ram !== null) out.ram_gb = ram;

    var year = intInRange(pick('year'), 1350, 1420);
    if (year !== null) out.year = year;

    var yearBuilt = intInRange(pick('year_built'), 1300, 1420);
    if (yearBuilt !== null) out.year_built = yearBuilt;

    var mileage = intInRange(pick('mileage_km'), 1, 2000000);
    if (mileage !== null) out.mileage_km = mileage;

    var area = intInRange(pick('area'), 1, 100000);
    if (area !== null) out.area = area;

    var rooms = intInRange(pick('rooms'), 1, 50);
    if (rooms !== null) out.rooms = rooms;

    var floor = intInRange(pick('floor'), 0, 100);
    if (floor !== null) out.floor = floor;

    var city = str(pick('city'));
    if (city) out.city = city;

    var feat = {};
    var featRaw = raw.features;
    if (featRaw && typeof featRaw === 'object' && !Array.isArray(featRaw)) {
      Object.keys(featRaw).forEach(function (k) {
        var val = str(featRaw[k]);
        if (val) feat[k] = val;
      });
    }
    var dyn = Array.isArray(fieldMap[sub]) ? fieldMap[sub] : [];
    dyn.forEach(function (k) {
      if (feat[k] != null && str(feat[k])) return;
      var val = pick(k);
      if (val != null && str(val)) feat[k] = str(val);
    });
    ['year', 'year_built', 'mileage_km', 'area', 'rooms', 'floor', 'city'].forEach(function (k) {
      if (out[k] != null && (feat[k] == null || !str(feat[k]))) feat[k] = str(out[k]);
    });
    if (Object.keys(feat).length) out.features = feat;

    return out;
  }

  /**
   * ترجمه‌ی «کدهای فنی» موتور تخمین به جمله‌های ساده‌ی فارسی برای کاربر عادی.
   * کدهای داخلی/کالیبراسیون که برای کاربر معنا ندارند، حذف می‌شوند (رشته‌ی خالی).
   * متن‌هایی که از قبل فارسی هستند، دست‌نخورده برمی‌گردند.
   */
  function explainReason(raw) {
    var s = str(raw);
    if (!s) return '';
    if (/[\u0600-\u06FF]/.test(s)) return s;
    if (/_engine_disabled/i.test(s)) return '';

    var rules = [
      [/^low_similarity/i,            'آگهی‌های مشابه موجود شباهت کمی با کالای شما داشتند؛ نتیجه تقریبی است.'],
      [/^low_feature_match/i,         'مشخصات کالای شما با نمونه‌های بازار کاملاً منطبق نبود.'],
      [/^high_price_dispersion/i,     'پراکندگی قیمت در نمونه‌ها زیاد بود؛ بازه‌ی اعلام‌شده تقریبی است.'],
      [/^few_samples/i,               'تعداد نمونه‌های مشابه کم است؛ اطمینان کمتر است.'],
      [/^no_samples/i,                'نمونه‌ی مشابه کافی در بازار سواپین یافت نشد.'],
      [/irrelevant_samples/i,         'برخی نمونه‌های نامرتبط کنار گذاشته شدند.'],
      [/^supervisor_inactive|^ai_supervisor/i, 'بررسی هوشمند تکمیلی در این تخمین انجام نشد.'],
      [/^low_confidence_data/i,       'داده‌های موجود برای اطمینان بالا کافی نبود.'],
      [/^adjustment_failed_base_only/i, 'تعدیل قیمت اعمال نشد؛ از قیمت پایه‌ی بازار استفاده شد.'],
      [/unit_price_skipped/i,         'قیمت هر متر از نمونه‌های کافی استخراج نشد؛ از قیمت کل بازار استفاده شد.'],
      [/missing_mandatory/i,          'برخی مشخصات ضروری این دسته وارد نشده؛ نتیجه با اطمینان کمتر است.'],
      [/specialized_engine_partial/i, 'موتور تخصصی این دسته هنوز کامل نیست؛ تخمین با روش عمومی کنترل‌شده انجام شد.'],
      [/^(adjustment|pricing|trend|evaluation|external)/i, 'بخش‌هایی از تحلیل بازار کامل نبود؛ تخمین بر پایه‌ی داده‌های موجود انجام شد.'],
      [/^supervisor/i,                'بررسی تکمیلی کیفیت تخمین انجام نشد.']
    ];
    for (var i = 0; i < rules.length; i++) {
      if (rules[i][0].test(s)) return rules[i][1];
    }
    return '';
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
    if (conf > 0 && conf <= 1) conf = conf * 100;
    var confPct = Math.round(Math.max(0, Math.min(100, conf)));
    var uncertain = confPct < 60;

    var reasons = [];
    var seen = {};
    function addReason(text) {
      var s = str(text);
      if (s && !seen[s]) { seen[s] = 1; reasons.push(s); }
    }
    function addCodes(list) {
      (Array.isArray(list) ? list : []).forEach(function (x) {
        addReason(explainReason(x));
      });
    }
    var samples = Number(data.sample_count) || 0;
    if (samples > 0) addReason('بر پایه‌ی ' + samples + ' نمونه‌ی مشابه در بازار سواپین.');
    addCodes(data.warnings);
    addCodes(data.limitations);
    if (reasons.length === 0) {
      addReason('ارزش‌گذاری بر اساس آگهی‌های تأییدشده‌ی سواپین.');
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

    var input = sanitizeInput(extracted || {}, prep.fallback_input || {}, prep.fields || {});
    var supported = Array.isArray(prep.supported) ? prep.supported : [];
    if (!input.subcategory || supported.indexOf(input.subcategory) === -1) {
      return { handled: false, extracted: input };
    }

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
