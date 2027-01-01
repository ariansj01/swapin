/**
 * Swapin (سواَپین) — app.js
 * Vanilla JS — no dependencies
 */

function getCsrfToken() {
  return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

/**
 * جای‌گذاری توکن تازه در متا و همهٔ ورودی‌های مخفی فرم‌ها.
 */
function applyCsrfToken(token) {
  if (!token) return;
  const meta = document.querySelector('meta[name="csrf-token"]');
  if (meta) meta.setAttribute('content', token);
  document.querySelectorAll('input[name="_csrf"]').forEach((el) => {
    el.value = token;
  });
}

/**
 * توکن CSRF را برای «سشن جاری» از سرور می‌گیرد و در صفحه جای‌گذاری می‌کند.
 * صفحه ممکن است از کش سرو شده باشد یا سشن بین بارگذاری و درخواست عوض شده
 * باشد؛ در این حالت توکن متا کهنه است و همهٔ درخواست‌های AJAX با
 * csrf_invalid شکست می‌خورند. این تابع آن ناسازگاری را پیش از ارسال رفع می‌کند.
 */
let csrfRefreshPromise = null;
function swaapinRefreshCsrf() {
  if (csrfRefreshPromise) return csrfRefreshPromise;
  const base = (typeof getAppUrl === 'function') ? getAppUrl() : '';
  if (!base) return Promise.resolve('');
  csrfRefreshPromise = fetch(base + '/api/csrf.php', {
    method: 'GET',
    credentials: 'same-origin',
    cache: 'no-store',
    headers: { 'Accept': 'application/json' },
  })
    .then((r) => r.json())
    .then((d) => {
      const token = (d && d.ok && d.token) ? String(d.token) : '';
      applyCsrfToken(token);
      return token;
    })
    .catch(() => '')
    .finally(() => { csrfRefreshPromise = null; });
  return csrfRefreshPromise;
}

function withCsrfHeaders(headers = {}) {
  const token = getCsrfToken();
  if (token) {
    headers['X-CSRF-Token'] = token;
  }
  return headers;
}

function appendCsrf(formData) {
  const token = getCsrfToken();
  if (token && formData instanceof FormData) {
    formData.append('_csrf', token);
  }
  return formData;
}

function swaapinExtractJsonFromText(text) {
  if (!text) return null;
  const clean = String(text).trim();
  try {
    const parsed = JSON.parse(clean);
    if (parsed && typeof parsed === 'object') return parsed;
  } catch {}
  const fenced = clean.match(/^```(?:json)?\s*([\s\S]*?)\s*```$/i);
  if (fenced && fenced[1]) {
    try { return JSON.parse(fenced[1]); } catch {}
  }
  const braceStart = clean.indexOf('{');
  const braceEnd = clean.lastIndexOf('}');
  if (braceStart !== -1 && braceEnd !== -1 && braceEnd > braceStart) {
    try { return JSON.parse(clean.substring(braceStart, braceEnd + 1)); } catch {}
  }
  return null;
}

function swaapinAiContentFromCompletion(body) {
  const msg = body && body.choices && body.choices[0] && body.choices[0].message;
  const text = msg && msg.content != null ? msg.content : '';
  return String(text).trim();
}

function swaapinGeminiBodyFromMessages(messages, temperature, maxTokens, useSearch, tools) {
  let systemText = '';
  const contents = [];
  (messages || []).forEach(m => {
    const text = m && m.content != null ? String(m.content) : '';
    if (!text) return;
    if (m.role === 'system') {
      systemText += (systemText ? '\n\n' : '') + text;
      return;
    }
    contents.push({
      role: m.role === 'assistant' ? 'model' : 'user',
      parts: [{ text: text }],
    });
  });
  const body = {
    contents: contents,
    generationConfig: {
      temperature: temperature,
      maxOutputTokens: maxTokens,
    },
  };
  if (systemText) {
    body.systemInstruction = { parts: [{ text: systemText }] };
  }
  const toolDefs = [];
  if (useSearch) {
    toolDefs.push({ google_search: {} });
  }
  if (Array.isArray(tools) && tools.length) {
    toolDefs.push({ functionDeclarations: tools });
  }
  if (toolDefs.length) {
    body.tools = toolDefs;
  }
  // همه‌ی مسیرهای client_prepare انتظار JSON دارند؛ برای مدل‌های سبک Gemini
  // که دستور JSON در پرامپت را نادیده می‌گیرند، خروجی JSON را در سطح API اجبار می‌کنیم.
  // در حالت جستجو یا فراخوانی ابزار این گزینه مجاز نیست.
  if (!useSearch && toolDefs.length === 0) {
    body.generationConfig.responseMimeType = 'application/json';
  }
  return body;
}

/**
 * اجرای ابزار «کوئری دیتابیس بازار» برای function calling.
 * فقط ورودی ساختاریافته می‌فرستد؛ هیچ SQL خامی به سرور نمی‌رود.
 */
async function swaapinQueryMarketData(appUrl, args) {
  try {
    const a = args || {};
    const fd = new FormData();
    fd.append('category_group', String(a.category_group || ''));
    fd.append('query', String(a.query || ''));
    fd.append('city', String(a.city || ''));
    fd.append('min_price', String(Number(a.min_price) || 0));
    fd.append('max_price', String(Number(a.max_price) || 0));
    fd.append('max_age_days', String(Number(a.max_age_days) || 120));
    fd.append('limit', String(Number(a.limit) || 15));
    if (typeof appendCsrf === 'function') appendCsrf(fd);
    const res = await fetch(appUrl + '/api/ai_market_query.php', {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: (typeof withCsrfHeaders === 'function') ? withCsrfHeaders() : {},
    });
    const data = await res.json().catch(() => null);
    if (!data || data.ok !== true) {
      return { ok: false, error: (data && data.error) || 'query_failed' };
    }
    return data;
  } catch (_e) {
    return { ok: false, error: 'query_request_failed' };
  }
}

async function swaapinProviderGeminiOnce(provider, messages, temperature, maxTokens, appUrl) {
  const headers = Object.assign({
    'Content-Type': 'application/json',
    'Accept': 'application/json',
  }, provider.headers || {});

  const providerId = provider.id || 'gemini';
  const tools = Array.isArray(provider.tools) ? provider.tools : [];
  const body = swaapinGeminiBodyFromMessages(
    messages,
    temperature,
    maxTokens,
    provider.google_search !== false,
    tools
  );
  const canRunTools = tools.length > 0 && typeof appUrl === 'string' && appUrl !== '';

  let lastText = '';
  for (let round = 0; round < 5; round++) {
    const res = await fetch(provider.url, {
      method: 'POST',
      headers: headers,
      body: JSON.stringify(body),
    });
    let respBody = null;
    try { respBody = await res.json(); } catch { respBody = null; }
    if (!res.ok) {
      throw new Error(providerId + '_http_' + res.status);
    }

    const candidate = respBody && respBody.candidates && respBody.candidates[0];
    const parts = candidate && candidate.content && candidate.content.parts;
    if (!Array.isArray(parts)) throw new Error('empty_completion');

    const text = parts.map(p => (p && p.text) ? String(p.text) : '').join('').trim();
    if (text) lastText = text;

    const fnCalls = parts.filter(p => p && p.functionCall);
    if (fnCalls.length === 0) {
      if (!lastText) throw new Error('empty_completion');
      return { content: lastText, provider: providerId };
    }
    if (!canRunTools) {
      if (lastText) return { content: lastText, provider: providerId };
      throw new Error('tool_loop_unavailable');
    }

    // بازگرداندن نوبت مدل (همان‌طور که آمده) + پاسخ ابزارها
    body.contents.push(candidate.content);
    const respParts = [];
    for (const fc of fnCalls) {
      const name = (fc.functionCall && fc.functionCall.name) || '';
      const callArgs = (fc.functionCall && fc.functionCall.args) || {};
      let result;
      try {
        result = (name === 'query_market_data')
          ? await swaapinQueryMarketData(appUrl, callArgs)
          : { ok: false, error: 'unknown_tool' };
      } catch (_e) {
        result = { ok: false, error: 'tool_execution_failed' };
      }
      respParts.push({ functionResponse: { name: name, response: result } });
    }
    body.contents.push({ role: 'user', parts: respParts });
  }

  if (lastText) return { content: lastText, provider: providerId };
  throw new Error('tool_loop_exhausted');
}

async function swaapinProviderChatOnce(provider, messages, temperature, maxTokens, appUrl) {
  if ((provider.api || provider.id) === 'gemini') {
    return swaapinProviderGeminiOnce(provider, provider.messages || messages, temperature, maxTokens, appUrl);
  }
  const headers = Object.assign({
    'Content-Type': 'application/json',
    'Accept': 'application/json',
  }, provider.headers || {});
  const res = await fetch(provider.url, {
    method: 'POST',
    headers: headers,
    body: JSON.stringify({
      model: provider.model,
      messages: messages,
      temperature: temperature,
      max_tokens: maxTokens,
    }),
  });
  let body = null;
  try { body = await res.json(); } catch { body = null; }
  if (!res.ok) {
    throw new Error((provider.id || 'ai') + '_http_' + res.status);
  }
  const content = swaapinAiContentFromCompletion(body);
  if (!content) throw new Error('empty_completion');
  return { content: content, provider: provider.id };
}

/**
 * خطای گذرا (شبکه/تایم‌اوت یا ۵xx/۴۲۹) یک‌بار قابل تلاش دوباره است؛
 * خطای غیرگذرا (مثل ۴۰۰/۴۰۱) بلافاصله به پراوایدر بعدی می‌رود.
 */
function swaapinIsRetriableAiError(err) {
  const msg = String((err && err.message) || err || '');
  const httpMatch = msg.match(/_http_(\d+)$/);
  if (httpMatch) {
    const code = parseInt(httpMatch[1], 10);
    return code === 429 || code >= 500;
  }
  // خطای شبکه/تایم‌اوت fetch هیچ کد HTTP ندارد
  return true;
}

async function swaapinBrowserCompleteChat(prepare, appUrl) {
  // مسیر جدید: سرور خودش Gemini را صدا می‌زند و نتیجه را در completion برمی‌گرداند
  // (providers دیگر ارسال نمی‌شود). اگر completion موجود بود، همان را استفاده کن.
  if (prepare && prepare.completion
      && typeof prepare.completion.content === 'string'
      && prepare.completion.content.trim()) {
    return {
      content: prepare.completion.content,
      provider: prepare.completion.provider || 'gemini',
    };
  }
  const providers = Array.isArray(prepare.providers) ? prepare.providers : [];
  const messages = prepare.messages || [];
  const temperature = Number(prepare.temperature) || 0.35;
  const maxTokens = Number(prepare.max_tokens) || 1200;
  const maxAttempts = 3; // ۱ تلاش اول + ۲ تلاش دوباره برای خطاهای گذرا
  for (let i = 0; i < providers.length; i++) {
    for (let attempt = 0; attempt < maxAttempts; attempt++) {
      try {
        return await swaapinProviderChatOnce(providers[i], messages, temperature, maxTokens, appUrl);
      } catch (e) {
        const isLastAttempt = attempt === maxAttempts - 1;
        if (isLastAttempt || !swaapinIsRetriableAiError(e)) {
          break; // پراوایدر بعدی — درخواست از IP بازدیدکننده است
        }
        // عقب‌نشینی نمایی کوتاه تا سرویس گرم شود
        await new Promise(resolve => setTimeout(resolve, 700 * (attempt + 1)));
      }
    }
  }
  return null;
}

function swaapinChatDisplayMessage(content, fallbackMessage) {
  const parsed = swaapinExtractJsonFromText(content);
  if (parsed && typeof parsed.message === 'string' && parsed.message.trim()) {
    return parsed.message.trim();
  }
  if (content && String(content).trim()) {
    return String(content).trim();
  }
  return fallbackMessage || '';
}

function swaapinNormaliseNumber(v) {
  if (v == null) return 0;
  let s = String(v).trim();
  s = s.replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d));
  s = s.replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d));
  s = s.replace(/[^\d.-]/g, '');
  const n = Number(s);
  return isFinite(n) ? Math.round(n) : 0;
}

function swaapinFormatCreditLocal(amount) {
  const n = Math.round(Number(amount) || 0);
  const unit = (typeof getCreditUnit === 'function') ? getCreditUnit() : 'تومان';
  return new Intl.NumberFormat('fa-IR').format(n) + ' ' + unit;
}

/** Normalize LLM pricing JSON into UI fields. Returns null if not a pricing payload. */
function swaapinNormalisePricingFromAi(parsed) {
  if (!parsed || typeof parsed !== 'object') return null;

  const type = String(parsed.type || '');
  if (type === 'chat' || type === 'error') return null;

  let min = 0, max = 0;
  if (parsed.value_range && typeof parsed.value_range === 'object') {
    min = swaapinNormaliseNumber(parsed.value_range.min);
    max = swaapinNormaliseNumber(parsed.value_range.max);
  }
  if (min <= 0 && max <= 0) {
    min = swaapinNormaliseNumber(parsed.min);
    max = swaapinNormaliseNumber(parsed.max);
  }
  if (min <= 0 && max <= 0) {
    const val = swaapinNormaliseNumber(
      parsed.estimated_value ?? parsed.valuation ?? parsed.value ?? parsed.price ?? 0
    );
    if (val > 0) {
      min = Math.round(val * 0.88);
      max = Math.round(val * 1.12);
    }
  }
  if (min <= 0 && max <= 0) return null;
  if (min > max) [min, max] = [max, min];
  if (min <= 0) min = Math.max(500000, Math.round(max * 0.85));
  if (max <= 0) max = Math.min(500000000000, Math.round(min * 1.15));

  min = Math.round(min / 100000) * 100000;
  max = Math.round(max / 100000) * 100000;
  min = Math.max(500000, min);
  max = Math.min(500000000000, max);
  if (min > max) min = Math.round(max * 0.88 / 100000) * 100000;

  const inflationMul = 1.07;
  const value = Math.round(((0.40 * min) + (0.60 * max)) * inflationMul / 100000) * 100000;
  let conf = parsed.confidence ?? parsed.certainty ?? 0.55;
  if (typeof conf === 'string') conf = swaapinNormaliseNumber(conf) / 100;
  if (conf > 1) conf = conf / 100;
  const confPct = Math.round(Math.max(0, Math.min(1, Number(conf) || 0.55)) * 100);
  const uncertain = confPct < 60;

  const reasons = [];
  if (Array.isArray(parsed.reasons) && parsed.reasons.length) {
    parsed.reasons.forEach(r => {
      const s = String(r).trim();
      if (s) reasons.push(s);
    });
  }
  const singleReason = String(parsed.reason ?? '').trim();
  if (singleReason && !reasons.includes(singleReason)) reasons.unshift(singleReason);
  if (uncertain) reasons.push('اطمینان پایین — محدوده تقریبی است؛ در صورت نیاز مقدار را دستی تنظیم کنید.');
  if (reasons.length === 0) reasons.push('ارزش‌گذاری هوشمند بر اساس مشخصات کالای شما.');

  return {
    ok: true,
    value: value,
    value_fmt: swaapinFormatCreditLocal(value),
    range_low: min,
    range_high: max,
    range_fmt: swaapinFormatCreditLocal(min) + ' — ' + swaapinFormatCreditLocal(max),
    confidence: confPct,
    uncertain: uncertain,
    reasons: reasons,
    note: uncertain
      ? 'ارزش‌گذاری با اطمینان پایین — پیشنهاد را راهنما در نظر بگیرید.'
      : 'ارزش‌گذاری هوشمند سواَپین بر اساس مشخصات و آگهی‌های مشابه.',
    ai_source: String(parsed.ai_source ?? parsed.provider ?? 'assistant'),
    fallback: false,
  };
}

/**
 * ثبت تخمین واقعی در حافظه‌ی AI سمت سرور (fire-and-forget).
 * هیچ‌گاه جریان UI را متوقف/خطا نمی‌کند.
 */
function swaapinLogEstimate(appUrl, formData, result) {
  try {
    if (!result || !result.ok) return;
    const value = Number(result.value) || 0;
    if (value <= 0) return;

    const fd = new FormData();
    const get = (k) => (formData && typeof formData.get === 'function' ? (formData.get(k) || '') : '');
    fd.append('title', get('title'));
    fd.append('description', get('description'));
    fd.append('condition', get('condition'));
    fd.append('category_id', get('category_id'));
    fd.append('city', get('city'));
    fd.append('value', String(value));
    fd.append('range_low', String(Number(result.range_low) || 0));
    fd.append('range_high', String(Number(result.range_high) || 0));
    fd.append('confidence', String(Number(result.confidence) || 0));
    fd.append('ai_source', String(result.ai_source || ''));
    if (typeof appendCsrf === 'function') appendCsrf(fd);

    fetch(appUrl + '/api/ai_estimate_log.php', {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: (typeof withCsrfHeaders === 'function') ? withCsrfHeaders() : {},
      keepalive: true,
    }).catch(() => {});
  } catch (_e) { /* ignore */ }
}

/**
 * Use the same-origin pricing response.
 * Falls back to prepare.fallback when providers are unreachable.
 *
 * Hybrid: برای زیردسته‌های پشتیبانی‌شده، ابتدا موتور تخمین جدید (Pipeline) امتحان می‌شود
 * (swaapinEstimatePublicFromText). اگر موتور جدید نتوانست (زیردسته پشتیبانی نمی‌شود)،
 * مسیر قبلی AI ادامه می‌یابد. هیچ قیمت ساختگی تولید نمی‌شود.
 */
async function swaapinAiValuateFromBrowser(appUrl, formData, guest = false) {
  if (typeof swaapinEstimatePublicFromText === 'function') {
    let eng = null;
    try {
      eng = await swaapinEstimatePublicFromText(appUrl, {
        title: (formData && formData.get ? formData.get('title') : '') || '',
        description: (formData && formData.get ? formData.get('description') : '') || '',
        condition: (formData && formData.get ? formData.get('condition') : '') || '',
      });
    } catch (_e) {
      eng = null;
    }
    if (eng && eng.handled) {
      if (eng.ok && eng.data) return eng.data;
      if (eng.insufficient) {
        return {
          ok: false,
          insufficient: true,
          value: 0, value_fmt: '',
          range_low: 0, range_high: 0, range_fmt: '',
          confidence: 0, uncertain: true,
          reasons: [eng.message],
          note: eng.message,
          ai_source: 'pipeline',
          engine: 'pipeline',
          fallback: false,
        };
      }
    }
  }

  await swaapinRefreshCsrf();
  appendCsrf(formData);
  const res = await fetch(appUrl + (guest ? '/api/ai_estimate_public.php' : '/api/ai_valuate.php'), {
    method: 'POST',
    body: formData,
    credentials: 'same-origin',
    headers: withCsrfHeaders(),
  });
  let prepare;
  try { prepare = await res.json(); } catch { prepare = { ok: false }; }

  if (prepare && prepare.error === 'rate_limited') {
    throw new Error(prepare.message || 'سقف درخواست‌های ارزش‌گذاری پر شده. کمی بعد دوباره تلاش کنید.');
  }
  if (prepare && prepare.error === 'login_required') {
    throw new Error('برای تخمین قیمت باید وارد حساب کاربری شوید.');
  }
  if (!res.ok || !prepare || prepare.ok !== true) {
    throw new Error(prepare?.message || 'خطا در آماده‌سازی ارزش‌گذاری.');
  }

  const serverFallback = prepare.fallback && typeof prepare.fallback === 'object'
    ? Object.assign({ ok: true, fallback: true, ai_source: 'fallback', value: prepare.fallback.mid || 0 }, prepare.fallback)
    : null;

  if (prepare.type === 'client_prepare') {
    const done = await swaapinBrowserCompleteChat(prepare, appUrl);
    if (done && done.content) {
      const parsed = swaapinExtractJsonFromText(done.content);
      const normalised = swaapinNormalisePricingFromAi(parsed);
      if (normalised) {
        normalised.ai_source = done.provider || normalised.ai_source;
        if (!guest) swaapinLogEstimate(appUrl, formData, normalised);
        return normalised;
      }
    }
    if (serverFallback) return serverFallback;
    throw new Error('پاسخ ارزش‌گذاری قابل خواندن نبود.');
  }

  // Legacy direct-result response
  if (prepare.value != null || prepare.value_fmt) {
    return Object.assign({ ok: true, fallback: !!prepare.fallback }, prepare);
  }
  if (serverFallback) return serverFallback;
  throw new Error('پاسخ ارزش‌گذاری نامعتبر بود.');
}

async function swaapinAiChatFromBrowser(appUrl, message, history) {
  const fd = new FormData();
  fd.append('message', message);
  fd.append('history', JSON.stringify(history || []));
  await swaapinRefreshCsrf();
  appendCsrf(fd);
  const res = await fetch(appUrl + '/api/ai_chat.php', {
    method: 'POST',
    body: fd,
    credentials: 'same-origin',
    headers: withCsrfHeaders(),
  });
  let prepare;
  try { prepare = await res.json(); } catch { prepare = { ok: false }; }
  if (prepare && prepare.error === 'rate_limited') {
    throw new Error(prepare.message || 'سقف پیام‌های AI پر شده. کمی بعد دوباره تلاش کنید.');
  }
  if (prepare && prepare.error === 'guest_limit_reached') {
    const err = new Error(prepare.message || 'سقف گفتگوی مهمان تکمیل شد. برای ادامه وارد حساب کاربری شوید.');
    err.code = 'guest_limit_reached';
    throw err;
  }
  if (!res.ok || !prepare || prepare.ok !== true) {
    throw new Error(prepare?.message || 'خطا');
  }
  const done = await swaapinBrowserCompleteChat(prepare);
  if (!done) {
    return {
      ok: true,
      message: prepare.fallback_message || 'سؤال شما دریافت شد. لطفاً کمی بعد دوباره تلاش کنید یا از بخش ثبت کالا و راهنما کمک بگیرید.',
      content: '',
      provider: null,
      fallback: true,
      is_guest: !!prepare.is_guest,
      guest_remaining: prepare.guest_remaining,
    };
  }
  return {
    ok: true,
    message: swaapinChatDisplayMessage(done.content, prepare.fallback_message),
    content: done.content,
    provider: done.provider,
    fallback: false,
    is_guest: !!prepare.is_guest,
    guest_remaining: prepare.guest_remaining,
  };
}

/**
 * Read the server-generated listing rewrite.
 * Returns the improved text string.
 */
async function swaapinAiImproveTextFromBrowser(appUrl, formData) {
  await swaapinRefreshCsrf();
  appendCsrf(formData);
  const res = await fetch(appUrl + '/api/ai_improve_text.php', {
    method: 'POST',
    body: formData,
    credentials: 'same-origin',
    headers: withCsrfHeaders(),
  });
  let prepare;
  try { prepare = await res.json(); } catch { prepare = { ok: false }; }

  if (prepare && prepare.error === 'rate_limited') {
    throw new Error(prepare.message || 'سقف درخواست‌های هوش مصنوعی پر شده. کمی بعد دوباره تلاش کنید.');
  }
  if (prepare && prepare.error === 'login_required') {
    throw new Error('برای استفاده از دستیار هوشمند باید وارد حساب کاربری شوید.');
  }
  if (!res.ok || !prepare || prepare.ok !== true) {
    throw new Error(prepare?.message || 'خطا در آماده‌سازی دستیار هوشمند.');
  }
  if (prepare.type !== 'client_prepare') {
    throw new Error('پاسخ دستیار هوشمند نامعتبر بود.');
  }

  const done = await swaapinBrowserCompleteChat(prepare);
  if (!done || !done.content) {
    throw new Error('دستیار هوشمند پاسخ نداد. کمی بعد دوباره تلاش کنید.');
  }
  const field = String(formData.get('field') || '').trim();
  const parsed = swaapinExtractJsonFromText(done.content);
  if (parsed && typeof parsed === 'object') {
    // خروجی مورد انتظار {"type":"rewrite","text":"..."} است، اما مدل ممکن است
    // کلید فیلد را برگرداند (مثلاً {"title":"..."} یا {"description":"..."}).
    const preferred = [parsed.text, field ? parsed[field] : undefined];
    for (const candidate of preferred) {
      if (typeof candidate === 'string' && candidate.trim()) return candidate.trim();
    }
    for (const candidate of Object.values(parsed)) {
      if (typeof candidate === 'string' && candidate.trim()) return candidate.trim();
    }
  }
  const raw = String(done.content).trim();
  return (raw.startsWith('{') || raw.startsWith('[')) ? '' : raw;
}

/**
 * Read the server-generated listing details.
 * Returns a map of { fieldKey: value } extracted from the listing title/description.
 */
async function swaapinAiFillDetailsFromBrowser(appUrl, formData) {
  await swaapinRefreshCsrf();
  appendCsrf(formData);
  const res = await fetch(appUrl + '/api/ai_fill_details.php', {
    method: 'POST',
    body: formData,
    credentials: 'same-origin',
    headers: withCsrfHeaders(),
  });
  let prepare;
  try { prepare = await res.json(); } catch { prepare = { ok: false }; }

  if (prepare && prepare.error === 'rate_limited') {
    throw new Error(prepare.message || 'سقف درخواست‌های هوش مصنوعی پر شده. کمی بعد دوباره تلاش کنید.');
  }
  if (prepare && prepare.error === 'login_required') {
    throw new Error('برای استفاده از دستیار هوشمند باید وارد حساب کاربری شوید.');
  }
  if (!res.ok || !prepare || prepare.ok !== true) {
    throw new Error(prepare?.message || 'خطا در آماده‌سازی دستیار هوشمند.');
  }
  if (prepare.type !== 'client_prepare') {
    return {};
  }

  const done = await swaapinBrowserCompleteChat(prepare);
  if (!done || !done.content) return {};
  const parsed = swaapinExtractJsonFromText(done.content);
  const fields = parsed && parsed.fields && typeof parsed.fields === 'object' ? parsed.fields : null;
  return fields || {};
}

/* ── Toast notification system ─────────────────────────────────────────── */
function showToast(msg, type = 'info', duration = 3500) {
  const container = document.getElementById('toast-container');
  if (!container) return;

  const icons = { success: 'bi-check-circle-fill', error: 'bi-exclamation-circle-fill', info: 'bi-info-circle-fill', warning: 'bi-exclamation-triangle-fill' };
  const colors = { success: 'var(--success)', error: 'var(--danger)', info: 'var(--info)', warning: 'var(--warning)' };

  const toast = document.createElement('div');
  toast.className = `toast toast-${type === 'error' ? 'error' : type}`;
  const icon = document.createElement('i');
  icon.className = `bi ${icons[type] || icons.info}`;
  icon.style.cssText = `color:${colors[type]};font-size:1rem;flex-shrink:0`;
  const span = document.createElement('span');
  span.textContent = String(msg ?? '');
  toast.appendChild(icon);
  toast.appendChild(span);
  container.appendChild(toast);

  setTimeout(() => {
    toast.style.opacity = '0';
    toast.style.transform = 'translateY(8px)';
    toast.style.transition = 'all .2s ease';
    setTimeout(() => toast.remove(), 220);
  }, duration);
}

/* ── Skeleton loading helpers ──────────────────────────────────────────── */
function skeletonListingCardHtml() {
  return `<article class="listing-card listing-card--skeleton" aria-hidden="true">
    <div class="listing-card__header"><div class="skeleton skeleton-line skeleton-line--sm"></div></div>
    <div class="listing-card__product">
      <div class="listing-card__details">
        <div class="skeleton skeleton-line skeleton-line--title"></div>
        <div class="skeleton skeleton-line skeleton-line--md"></div>
        <div class="skeleton skeleton-line skeleton-line--value"></div>
      </div>
      <div class="skeleton skeleton-block skeleton-block--img"></div>
    </div>
    <div class="skeleton skeleton-line skeleton-line--meta"></div>
    <div class="skeleton skeleton-line skeleton-line--cta"></div>
  </article>`;
}

function showListingsGridSkeleton(count = 6) {
  const grid = document.getElementById('listings-grid');
  if (!grid) return;
  grid.classList.add('is-loading');
  grid.setAttribute('aria-busy', 'true');
  grid.innerHTML = Array.from({ length: count }, skeletonListingCardHtml).join('');
}

function skeletonMatchRowsHtml(count = 3) {
  const pillar = (label, cls, w) => `
    <div class="match-pillar" aria-hidden="true">
      <div class="match-pillar__label" style="opacity:0">${label}</div>
      <div class="match-pillar__bar"><span class="match-pillar__fill match-pillar__fill--${cls}" style="width:${w}%;opacity:.25"></span></div>
      <div class="match-pillar__pct" style="opacity:0">٪</div>
    </div>`;
  return Array.from({ length: count }, () =>
    `<div class="match-row match-row--skeleton" aria-hidden="true">
      <div class="skeleton skeleton-circle skeleton-circle--score"></div>
      <div class="match-row__body" style="flex:1">
        <div class="skeleton skeleton-line skeleton-line--sm"></div>
        <div class="skeleton skeleton-line skeleton-line--md"></div>
        <div class="skeleton skeleton-line skeleton-line--xs" style="margin-top:6px"></div>
        <div class="match-pillars" style="margin-top:10px;pointer-events:none">
          ${pillar('نیاز',    'need',    55)}
          ${pillar('ارزش',   'value',   70)}
          ${pillar('دسته',   'cat',     60)}
          ${pillar('موفقیت','success',  50)}
        </div>
      </div>
    </div>`
  ).join('');
}

function skeletonNotifItemsHtml(count = 4) {
  return Array.from({ length: count }, () =>
    `<div class="notif-item notif-item--skeleton" aria-hidden="true">
      <div class="skeleton skeleton-circle skeleton-circle--md"></div>
      <div class="notif-item__body" style="flex:1">
        <div class="skeleton skeleton-line skeleton-line--sm"></div>
        <div class="skeleton skeleton-line skeleton-line--md"></div>
      </div>
      <div class="skeleton skeleton-line skeleton-line--xs"></div>
    </div>`
  ).join('');
}

/* ── Dropdown menus ────────────────────────────────────────────────────── */
function initDropdowns() {
  document.querySelectorAll('.dropdown').forEach(dropdown => {
    const btn  = dropdown.querySelector('[id$="-btn"], button');
    const menu = dropdown.querySelector('.dropdown-menu');
    if (!btn || !menu) return;

    btn.addEventListener('click', e => {
      e.stopPropagation();
      const isOpen = menu.classList.contains('open');
      // Close all others
      document.querySelectorAll('.dropdown-menu.open').forEach(m => m.classList.remove('open'));
      if (!isOpen) menu.classList.add('open');
    });
  });

  document.addEventListener('click', () => {
    document.querySelectorAll('.dropdown-menu.open').forEach(m => m.classList.remove('open'));
  });
}

/* ── قاعدهٔ جنرال «مرز هاور» (Hover Boundary) ──────────────────────────────
 * هر گروه از پنل‌های هاور فقط یک عضوِ باز دارد؛ با بازشدن عضوِ جدید، عضوِ بازِ
 * قبلی بی‌وقفه (بدون انتظار برای تایمر تأخیرش) بسته می‌شود تا پنل‌ها روی هم
 * نیفتند (Overlapping). مشترک بین دسکتاپ و PWA.
 */
function createHoverGroup() {
  const closers = new Map(); // el -> closeFn
  const timers  = new Map(); // el -> timerId
  const cancelTimer = el => {
    const t = timers.get(el);
    if (t) { clearTimeout(t); timers.delete(el); }
  };
  const close = el => {
    cancelTimer(el);
    const fn = closers.get(el);
    if (fn) { closers.delete(el); fn(); }
  };
  return {
    isOpen: el => closers.has(el),
    open(el, closeFn) {           // بازکردن انحصاری: بقیه فوراً بسته می‌شوند
      Array.from(closers.keys()).forEach(other => { if (other !== el) close(other); });
      closers.set(el, closeFn);
      cancelTimer(el);
    },
    scheduleClose(el, ms, closeFn) { // بستن با مهلتِ «مرز هاور»
      if (!closers.has(el)) return;
      closers.set(el, closeFn);
      cancelTimer(el);
      timers.set(el, setTimeout(() => { timers.delete(el); close(el); }, ms));
    },
    cancel: cancelTimer,
    close,                        // بستنِ فوریِ یک عضو (بدون تأخیر)
  };
}

/* ── Navbar dropdowns (desktop + PWA) — قاعدهٔ «مرز هاور»: فقط یک پنل باز ── */
function initNavbarHoverDropdowns() {
  if (window.matchMedia('(max-width: 991px)').matches) return;
  const nav = document.querySelector('.navbar-nav');
  if (!nav) return;

  // مهلت کوتاهِ «مرز هاور» (پلِ CSS در main.css فاصلهٔ نشانگر را می‌پوشاند)
  const HOVER_GRACE_MS = 160;

  // گروه منوهای سطح‌بالا: در هر لحظه فقط یکی باز می‌ماند
  const topGroup = createHoverGroup();

  // بستن زیرمنوهای بازِ یک منو + لغو تایمرهای بسته‌شدنشان
  const closeSubmenusUnder = (root) => {
    root.querySelectorAll('.dropdown-submenu').forEach(sm => {
      const sub = sm.querySelector(':scope > .dropdown-menu--sub');
      if (!sub) return;
      subGroupFor(sm.parentNode).close(sm); // لغو تایمر + خروج فوری از حالت باز
      sub.classList.remove('open');
      forceSubmenuStyles(sub, false);
    });
  };

  const closeTopDropdown = (dd) => {
    closeSubmenusUnder(dd);
    const menu = dd.querySelector(':scope > .dropdown-menu');
    if (menu) menu.classList.remove('open');
    dd.classList.remove('open');
  };

  document.querySelectorAll('.navbar-nav > .dropdown').forEach(dd => {
    const menu = dd.querySelector(':scope > .dropdown-menu');
    if (!menu) return;
    dd.addEventListener('mouseenter', () => {
      // منوی بازِ قبلی همین حالا بسته می‌شود (بدون تأخیر) تا Overlap نشود.
      topGroup.open(dd, () => closeTopDropdown(dd));
      // کلاس open باید روی خودِ .dropdown بماند تا قاعدهٔ
      // «.navbar-nav .dropdown.open > .dropdown-menu» فعال شود.
      dd.classList.add('open');
      menu.classList.add('open');
    });
    dd.addEventListener('mouseleave', () => {
      topGroup.scheduleClose(dd, HOVER_GRACE_MS, () => closeTopDropdown(dd));
    });
  });

  // Apply forced inline styles to ensure submenu position & visibility (CSS override fallback)
  const forceSubmenuStyles = (sub, open) => {
    if (!sub) return;
    if (open) {
      sub.style.setProperty('display', 'block', 'important');
      sub.style.setProperty('visibility', 'visible', 'important');
      sub.style.setProperty('opacity', '1', 'important');
      sub.style.setProperty('position', 'absolute', 'important');
      sub.style.setProperty('top', '0', 'important');
      sub.style.setProperty('right', '100%', 'important');
      sub.style.setProperty('left', 'auto', 'important');
      sub.style.setProperty('bottom', 'auto', 'important');
      sub.style.setProperty('margin-right', '2px', 'important');
      sub.style.setProperty('margin-top', '0', 'important');
      sub.style.setProperty('min-width', '220px', 'important');
      sub.style.setProperty('width', 'max-content', 'important');
      sub.style.setProperty('overflow', 'visible', 'important');
      sub.style.setProperty('overflow-x', 'visible', 'important');
      sub.style.setProperty('overflow-y', 'visible', 'important');
      sub.style.setProperty('z-index', '9999', 'important');
      sub.style.setProperty('background', '#ffffff', 'important');
      sub.style.setProperty('border', '1px solid #e5e7eb', 'important');
      sub.style.setProperty('border-radius', '16px', 'important');
      sub.style.setProperty('box-shadow', '0 10px 25px -5px rgba(10, 37, 64, 0.15), 0 8px 10px -6px rgba(10, 37, 64, 0.12)', 'important');
    } else {
      sub.style.setProperty('display', 'none', 'important');
    }
  };

  // زیرمنوها (هر عمقی) — همان قاعدهٔ «مرز هاور»: برای هر والد یک گروه انحصاری.
  // در هر لحظه فقط یک زیرمنو زیر همان والد باز می‌ماند؛ با ورود به زیرمنوی جدید،
  // زیرمنوی قبلی بی‌وقفه (بدون تایمر قبلی) بسته می‌شود تا Overlap رخ ندهد.
  const subGroups = new Map(); // parentEl -> hoverGroup
  const subGroupFor = (parent) => {
    let g = subGroups.get(parent);
    if (!g) { g = createHoverGroup(); subGroups.set(parent, g); }
    return g;
  };
  const closeSubmenu = (sub) => {
    sub.classList.remove('open');
    forceSubmenuStyles(sub, false);
  };

  const applySubmenuHover = (root) => {
    // فقط فرزندانِ مستقیم تا هر __submenu__ یک‌بار bind شود (نه به‌صورت بازگشتی).
    root.querySelectorAll(':scope > .dropdown-submenu').forEach(sm => {
      const sub = sm.querySelector(':scope > .dropdown-menu--sub');
      if (!sub) return;
      const group = subGroupFor(sm.parentNode);
      sm.addEventListener('mouseenter', () => {
        // بستن آنیِ زیرمنوی بازِ هم‌سطح (رفع Overlapping)
        group.open(sm, () => closeSubmenu(sub));
        sub.classList.add('open');
        forceSubmenuStyles(sub, true);
      });
      sm.addEventListener('mouseleave', () => {
        group.scheduleClose(sm, HOVER_GRACE_MS, () => closeSubmenu(sub));
      });
    });
  };
  document.querySelectorAll('.navbar-nav .dropdown-menu').forEach(applySubmenuHover);

  // دستگاه‌های لمسی (بدون هاور): تپ اول زیرمنو را باز می‌کند، تپ دوم به لینک می‌رود.
  if (window.matchMedia('(hover: none)').matches) {
    document.querySelectorAll('.navbar-nav .dropdown-item--parent').forEach(parent => {
      parent.addEventListener('click', e => {
        const sm = parent.closest('.dropdown-submenu');
        const sub = sm ? sm.querySelector(':scope > .dropdown-menu--sub') : null;
        if (!sub || sub.classList.contains('open')) return; // تپ دوم → ناوبری
        e.preventDefault();
        e.stopPropagation();
        sm.parentNode?.querySelectorAll(':scope > .dropdown-submenu > .dropdown-menu--sub.open').forEach(s => {
          s.classList.remove('open');
        });
        sub.classList.add('open');
      });
    });
  }
}

/* ── Category tree toggles in listings sidebar ─────────────────────────── */
function initCatTreeToggles() {
  document.querySelectorAll('.cat-tree__toggle').forEach(btn => {
    btn.addEventListener('click', e => {
      e.preventDefault();
      e.stopPropagation();
      const item = btn.closest('.cat-tree__item');
      if (!item) return;
      item.classList.toggle('is-open');
    });
  });
}

/* ── Tab switching (generic) ───────────────────────────────────────────── */
function switchTab(tabId) {
  const allBtns   = document.querySelectorAll('.tab-btn');
  const allPanels = document.querySelectorAll('.tab-panel');

  allBtns.forEach(btn => btn.classList.remove('active'));
  allPanels.forEach(panel => panel.classList.remove('active'));

  const targetBtn   = document.querySelector(`.tab-btn[data-tab="${tabId}"]`);
  const targetPanel = document.getElementById(`panel-${tabId}`);

  if (targetBtn)   targetBtn.classList.add('active');
  if (targetPanel) targetPanel.classList.add('active');

  // Push to history without reload
  const url = new URL(window.location);
  url.searchParams.set('tab', tabId);
  history.replaceState(null, '', url.toString());
}

/* ── Confirm dialogs ───────────────────────────────────────────────────── */
function confirmAction(msg) {
  return window.confirm(msg);
}

/* ── Password visibility toggle ────────────────────────────────────────── */
function togglePass(inputId, iconId) {
  const input = document.getElementById(inputId);
  const icon  = document.getElementById(iconId);
  if (!input) return;
  const isPass = input.type === 'password';
  input.type   = isPass ? 'text' : 'password';
  if (icon) icon.className = isPass ? 'bi bi-eye-slash' : 'bi bi-eye';
}

/* ── Character counter helper ───────────────────────────────────────────── */
function initCharCounters() {
  document.querySelectorAll('[data-count-target]').forEach(input => {
    const targetId = input.dataset.countTarget;
    const counter  = document.getElementById(targetId);
    if (!counter) return;

    const update = () => { counter.textContent = input.value.length; };
    input.addEventListener('input', update);
    update();
  });
}

/* ── Auto-dismiss alerts ────────────────────────────────────────────────── */
function initAutoDismissAlerts() {
  document.querySelectorAll('.alert[data-auto-dismiss]').forEach(alert => {
    const delay = parseInt(alert.dataset.autoDismiss) || 4000;
    setTimeout(() => {
      alert.style.transition = 'opacity .4s';
      alert.style.opacity = '0';
      setTimeout(() => alert.remove(), 420);
    }, delay);
  });
}

/* ── Smooth scroll to anchor ────────────────────────────────────────────── */
function initSmoothAnchors() {
  // استخراج لنگر برای لینک‌های نسبی (#id) و مطلق به همین صفحه (/{path}#id)
  const resolveSamePageHash = (href) => {
    const hashIndex = href.indexOf('#');
    if (hashIndex === -1) return null;
    const hash = href.slice(hashIndex);
    if (hash.length < 2) return null;
    const before = href.slice(0, hashIndex);
    if (before === '') return hash;
    try {
      const u = new URL(before, location.href);
      if (u.origin === location.origin && u.pathname === location.pathname && u.search === location.search) {
        return hash;
      }
    } catch (err) { /* آدرس نامعتبر */ }
    return null;
  };

  document.querySelectorAll('a[href*="#"]').forEach(link => {
    const hash = resolveSamePageHash(link.getAttribute('href') || '');
    if (!hash || link.closest('#mobile-drawer')) return;
    link.addEventListener('click', e => {
      const target = document.querySelector(hash);
      if (target) {
        e.preventDefault();
        target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        history.replaceState(null, '', hash);
      }
    });
  });

  // اگر صفحه با لنگر باز شود، به همان بخش اسکرول کن (پس از پایان چیدمان).
  if (location.hash && location.hash.length > 1) {
    const target = document.querySelector(location.hash);
    if (target) {
      requestAnimationFrame(() => {
        requestAnimationFrame(() => target.scrollIntoView({ behavior: 'smooth', block: 'start' }));
      });
    }
  }
}

/* ── Sticky navbar shadow on scroll ────────────────────────────────────── */
function initNavbarScroll() {
  const topBar = document.querySelector('.navbar-top') || document.querySelector('.navbar');
  if (!topBar) return;
  window.addEventListener('scroll', () => {
    topBar.style.boxShadow = window.scrollY > 10 ? 'var(--shadow-md)' : 'var(--shadow-sm)';
  }, { passive: true });
}

/* ── Image lazy loading fallback ────────────────────────────────────────── */
function initLazyImages() {
  const imgs = document.querySelectorAll('img[loading="lazy"]');
  if ('loading' in HTMLImageElement.prototype) return; // native support

  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver((entries) => {
      entries.forEach(entry => {
        if (entry.isIntersecting) {
          const img = entry.target;
          img.src = img.dataset.src || img.src;
          observer.unobserve(img);
        }
      });
    });
    imgs.forEach(img => observer.observe(img));
  }
}

/* ── Global search input sync ───────────────────────────────────────────── */
function getAppUrl() {
  return document.querySelector('meta[name="app-url"]')?.content?.replace(/\/$/, '') || '';
}

function initGlobalSearch() {
  const globalSearch = document.getElementById('global-search');
  if (!globalSearch) return;

  const appUrl = getAppUrl();
  const homePath = appUrl ? new URL(appUrl + '/').pathname : '/';

  const q = new URLSearchParams(window.location.search).get('q');
  if (q && (window.location.pathname === homePath || window.location.pathname.endsWith('/index.php'))) {
    globalSearch.value = q;
  }

  globalSearch.addEventListener('keydown', e => {
    if (e.key === 'Enter') {
      e.preventDefault();
      const v = globalSearch.value.trim();
      const base = appUrl || window.location.origin;
      window.location.href = v ? `${base}/?q=${encodeURIComponent(v)}` : `${base}/`;
    }
  });
}

/* ── Homepage filter bar ────────────────────────────────────────────────── */
function initHomeFilters() {
  const searchInput = document.getElementById('search-input');
  if (!searchInput) return;

  const appUrl = getAppUrl() || window.location.origin;

  function applyFilter() {
    const p = new URLSearchParams(window.location.search);
    const q    = searchInput.value.trim();
    const city = document.getElementById('city-filter')?.value || '';
    const want = document.getElementById('want-filter')?.value || '';
    const sort = document.getElementById('sort-filter')?.value || 'new';

    if (q)    p.set('q', q);    else p.delete('q');
    if (city) p.set('city', city); else p.delete('city');
    if (want) p.set('want', want); else p.delete('want');
    p.set('sort', sort);
    p.delete('page');

    showListingsGridSkeleton(6);
    const qs = p.toString();
    window.location.href = qs ? `${appUrl}/?${qs}` : `${appUrl}/`;
  }

  let searchTimer;
  searchInput.addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(applyFilter, 500);
  });
  searchInput.addEventListener('keydown', e => {
    if (e.key === 'Enter') { clearTimeout(searchTimer); applyFilter(); }
  });

  document.getElementById('city-filter')?.addEventListener('change', applyFilter);
  document.getElementById('want-filter')?.addEventListener('change', applyFilter);
  document.getElementById('sort-filter')?.addEventListener('change', applyFilter);

  document.querySelectorAll('.cat-pill').forEach(pill => {
    pill.addEventListener('click', () => showListingsGridSkeleton(6));
  });
}

/* ── Save / unsave button feedback ─────────────────────────────────────── */
function initSaveButtons() {
  const appUrl = getAppUrl();

  document.querySelectorAll('[data-save-toggle]').forEach(btn => {
    btn.addEventListener('click', async (e) => {
      e.preventDefault();
      e.stopPropagation();

      const listingId = btn.dataset.listingId;
      if (!listingId || !appUrl) return;

      const wasSaved = btn.dataset.saveToggle === 'true';
      const icon = btn.querySelector('i');

      btn.disabled = true;
      try {
        const fd = new FormData();
        fd.append('listing_id', listingId);
        appendCsrf(fd);
        const res = await fetch(`${appUrl}/api/save_listing.php`, {
          method: 'POST',
          body: fd,
          credentials: 'same-origin',
          headers: withCsrfHeaders(),
        });
        const data = await res.json();

        if (!res.ok) {
          if (data.error === 'login_required') {
            window.location.href = `${appUrl}/auth/login?redirect=${encodeURIComponent(window.location.pathname + window.location.search)}`;
            return;
          }
          throw new Error(data.error || 'save_failed');
        }

        const saved = !!data.saved;
        btn.dataset.saveToggle = saved ? 'true' : 'false';
        btn.classList.toggle('is-saved', saved);
        btn.setAttribute('aria-pressed', saved ? 'true' : 'false');
        btn.setAttribute('aria-label', saved ? 'حذف از علاقه‌مندی‌ها' : 'افزودن به علاقه‌مندی‌ها');
        if (icon) icon.className = saved ? 'bi bi-heart-fill' : 'bi bi-heart';
        showToast(saved ? 'به علاقه‌مندی‌ها اضافه شد' : 'از علاقه‌مندی‌ها حذف شد', 'success', 2500);
      } catch {
        btn.dataset.saveToggle = wasSaved ? 'true' : 'false';
        showToast('خطا در ذخیره. دوباره تلاش کنید.', 'error');
      } finally {
        btn.disabled = false;
      }
    });
  });
}

/* ── Number formatting for credit amounts ──────────────────────────────── */
function getCreditUnit() {
  return document.querySelector('meta[name="credit-unit"]')?.content || 'تومان';
}

function formatKBC(amount) {
  return new Intl.NumberFormat('fa-IR').format(Math.round(amount)) + ' ' + getCreditUnit();
}

/* ── Offer form validation ──────────────────────────────────────────────── */
function initOfferForm() {
  // This is now handled in listings/view.php's inline JS, so we'll keep this empty or remove it
  // to avoid conflicting validation
}

/* ── Loading button state ───────────────────────────────────────────────── */
function initLoadingForms() {
  document.querySelectorAll('form[data-loading]').forEach(form => {
    form.addEventListener('submit', function() {
      const btn     = this.querySelector('[type="submit"]');
      const txtEl   = btn?.querySelector('[data-btn-text]');
      const spinEl  = btn?.querySelector('[data-btn-spinner]');
      if (btn)    btn.disabled = true;
      if (txtEl)  txtEl.style.display = 'none';
      if (spinEl) spinEl.style.display = 'inline-block';
    });
  });
}

/* ── Modal helpers ──────────────────────────────────────────────────────── */
function openModal(id)  { document.getElementById(id)?.classList.add('show'); }
function closeModal(id) { document.getElementById(id)?.classList.remove('show'); }

// Close modal on overlay click
document.addEventListener('click', e => {
  if (e.target.classList.contains('modal-overlay')) {
    e.target.classList.remove('show');
  }
});

// Close on Escape
document.addEventListener('keydown', e => {
  if (e.key === 'Escape') {
    document.querySelectorAll('.modal-overlay.show').forEach(m => m.classList.remove('show'));
    document.querySelectorAll('.dropdown-menu.open').forEach(m => m.classList.remove('open'));
  }
});

/* ── Star rating picker ─────────────────────────────────────────────────── */
function initStarPicker(containerId) {
  const container = document.getElementById(containerId || 'star-picker');
  if (!container) return;

  const radios = container.querySelectorAll('input[type="radio"]');
  const icons  = container.querySelectorAll('i');

  radios.forEach((radio, i) => {
    radio.addEventListener('change', () => {
      icons.forEach((icon, j) => {
        icon.className    = j <= i ? 'bi bi-star-fill' : 'bi bi-star';
        icon.style.color  = j <= i ? 'var(--accent)' : 'var(--border-strong)';
      });
    });
  });
}

/* ── Trade type button picker ───────────────────────────────────────────── */
function initTradeTypePicker() {
  document.querySelectorAll('.want-radio').forEach(radio => {
    radio.addEventListener('change', function() {
      document.querySelectorAll('.trade-type-btn').forEach(btn => {
        btn.style.borderColor  = 'var(--border)';
        btn.style.background   = '';
        const icon = btn.querySelector('i');
        if (icon) icon.style.color = 'var(--text-muted)';
      });
      const btn = this.nextElementSibling;
      if (btn) {
        btn.style.borderColor = 'var(--primary)';
        btn.style.background  = 'rgba(26,107,74,.05)';
        const icon = btn.querySelector('i');
        if (icon) icon.style.color = 'var(--primary)';
      }
    });
  });

  // Trigger for pre-selected
  const checked = document.querySelector('.want-radio:checked');
  if (checked) checked.dispatchEvent(new Event('change'));
}

/* ── Image gallery (listing view) ───────────────────────────────────────── */
function initImageGallery() {
  const mainImg = document.getElementById('main-img');
  const thumbs  = document.querySelectorAll('.thumb-img');
  const gallery = mainImg?.closest('.listing-gallery__main');

  if (mainImg && gallery) {
    const hideSkeleton = () => gallery.classList.remove('is-loading');
    if (mainImg.complete && mainImg.naturalWidth > 0) {
      hideSkeleton();
    } else {
      mainImg.addEventListener('load', hideSkeleton, { once: true });
      mainImg.addEventListener('error', hideSkeleton, { once: true });
    }
  }

  if (!mainImg || !thumbs.length) return;

  thumbs.forEach(thumb => {
    thumb.addEventListener('click', function() {
      if (gallery) gallery.classList.add('is-loading');
      mainImg.addEventListener('load', () => gallery?.classList.remove('is-loading'), { once: true });
      mainImg.src = this.src;
      thumbs.forEach(t => t.style.outline = 'none');
      this.style.outline = '2.5px solid var(--primary)';
    });
  });
}

/* ── Upload zone (create listing) ───────────────────────────────────────── */
function initUploadZone() {
  const zone  = document.getElementById('upload-zone');
  const input = document.getElementById('images');
  const grid  = document.getElementById('preview-grid');
  const maxImages = parseInt(zone?.dataset.max || 8);

  if (!zone || !input || !grid) return;

  let files = [];

  zone.addEventListener('click', e => {
    if (e.target === zone || e.target.closest('.upload-zone') === zone) {
      input.click();
    }
  });

  input.addEventListener('change', () => addFiles(Array.from(input.files)));

  zone.addEventListener('dragover', e => { e.preventDefault(); zone.classList.add('dragging'); });
  zone.addEventListener('dragleave', () => zone.classList.remove('dragging'));
  zone.addEventListener('drop', e => {
    e.preventDefault();
    zone.classList.remove('dragging');
    addFiles(Array.from(e.dataTransfer.files));
  });

  function addFiles(newFiles) {
    newFiles.forEach(f => {
      if (files.filter(Boolean).length >= maxImages) return;
      if (!f.type.match('image.*')) return;
      const idx = files.length;
      files.push(f);
      const reader = new FileReader();
      reader.onload = ev => renderPreview(ev.target.result, idx);
      reader.readAsDataURL(f);
    });
    syncInput();
  }

  function renderPreview(src, idx) {
    const wrap = document.createElement('div');
    wrap.className = 'preview-img-wrap';
    wrap.id = 'prev-' + idx;
    const isPrimary = files.filter(Boolean).indexOf(files[idx]) === 0;
    if (isPrimary) wrap.style.outline = '2.5px solid var(--primary)';
    wrap.innerHTML = `<img src="${src}" alt=""><button type="button" class="preview-img-remove" aria-label="Remove"><i class="bi bi-x"></i></button>`;
    wrap.querySelector('button').addEventListener('click', () => removeImg(idx));
    grid.appendChild(wrap);
  }

  function removeImg(idx) {
    files[idx] = null;
    document.getElementById('prev-' + idx)?.remove();
    syncInput();
  }

  function syncInput() {
    const dt = new DataTransfer();
    files.filter(Boolean).forEach(f => dt.items.add(f));
    input.files = dt.files;
  }
}

/* ── Quick amount buttons (wallet) ─────────────────────────────────────── */
function initQuickAmounts() {
  document.querySelectorAll('[data-quick-amount]').forEach(btn => {
    btn.addEventListener('click', function() {
      const targetName = this.dataset.quickAmount;
      const input = document.querySelector(`[name="${targetName}"]`);
      if (input) input.value = this.dataset.amount;
    });
  });
}

/* ── Password strength meter ────────────────────────────────────────────── */
function initPasswordStrength() {
  const passInput = document.getElementById('password');
  const strengthEl = document.getElementById('pass-strength');
  if (!passInput || !strengthEl) return;

  passInput.addEventListener('input', function() {
    const v = this.value;
    let score = 0;
    if (v.length >= 8) score++;
    if (/[A-Z]/.test(v)) score++;
    if (/[0-9]/.test(v)) score++;
    if (/[^A-Za-z0-9]/.test(v)) score++;

    const labels = [
      '',
      '<span style="color:var(--danger)">ضعیف</span>',
      '<span style="color:var(--warning)">متوسط</span>',
      '<span style="color:var(--info)">خوب</span>',
      '<span style="color:var(--success)">قوی ✓</span>',
    ];
    strengthEl.innerHTML = v ? 'قدرت رمز: ' + (labels[score] || '') : '';
  });
}

/* ── Login tab switcher ─────────────────────────────────────────────────── */
function switchLoginTab(t) {
  const emailPanel = document.getElementById('tab-email');
  const otpPanel   = document.getElementById('tab-otp');
  const btns       = document.querySelectorAll('.tab-btn');

  if (emailPanel) emailPanel.classList.toggle('active', t === 'email');
  if (otpPanel)   otpPanel.classList.toggle('active', t !== 'email');
  btns.forEach((b, i) => b.classList.toggle('active', i === (t === 'email' ? 0 : 1)));
}

/* ── Copy to clipboard ──────────────────────────────────────────────────── */
async function copyToClipboard(text, successMsg = 'کپی شد!') {
  try {
    await navigator.clipboard.writeText(text);
    showToast(successMsg, 'success');
  } catch {
    showToast('امکان کپی وجود ندارد.', 'error');
  }
}

/* ── Share button helper ────────────────────────────────────────────────── */
function shareOrCopy(title, url) {
  if (navigator.share) {
    navigator.share({ title, url }).catch(() => {});
  } else {
    copyToClipboard(url, 'لینک کپی شد!');
  }
}

/* ── Confirm forms ──────────────────────────────────────────────────────── */
function initConfirmForms() {
  document.querySelectorAll('form[data-confirm]').forEach(form => {
    form.addEventListener('submit', function(e) {
      const msg = this.dataset.confirm;
      if (!window.confirm(msg)) e.preventDefault();
    });
  });
}

/* ── Global forced navigation handler (for data-navigate attr) ─────────── */
function initNavigateHandlers() {
  document.addEventListener('click', function(e) {
    const clickedInteractive = e.target.closest('a, button, [data-save-toggle], input, select, textarea, label, [data-bs-toggle]');
    const navEl = e.target.closest('[data-navigate], [data-auth-gate]');
    if (!navEl) return;
    if (clickedInteractive && clickedInteractive !== navEl) {
      if (!clickedInteractive.hasAttribute('data-navigate') && !clickedInteractive.hasAttribute('data-auth-gate')) {
        return;
      }
    }
    if (navEl.hasAttribute('data-auth-gate')) {
      e.preventDefault();
      e.stopPropagation();
      window.location.href = getAppUrl() + '/auth/login?redirect=' + encodeURIComponent(window.location.pathname + window.location.search);
      return;
    }
    const url = navEl.getAttribute('data-navigate');
    if (!url) return;
    e.preventDefault();
    e.stopPropagation();
    window.location.href = url;
  });
}

/* ── Main init ──────────────────────────────────────────────────────────── */
/* ── Mobile nav drawer ─────────────────────────────────────────────────── */
function initMobileNav() {
  const hamburger = document.getElementById('nav-hamburger');
  const closeBtn  = document.getElementById('nav-hamburger-close');
  const drawer    = document.getElementById('mobile-drawer');
  const overlay   = document.getElementById('mobile-nav-overlay');
  if (!hamburger || !closeBtn || !drawer || !overlay || drawer.dataset.bound) return;
  drawer.dataset.bound = '1';
  const desktop = matchMedia('(min-width: 992px)');
  const root = document.documentElement;
  const background = new Set();
  let open = false;
  let returning = false;
  let pendingLink = '';
  hamburger.setAttribute('aria-controls', drawer.id);
  hamburger.setAttribute('aria-expanded', 'false');
  drawer.setAttribute('role', 'dialog');
  drawer.setAttribute('aria-modal', 'true');
  drawer.setAttribute('aria-label', 'منو');
  drawer.inert = true;

  function show(fromHistory = false) {
    if (open || desktop.matches || document.querySelector('dialog[open],.modal.show,.lv-offer-modal.is-open,.filter-modal-overlay.open,.modal-overlay.show,.trade-note.is-open')) return;
    if (!returning && !fromHistory) {
      history.pushState({ ...history.state, swaapinDrawer: true }, '');
    }
    open = true;
    for (const child of drawer.parentElement.children) {
      if (child === drawer || child === overlay || child.inert || child.matches('script,style,link')) continue;
      child.inert = true;
      background.add(child);
    }
    drawer.inert = false;
    hamburger.setAttribute('aria-expanded', 'true');
    // Cancel an in-flight smooth scroll before locking the document.
    window.scrollTo({top:window.scrollY, behavior:'instant'});
    root.classList.add('drawer-open');
    drawer.classList.add('is-open');
    overlay.classList.add('is-open');
    drawer.querySelector('nav').scrollTop = 0;
    closeBtn.focus({preventScroll:true});
  }
  function hide() {
    if (!open) return;
    open = false;
    drawer.classList.remove('is-open');
    overlay.classList.remove('is-open');
    root.classList.remove('drawer-open');
    background.forEach(node => { node.inert = false; });
    background.clear();
    drawer.inert = true;
    hamburger.setAttribute('aria-expanded', 'false');
    hamburger.focus({preventScroll:true});
  }
  function dismiss() {
    if (!open) return;
    hide();
    if (!returning && history.state?.swaapinDrawer) {
      returning = true;
      history.back();
    }
  }
  window.addEventListener('popstate', () => {
    if (!returning) {
      if (history.state?.swaapinDrawer) show(true);
      else hide();
      return;
    }
    returning = false;
    if (pendingLink) {
      const url = pendingLink;
      pendingLink = '';
      location.assign(url);
    } else if (open) {
      // A second tap can open the menu before the preceding back() completes.
      history.pushState({ ...history.state, swaapinDrawer: true }, '');
    }
  });
  window.addEventListener('pagehide', () => { hide(); returning = false; pendingLink = ''; });
  window.addEventListener('pageshow', () => { if (history.state?.swaapinDrawer) show(true); });
  document.addEventListener('keydown', e => {
    if (!open || document.querySelector('dialog[open]')) return;
    if (e.key === 'Escape') {
      e.preventDefault();
      dismiss();
    } else if (e.key === 'Tab') {
      const items = [...drawer.querySelectorAll('button:enabled,a[href]')].filter(el => el.getClientRects().length);
      if (document.activeElement === (e.shiftKey ? items[0] : items.at(-1))) {
        e.preventDefault();
        (e.shiftKey ? items.at(-1) : items[0]).focus();
      }
    }
  });
  desktop.addEventListener('change', e => { if (e.matches) dismiss(); });
  hamburger.addEventListener('click', () => show());
  closeBtn.addEventListener('click', dismiss);
  overlay.addEventListener('click', dismiss);
  drawer.addEventListener('click', e => {
    const link = e.target.closest('a[href]');
    if (!link || !open || e.defaultPrevented || e.ctrlKey || e.metaKey || e.shiftKey ||
        e.altKey || link.target || link.hasAttribute('download')) return;
    // Remove only our history entry before following the actual menu link.
    if (returning || history.state?.swaapinDrawer) {
      e.preventDefault();
      pendingLink = link.href;
    }
    dismiss();
  });

}

/* ── Notification modal ─────────────────────────────────────────────────── */
function initNotifModal() {
  const bell    = document.getElementById('notif-bell-btn');
  const modal   = document.getElementById('notif-modal');
  const closeBtn= document.getElementById('notif-modal-close');
  const listEl  = document.getElementById('notif-list');
  const loadEl  = document.getElementById('notif-loading');
  if (!bell || !modal) return;

  const appUrl = getAppUrl();

  function escHtml(str) {
    const d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
  }

  async function loadNotifications() {
    if (!listEl || !loadEl) return;
    loadEl.innerHTML = skeletonNotifItemsHtml(4);
    loadEl.style.display = 'block';
    loadEl.setAttribute('aria-busy', 'true');
    listEl.style.display = 'none';
    listEl.innerHTML = '';

    try {
      const res  = await fetch(appUrl + '/api/notifications.php');
      const data = await res.json();
      loadEl.style.display = 'none';
      loadEl.setAttribute('aria-busy', 'false');
      listEl.style.display = 'block';

      if (!data.ok || !data.items?.length) {
        listEl.innerHTML = '<div class="notif-empty"><i class="bi bi-bell-slash"></i><p>اعلان جدیدی ندارید.</p></div>';
        return;
      }

      listEl.innerHTML = data.items.map(item => `
        <a href="${escHtml(item.url)}" class="notif-item notif-item--${escHtml(item.type)}">
          <span class="notif-item__icon"><i class="bi ${escHtml(item.icon)}"></i></span>
          <span class="notif-item__body">
            <strong>${escHtml(item.title)}</strong>
            <span>${escHtml(item.body)}</span>
          </span>
          <span class="notif-item__time">${escHtml(item.time_ago)}</span>
        </a>
      `).join('');
    } catch {
      loadEl.style.display = 'none';
      listEl.style.display = 'block';
      listEl.innerHTML = '<div class="notif-empty"><p>خطا در بارگذاری اعلان‌ها.</p></div>';
    }
  }

  bell.addEventListener('click', () => {
    openModal('notif-modal');
    loadNotifications();
  });

  closeBtn?.addEventListener('click', () => closeModal('notif-modal'));
}

/* ── Search modal ─────────────────────────────────────────────────── */
function initSearchModal() {
  const searchModalTriggers = document.querySelectorAll('#search-modal-trigger, #mobile-search-link');
  const searchModal = document.getElementById('search-modal');
  const searchModalClose = document.getElementById('search-modal-close');
  const searchModalForm = document.getElementById('search-modal-form');
  let returnFocus = null;

  const dismiss = () => {
    if (!searchModal?.classList.contains('show')) return;
    closeModal('search-modal');
    returnFocus?.focus({preventScroll: true});
  };
  
  searchModalTriggers.forEach(trigger => {
    trigger.addEventListener('click', () => {
      const inDrawer = !!trigger.closest('#mobile-drawer');
      if (inDrawer) document.getElementById('nav-hamburger-close')?.click();
      returnFocus = inDrawer ? document.getElementById('nav-hamburger') : trigger;
      openModal('search-modal');
      const searchModalInput = document.getElementById('search-modal-input');
      const focusSearch = () => {
        if (searchModal?.classList.contains('show') &&
            (document.activeElement === returnFocus || document.activeElement === document.body)) {
          searchModalInput?.focus({preventScroll: true});
        }
      };
      setTimeout(focusSearch, 50);
      // The drawer can finish its transition after the first focus attempt.
      setTimeout(focusSearch, 300);
    });
  });
  
  searchModalClose?.addEventListener('click', dismiss);
  searchModal?.addEventListener('click', e => {
    if (e.target === searchModal) dismiss();
  });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') dismiss();
  }, true);
  
  if (searchModalForm) {
    searchModalForm.addEventListener('submit', (e) => {
      // Let the form submit normally
    });
  }
}

/* ── AI Chat ─────────────────────────────────────────────────────────────── */
function initAiChat() {
  const app     = document.getElementById('ai-chat-app');
  const form    = document.getElementById('ai-chat-form');
  const input   = document.getElementById('ai-chat-input');
  const messages= document.getElementById('ai-chat-messages');
  if (!app || !form || !input || !messages) return;

  const appUrl  = getAppUrl();
  const history = [];
  let sending   = false;
  let guestBlocked = false;
  const guestNote = document.querySelector('.ai-chat-guest-note span');

  function escHtml(str) {
    const d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
  }

  function appendMsg(text, role) {
    const wrap = document.createElement('div');
    wrap.className = 'ai-msg ai-msg--' + (role === 'user' ? 'user' : 'bot');
    const safe = escHtml(text).replace(/\n/g, '<br>');
    wrap.innerHTML = role === 'bot'
      ? `<div class="ai-msg__avatar"><i class="bi bi-robot"></i></div><div class="ai-msg__bubble">${safe}</div>`
      : `<div class="ai-msg__bubble">${safe}</div>`;
    messages.appendChild(wrap);
    messages.scrollTop = messages.scrollHeight;
  }

  function appendTyping() {
    const wrap = document.createElement('div');
    wrap.className = 'ai-msg ai-msg--bot ai-msg--typing';
    wrap.id = 'ai-typing-indicator';
    wrap.innerHTML = '<div class="ai-msg__avatar"><i class="bi bi-robot"></i></div><div class="ai-msg__bubble"><span class="ai-typing-dots"><span></span><span></span><span></span></span></div>';
    messages.appendChild(wrap);
    messages.scrollTop = messages.scrollHeight;
  }

  function removeTyping() {
    document.getElementById('ai-typing-indicator')?.remove();
  }

  function appendGuestLimit() {
    const url = appUrl + '/auth/login?redirect=' + encodeURIComponent('/ai/chat');
    const wrap = document.createElement('div');
    wrap.className = 'ai-msg ai-msg--bot';
    wrap.innerHTML =
      '<div class="ai-msg__avatar"><i class="bi bi-robot"></i></div>' +
      '<div class="ai-msg__bubble">سقف گفتگوی مهمان تکمیل شد. برای ادامه گفتگو وارد حساب کاربری شوید.<br>' +
      '<a href="' + url + '" class="btn btn-accent" style="margin-top:10px;display:inline-flex;align-items:center;gap:6px">' +
      '<i class="bi bi-box-arrow-in-right"></i> ورود / ثبت‌نام</a></div>';
    messages.appendChild(wrap);
    messages.scrollTop = messages.scrollHeight;
  }

  function updateGuestRemaining(remaining) {
    if (!guestNote || remaining == null) return;
    const n = Number(remaining) || 0;
    guestNote.innerHTML = n > 0
      ? 'شما به‌عنوان مهمان وارد شده‌اید — تا <strong>' + n + ' پیام</strong> دیگر می‌توانید با دستیار گفتگو کنید. برای گفتگوی نامحدود وارد شوید.'
      : 'شما به‌عنوان مهمان وارد شده‌اید — سقف پیام رایگان تکمیل شد. برای ادامه وارد شوید.';
  }

  async function send(text) {
    const msg = text.trim();
    if (!msg || sending || guestBlocked) return;
    sending = true;
    input.disabled = true;

    appendMsg(msg, 'user');
    history.push({ role: 'user', content: msg });
    input.value = '';
    appendTyping();

    try {
      const data = await swaapinAiChatFromBrowser(appUrl, msg, history.slice(0, -1));
      removeTyping();

      if (!data.ok || !data.message) {
        throw new Error(data.error || 'خطا');
      }

      appendMsg(data.message, 'bot');
      history.push({ role: 'assistant', content: data.message });
      if (history.length > 20) history.splice(0, history.length - 20);
      if (data.is_guest) {
        updateGuestRemaining(data.guest_remaining);
        if (Number(data.guest_remaining) <= 0) {
          appendGuestLimit();
          guestBlocked = true;
        }
      }
    } catch (err) {
      removeTyping();
      if (err && err.code === 'guest_limit_reached') {
        appendGuestLimit();
        updateGuestRemaining(0);
        guestBlocked = true;
      } else {
        appendMsg(err.message || 'متأسفانه پاسخ AI دریافت نشد. لطفاً دوباره تلاش کنید.', 'bot');
      }
    }

    sending = false;
    if (!guestBlocked) {
      input.disabled = false;
      input.focus();
    }
  }

  form.addEventListener('submit', e => {
    e.preventDefault();
    send(input.value);
  });

  document.querySelectorAll('.ai-chip').forEach(chip => {
    chip.addEventListener('click', () => send(chip.dataset.prompt || chip.textContent));
  });
}

/* ── AI Valuation Form (section below chat) ─────────────────────────────── */
(function () {
  function init() {
    const form          = document.getElementById('ai-valuation-form');
    const valSection    = document.getElementById('ai-valuation-section');

    if (!form) return;

    const titleInput   = document.getElementById('val-title');
    const descInput    = document.getElementById('val-description');
    const catSelect    = document.getElementById('val-category');
    const catMain      = document.getElementById('val-cat-main');
    const condSelect   = document.getElementById('val-condition');
    const submitBtn    = document.getElementById('val-submit-btn');
    const btnLabel     = document.getElementById('val-btn-label');
    const btnLoading   = document.getElementById('val-btn-loading');
    const errorDiv     = document.getElementById('ai-valuation-error');
    const resultDiv    = document.getElementById('ai-valuation-result');
    const createLink   = document.getElementById('ai-valuation-create-link');
    const chatMessages = document.getElementById('ai-chat-messages');
    const valBox       = document.querySelector('.ai-valuation-box');

    if (!titleInput || !descInput || !catSelect || !condSelect || !submitBtn) return;

    const appUrl = (typeof getAppUrl === 'function') ? getAppUrl() : '';

    function escHtml(str) {
      const d = document.createElement('div');
      d.textContent = str == null ? '' : String(str);
      return d.innerHTML;
    }

    function setLoading(loading) {
      if (btnLabel)   btnLabel.style.display   = loading ? 'none'       : '';
      if (btnLoading) btnLoading.style.display = loading ? 'inline-flex' : 'none';
      submitBtn.disabled = !!loading;
    }

    function showError(msg) {
      if (!errorDiv) return;
      errorDiv.textContent = msg;
      errorDiv.style.display = 'block';
    }

    function hideError() {
      if (!errorDiv) return;
      errorDiv.style.display = 'none';
      errorDiv.textContent = '';
    }

    function appendBotMsg(text) {
      if (!chatMessages) return;
      const wrap = document.createElement('div');
      wrap.className = 'ai-msg ai-msg--bot';
      const safe = escHtml(text).replace(/\n/g, '<br>');
      wrap.innerHTML =
        '<div class="ai-msg__avatar"><i class="bi bi-robot"></i></div>' +
        '<div class="ai-msg__bubble">' + safe + '</div>';
      chatMessages.appendChild(wrap);
      chatMessages.scrollTop = chatMessages.scrollHeight;
    }

    function pulseHighlight() {
      const target = valBox || valSection || form;
      if (!target) return;
      const orig = target.style.boxShadow;
      const origTrans = target.style.transition;
      target.style.transition = 'box-shadow .25s ease';
      let step = 0;
      const tick = () => {
        step++;
        target.style.boxShadow = step % 2 === 1
          ? '0 0 0 4px rgba(255,209,102,.55), 0 10px 25px -5px rgba(10,37,64,.15)'
          : '0 0 0 2px rgba(255,209,102,.28), 0 4px 12px -4px rgba(10,37,64,.1)';
        if (step < 5) setTimeout(tick, 200);
        else {
          target.style.boxShadow = orig;
          target.style.transition = origTrans;
        }
      };
      tick();
    }

    document.querySelectorAll('[data-prompt], .ai-chip').forEach(chip => {
      const scrollTargetId = chip.getAttribute('data-scroll-target');
      const prompt = (chip.getAttribute('data-prompt') || chip.textContent || '').toString();
      const txt    = (chip.textContent || '').toString();
      if (scrollTargetId === 'ai-valuation-section' || prompt.includes('ارزش‌گذاری') || txt.includes('ارزش‌گذاری')) {
        chip.addEventListener('click', () => {
          setTimeout(() => {
            const scrollTo = valSection || valBox || form;
            if (scrollTo) scrollTo.scrollIntoView({ behavior: 'smooth', block: 'start' });
            pulseHighlight();
            if (titleInput) titleInput.focus({ preventScroll: true });
          }, 40);
        });
      }
    });

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      hideError();

      const title = titleInput.value.trim();
      const desc  = descInput.value.trim();
      const catId = catSelect.value;
      const cond  = condSelect.value;

      if (title.length < 5)      { showError('عنوان حداقل ۵ کاراکتر باشد');           return; }
      if (desc.length  < 20)     { showError('توضیحات حداقل ۲۰ کاراکتر باشد');        return; }
      if (!(Number(catId) > 0))  { showError('دسته‌بندی را انتخاب کنید');             return; }
      if (!cond)                 { showError('وضعیت کالا را انتخاب کنید');            return; }

      setLoading(true);

      // Server prepares mode:pricing messages; browser completes (server IP is often 403'd).
      const fd = new FormData(form);
      fd.set('title', title);
      fd.set('description', desc);
      fd.set('category_id', catId);
      fd.set('condition', cond);

      const minDelay = new Promise(r => setTimeout(r, 2800));

      let data = null;
      let errorMsg = '';

      try {
        const [valuate] = await Promise.all([
          swaapinAiValuateFromBrowser(appUrl, fd),
          minDelay,
        ]);
        data = valuate;
      } catch (err) {
        errorMsg = err && err.message ? String(err.message) : 'خطا در ارزش‌گذاری AI.';
      }

      if (errorMsg || !data) {
        setLoading(false);
        showError(errorMsg || 'تخمین قیمت ممکن نشد. لطفاً دوباره تلاش کنید.');
        return;
      }

      // داده‌ی کافی نبود ⇒ پیام صادقانه (بدون قیمت ساختگی).
      if (data.insufficient) {
        setLoading(false);
        showError(data.note || 'داده‌ی کافی برای تخمین این کالا در بازار سواپین موجود نیست.');
        return;
      }

      // نمایش اعداد تخمینی (بدون ضریب؛ مقدار واقعی AI)
      if (data) {
        if (data.value != null) {
          data.value_fmt = swaapinFormatCreditLocal(data.value);
        }
        if (data.range_low != null && data.range_high != null) {
          data.range_fmt = swaapinFormatCreditLocal(data.range_low) + ' — ' + swaapinFormatCreditLocal(data.range_high);
        }
      }

      try {
        if (resultDiv) {
          resultDiv.style.display = 'none';

          resultDiv.querySelectorAll('[data-result]').forEach(el => {
            const key = el.getAttribute('data-result');
            if (key === 'confidence') {
              const warn = data.uncertain ? '⚠ ' : '';
              el.textContent = warn + 'اطمینان AI: ' + (data.confidence ?? '') + '%';
            } else if (key === 'reasons') {
              el.innerHTML = '';
              if (Array.isArray(data.reasons)) {
                data.reasons.forEach(r => {
                  const li = document.createElement('li');
                  li.innerHTML = '<i class="bi bi-check2"></i>' + escHtml(r);
                  el.appendChild(li);
                });
              }
            } else if (data && key in data) {
              el.textContent = data[key] == null ? '' : String(data[key]);
            }
          });

          resultDiv.style.display = 'block';
          resultDiv.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }

        if (createLink) {
          const params = new URLSearchParams();
          params.set('prefill_title', title);
          params.set('prefill_desc',  desc);
          // ویزارد ثبت آگهی «دسته اصلی» را در category_id و زیردسته را جدا می‌خواهد
          const rootCatId = (catMain && catMain.value) ? catMain.value : catId;
          params.set('prefill_cat',   rootCatId);
          if (catId && String(catId) !== String(rootCatId)) {
            params.set('prefill_sub', String(catId));
          }
          params.set('prefill_cond',  cond);
          if (data.value !== undefined && data.value !== null) {
            params.set('prefill_value', String(data.value));
          }
          const base = createLink.getAttribute('href') || (appUrl + '/listings/create');
          const sep  = base.includes('?') ? '&' : '?';
          createLink.href = base + sep + params.toString();
        }

        if (chatMessages && !data.fallback && data.ai_source !== 'fallback_local') {
          const summary =
            'برآورد ارزش برای «' + title + '»: ' +
            (data.value_fmt || '') +
            (data.range_fmt ? ' (محدوده: ' + data.range_fmt + ')' : '');
          appendBotMsg(summary);
        }
      } catch (renderErr) {
        showError(renderErr && renderErr.message ? renderErr.message : 'خطا در نمایش نتیجه.');
      } finally {
        setLoading(false);
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();

/* ── AI Matching Engine (dashboard) ─────────────────────────────────────── */
function initAiMatch() {
  const hub     = document.getElementById('swap-matches');
  const listEl  = document.getElementById('ai-match-list');
  const loadEl  = document.getElementById('ai-match-loading');
  const refresh = document.getElementById('ai-match-refresh');
  const select  = document.getElementById('ai-match-listing');
  if (!hub || !listEl) return;

  const appUrl = getAppUrl();

  function escHtml(str) {
    const d = document.createElement('div');
    d.textContent = str;
    return d.innerHTML;
  }

  const toFaDigits = (s) => String(s).replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[Number(d)]);

  function pillarBar(label, cls, pct, title) {
    const p = Math.max(0, Math.min(100, Number(pct) || 0));
    return `
      <div class="match-pillar" title="${escHtml(title + ' — ' + p + '٪')}">
        <div class="match-pillar__label">${escHtml(label)}</div>
        <div class="match-pillar__bar"><span class="match-pillar__fill match-pillar__fill--${cls}" style="width:${p}%"></span></div>
        <div class="match-pillar__pct">${toFaDigits(p)}٪</div>
      </div>`;
  }

  function renderMatches(matches, source) {
    if (!matches.length) {
      listEl.innerHTML = `
        <div class="empty-state" style="padding:var(--sp-6) 0">
          <i class="bi bi-search"></i>
          <p class="fs-sm" style="color:var(--text-muted)">تطابق AI پیدا نشد. «نیازمند» را دقیق‌تر بنویسید.</p>
        </div>`;
      return;
    }

    listEl.innerHTML = matches.map(m => {
      const badges = [
        (source === 'assistant') ? '<span class="badge badge-gold fs-xs">هوشمند</span>' : '',
        m.mutual ? '<span class="badge badge-gold fs-xs">دوطرفه</span>' : '',
        m.trade_type === 'credit' ? '<span class="badge badge-primary fs-xs">اعتباری</span>' : '',
      ].filter(Boolean).join(' ');

      const need  = Number(m.score_need || 0);
      const val   = Number(m.score_value || 0);
      const cat   = Number(m.score_category || 0);
      const succ  = Number(m.score_success || 0);

      return `
        <a href="${escHtml(m.url)}" class="match-row" data-listing-id="${escHtml(String(m.listing_id))}">
          <div class="match-row__score">${toFaDigits(m.match_score)}٪</div>
          <div class="match-row__body">
            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
              <span style="font-weight:700">${escHtml(m.title)}</span>
              ${badges}
            </div>
            <div class="fs-xs" style="color:var(--text-muted)">
              ${escHtml(m.seller_name)} · برای: ${escHtml((m.match_title || '').slice(0, 30))}${(m.match_title || '').length > 30 ? '…' : ''}
            </div>
            ${m.reason ? `<p class="match-row__reason fs-xs">${escHtml(m.reason)}</p>` : ''}
            <div class="match-pillars" aria-label="چهار عامل تطبیق هوشمند">
              ${pillarBar('نیاز',     'need',    need, 'نیاز کاربران')}
              ${pillarBar('ارزش',    'value',   val,  'ارزش کالا')}
              ${pillarBar('دسته',    'cat',     cat,  'دسته‌بندی')}
              ${pillarBar('موفقیت', 'success', succ,  'احتمال موفقیت')}
            </div>
          </div>
          <i class="bi bi-chevron-left" style="color:var(--text-muted)"></i>
        </a>`;
    }).join('');

    const badge = hub.querySelector('.match-hub__title .badge-gold');
    if (source === 'assistant' && !badge) {
      const h2 = hub.querySelector('.match-hub__title h2');
      if (h2) h2.insertAdjacentHTML('beforeend', ' <span class="badge badge-gold fs-xs">هوشمند</span>');
    }
  }

  async function loadMatches(forceRefresh = false) {
    if (loadEl) {
      loadEl.hidden = false;
      loadEl.innerHTML = skeletonMatchRowsHtml(3);
      loadEl.setAttribute('aria-busy', 'true');
    }
    if (refresh) refresh.disabled = true;
    listEl.style.visibility = 'hidden';
    listEl.setAttribute('aria-busy', 'true');

    const params = new URLSearchParams();
    if (select?.value) params.set('listing_id', select.value);
    if (forceRefresh) params.set('refresh', '1');

    try {
      const res  = await fetch(`${appUrl}/api/ai_match.php?${params}`, {
        credentials: 'same-origin',
        headers: forceRefresh ? withCsrfHeaders() : {},
      });
      const data = await res.json();
      if (!data.ok) {
        if (data.error === 'rate_limited') {
          throw new Error(data.message || 'سقف بروزرسانی AI پر شده. کمی بعد دوباره تلاش کنید.');
        }
        throw new Error(data.error || 'خطا');
      }
      renderMatches(data.matches || [], data.source || 'rules');
      if (forceRefresh && typeof showToast === 'function') {
        showToast('پیشنهادهای معاوضه با AI بروزرسانی شد.', 'success');
      }
    } catch (err) {
      if (typeof showToast === 'function') {
        showToast(err.message || 'خطا در بارگذاری تطابق‌های AI.', 'error');
      }
    } finally {
      if (loadEl) {
        loadEl.hidden = true;
        loadEl.setAttribute('aria-busy', 'false');
      }
      listEl.style.visibility = '';
      listEl.setAttribute('aria-busy', 'false');
      if (refresh) refresh.disabled = false;
    }
  }

  refresh?.addEventListener('click', () => loadMatches(true));
  select?.addEventListener('change', () => loadMatches(false));
}

/* ── Shared PWA floating layout ─────────────────────────────────────────── */
function initPwaFloatingLayout() {
  const root = document.documentElement;
  const nav = document.querySelector('.mobile-bottom-nav');
  const fab = nav?.querySelector('.mobile-bottom-nav__fab');
  const actions = document.querySelector('.lv-mobile .lv-bottom-bar');
  const chat = document.getElementById('support-chat');
  let observedPrompt = null;
  let queued = false;
  const resizeObserver = typeof ResizeObserver === 'function' ? new ResizeObserver(schedule) : null;

  function setVar(name, value) {
    if (root.style.getPropertyValue(name) !== value) root.style.setProperty(name, value);
  }

  function update() {
    const install = document.querySelector('.pwa-install-banner:not([hidden])');
    const notify = document.querySelector('.pwa-notify-hint');
    // Installation takes priority; the notification returns after the install prompt closes.
    if (notify && install && !notify.hidden) {
      notify.hidden = true;
      notify.dataset.pwaSuppressed = '1';
    } else if (notify && !install && notify.dataset.pwaSuppressed === '1') {
      notify.hidden = false;
      delete notify.dataset.pwaSuppressed;
    }

    const viewport = window.visualViewport;
    const keyboardPixels = viewport ? Math.max(0, window.innerHeight - viewport.height - viewport.offsetTop) : 0;
    const keyboardOpen = keyboardPixels > 120;
    const chatOpen = !!(chat && !chat.hidden);
    const navRect = nav && getComputedStyle(nav).display !== 'none' ? nav.getBoundingClientRect() : null;
    // فاصلهٔ کف ویوپورت تا بالای نوار (شامل شکاف شناور پایین) تا محتوا/دکمه‌های شناور زیر نوار نروند.
    // The central action protrudes above the nav and is itself a hit target.
    const top = navRect && fab?.getClientRects().length
      ? Math.min(navRect.top, fab.getBoundingClientRect().top) : navRect?.top;
    // Base pressure on intrinsic sizes so entering document flow cannot oscillate.
    const short = !!navRect && (window.innerHeight <= 360 ||
      window.innerHeight - navRect.height - (actions?.offsetHeight || 0) - inset.offsetHeight < 280);
    const changed = short !== root.classList.contains('pwa-short');
    root.classList.toggle('pwa-short', short);
    if (changed) schedule();
    const navHeight = !short && !keyboardOpen && navRect ? Math.max(0, Math.ceil(window.innerHeight - top)) : 0;
    const actionHeight = actions && !short ? Math.ceil(actions.getBoundingClientRect().height) : 0;
    setVar('--pwa-action-height', actionHeight + 'px');
    const prompt = keyboardOpen || chatOpen ? null : install || (notify && !notify.hidden ? notify : null);
    if (resizeObserver && observedPrompt !== prompt) {
      if (observedPrompt) resizeObserver.unobserve(observedPrompt);
      if (prompt) resizeObserver.observe(prompt);
      observedPrompt = prompt;
    }
    const promptHeight = prompt ? Math.ceil(prompt.getBoundingClientRect().height) : 0;
    root.classList.toggle('pwa-keyboard-open', keyboardOpen);
    root.classList.toggle('pwa-support-open', chatOpen);
    root.classList.toggle('pwa-prompt-visible', promptHeight > 0);
    setVar('--pwa-nav-height', `${navHeight}px`);
    setVar('--pwa-keyboard-height', `${keyboardOpen ? Math.ceil(keyboardPixels) : 0}px`);
    setVar('--pwa-visible-height', `${Math.ceil(viewport?.height || window.innerHeight)}px`);
    const gap = parseFloat(getComputedStyle(root).getPropertyValue('--pwa-float-gap')) || 14;
    setVar('--pwa-prompt-offset', `${promptHeight ? promptHeight + gap : 0}px`);
  }

  function schedule() {
    if (queued) return;
    queued = true;
    requestAnimationFrame(() => { queued = false; update(); });
  }

  // A change in the bottom inset moves a fixed bar without resizing it.
  const inset = document.createElement('span');
  if (nav && resizeObserver) {
    inset.className = 'pwa-inset-probe';
    inset.setAttribute('aria-hidden', 'true');
    document.body.append(inset);
    resizeObserver.observe(inset);
  }
  for (const element of [nav, fab, actions]) {
    if (element) resizeObserver?.observe(element);
  }
  // Measure inserted and dismissed prompts before the next paint, even on a busy page.
  const observer = new MutationObserver((records) => {
    if (records.some((record) => (record.type === 'attributes' &&
      (record.target === chat || record.target.matches('.pwa-install-banner, .pwa-notify-hint'))) ||
      Array.from(record.addedNodes).concat(Array.from(record.removedNodes))
      .some((node) => node.nodeType === 1 && (node.matches?.('.pwa-install-banner, .pwa-notify-hint') ||
        node.querySelector?.('.pwa-install-banner, .pwa-notify-hint'))))) update();
  });
  observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['hidden'] });
  window.addEventListener('resize', schedule);
  window.visualViewport?.addEventListener('resize', schedule);
  window.visualViewport?.addEventListener('scroll', schedule);
  document.fonts?.ready.then(schedule);
  schedule();
}

/* Ask once before any site or admin logout form can submit. The server keeps
   its existing POST and CSRF validation; closing this dialog changes no session. */
function initLogoutConfirmation() {
  window.addEventListener('pageshow', event => {
    if (event.persisted && document.querySelector('form[action$="/auth/logout"]')) location.reload();
  });
  const forms = [...document.querySelectorAll('form[action]')].filter((form) => {
    if (form.method.toUpperCase() !== 'POST') return false;
    const target = new URL(form.action, location.href);
    return target.origin === location.origin &&
      (target.pathname === '/auth/logout' || target.pathname === '/admin/logout.php');
  });
  if (!forms.length) return;

  const dialog = document.createElement('dialog');
  dialog.className = 'logout-confirm';
  dialog.setAttribute('aria-labelledby', 'logout-confirm-title');
  dialog.setAttribute('aria-describedby', 'logout-confirm-description');
  dialog.innerHTML = `
    <h2 id="logout-confirm-title">خروج از حساب کاربری</h2>
    <p id="logout-confirm-description">آیا مطمئن هستید که می‌خواهید از حساب کاربری خود خارج شوید؟</p>
    <div class="logout-confirm__actions">
      <button type="button" class="btn btn-outline logout-confirm__cancel">انصراف</button>
      <button type="button" class="btn btn-danger logout-confirm__submit">خروج از حساب</button>
    </div>`;
  document.body.append(dialog);
  const cancel = dialog.querySelector('.logout-confirm__cancel');
  const confirm = dialog.querySelector('.logout-confirm__submit');
  let pendingForm = null;
  let trigger = null;
  let submitting = false;

  forms.forEach((form) => form.addEventListener('submit', (event) => {
    if (submitting) { event.preventDefault(); return; }
    event.preventDefault();
    pendingForm = form;
    trigger = event.submitter || document.activeElement;
    if (!dialog.open) dialog.showModal();
    cancel.focus();
  }));
  cancel.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });
  dialog.addEventListener('close', () => {
    pendingForm = null;
    trigger?.focus({ preventScroll: true });
    trigger = null;
  });
  confirm.addEventListener('click', () => {
    if (!pendingForm || submitting) return;
    submitting = true;
    confirm.disabled = true;
    const form = pendingForm;
    dialog.close();
    HTMLFormElement.prototype.submit.call(form);
  });
}

/* ── Support floating widget (Live Chat) ────────────────────────────────── */
function initSupportWidget() {
  const widget  = document.getElementById('support-widget');
  const toggle  = document.getElementById('support-widget-toggle');
  const chatBox = document.getElementById('support-chat');
  if (!widget || !toggle || !chatBox) return;

  const closeBtn  = document.getElementById('support-chat-close');
  const formView  = document.getElementById('support-chat-form-view');
  const startForm = document.getElementById('support-chat-start-form');
  const nameInp   = document.getElementById('support-chat-name');
  const phoneInp  = document.getElementById('support-chat-phone');
  const topicInp  = document.getElementById('support-chat-topic');
  const startBtn  = document.getElementById('support-chat-start-btn');
  const composer  = document.getElementById('support-chat-composer');
  const msgInp    = document.getElementById('support-chat-msg');
  const sendBtn   = document.getElementById('support-chat-send');
  const messages  = document.getElementById('support-chat-messages');
  const chatForm  = document.getElementById('support-chat-form');
  const csrfInp   = chatBox.querySelector('input[name="_csrf"]');
  const qBtns     = chatBox.querySelectorAll('.support-chat__qbtn');

  const TOKEN_KEY = 'swaapin_live_chat_token';
  const NAME_KEY  = 'swaapin_live_chat_name';
  const PHONE_KEY = 'swaapin_live_chat_phone';

  const accountName = (widget.getAttribute('data-user-name') || '').trim();

  let pollTimer = null;
  let lastMsgId = 0;
  let busy = false;

  try {
    if (nameInp) nameInp.value = accountName || (localStorage.getItem(NAME_KEY) || '');
    if (phoneInp) phoneInp.value = localStorage.getItem(PHONE_KEY) || '';
  } catch {}

  function api(action, data) {
    return fetch(getAppUrl() + '/api/live_chat.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfInp?.value || '' },
      body: JSON.stringify({ action, ...(data || {}) })
    }).then(r => r.json());
  }

  function openChat() {
    chatBox.hidden = false;
    toggle.setAttribute('aria-expanded', 'true');
    toggle.classList.add('is-open');
    if (localStorage.getItem(TOKEN_KEY)) beginConversation();
    else showFormView();
  }

  function closeChat() {
    chatBox.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
    toggle.classList.remove('is-open');
    stopPolling();
  }

  function showFormView() {
    formView.hidden = false;
    messages.hidden = true;
    chatForm.hidden = true;
  }

  function showConversation() {
    formView.hidden = true;
    messages.hidden = false;
    chatForm.hidden = false;
    composer.hidden = false;
  }

  function appendMsg(text, sender) {
    if (!messages) return null;
    const div = document.createElement('div');
    div.className = 'support-chat__msg support-chat__msg--' + sender;
    div.innerHTML = (text || '').replace(/\n/g, '<br>');
    messages.appendChild(div);
    const body = document.getElementById('support-chat-body');
    if (body) body.scrollTop = body.scrollHeight;
    return div;
  }

  function showError(text) {
    const existing = chatBox.querySelector('.support-chat__error');
    if (existing) existing.remove();
    const err = document.createElement('div');
    err.className = 'support-chat__error';
    err.textContent = text;
    if (formView.hidden) {
      messages.appendChild(err);
    } else {
      formView.appendChild(err);
    }
    const body = document.getElementById('support-chat-body');
    if (body) body.scrollTop = body.scrollHeight;
    setTimeout(() => err.remove(), 4000);
  }

  function stopPolling() {
    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
  }

  async function fetchNewMessages() {
    const token = localStorage.getItem(TOKEN_KEY);
    if (!token) { stopPolling(); return; }
    try {
      const res = await api('messages', { token, after_id: lastMsgId });
      if (res && Array.isArray(res.messages)) {
        for (const m of res.messages) {
          appendMsg(m.body, m.sender_type);
          lastMsgId = Math.max(lastMsgId, parseInt(m.id, 10) || 0);
        }
      }
    } catch {}
  }

  function beginConversation() {
    showConversation();
    messages.innerHTML = '';
    lastMsgId = 0;
    stopPolling();
    fetchNewMessages();
    pollTimer = setInterval(fetchNewMessages, 5000);
  }

  toggle.addEventListener('click', (e) => {
    e.stopPropagation();
    if (chatBox.hidden) openChat(); else closeChat();
  });

  closeBtn?.addEventListener('click', (e) => {
    e.stopPropagation();
    closeChat();
  });

  document.addEventListener('click', (e) => {
    if (!document.getElementById('support-widget')?.contains(e.target)) closeChat();
  });

  qBtns.forEach((btn) => {
    btn.addEventListener('click', () => {
      qBtns.forEach(b => b.classList.remove('is-selected'));
      btn.classList.add('is-selected');
      if (topicInp) topicInp.value = btn.getAttribute('data-topic') || '';
    });
  });

  function clearErrors() {
    chatBox.querySelectorAll('.support-chat__error').forEach(e => e.remove());
    [nameInp, phoneInp].forEach((i) => {
      i?.classList.remove('is-invalid');
      i?.parentElement?.querySelector('.support-chat__field-error')?.remove();
    });
  }

  function addError(input, msg) {
    if (!input) return;
    input.classList.add('is-invalid');
    const span = document.createElement('span');
    span.className = 'support-chat__field-error';
    span.textContent = msg;
    input.parentElement?.appendChild(span);
  }

  startForm?.addEventListener('submit', async (e) => {
    e.preventDefault();
    clearErrors();
    const name  = (nameInp?.value || '').trim();
    const phone = (phoneInp?.value || '').trim();
    const topic = (topicInp?.value || '').trim();
    let bad = false;
    if (name.length < 2) { addError(nameInp, 'نام را وارد کنید.'); bad = true; }
    if (!/^09\d{9}$/.test(phone)) { addError(phoneInp, 'شماره موبایل معتبر وارد کنید.'); bad = true; }
    if (bad) return;

    startBtn.disabled = true;
    const originalLabel = startBtn.textContent;
    startBtn.textContent = '…';
    try {
      const transcript = topic ? [{ role: 'user', content: 'موضوع: ' + topic }] : [];
      const res = await api('start', { name, phone, transcript });
      if (!res || !res.ok) {
        if (res && res.errors) {
          if (res.errors.name) addError(nameInp, res.errors.name);
          if (res.errors.phone) addError(phoneInp, res.errors.phone);
        } else {
          showError('خطا در شروع گفتگو');
        }
        startBtn.disabled = false;
        startBtn.textContent = originalLabel;
        return;
      }
      try {
        localStorage.setItem(NAME_KEY, name);
        localStorage.setItem(PHONE_KEY, phone);
        localStorage.setItem(TOKEN_KEY, res.token);
      } catch {}
      if (topic) { try { await api('send', { token: res.token, body: topic }); } catch {} }
      beginConversation();
      appendMsg('سلام! 👋 پیام شما ثبت شد. یکی از همکاران ما به‌زودی پاسخگوی شما خواهد بود.', 'admin');
    } catch {
      showError('خطا در برقراری ارتباط');
      startBtn.disabled = false;
      startBtn.textContent = originalLabel;
    }
  });

  async function sendMessage() {
    if (busy) return;
    const text = (msgInp?.value || '').trim();
    if (!text) return;
    const token = localStorage.getItem(TOKEN_KEY);
    if (!token) { showError('ابتدا فرم شروع گفتگو را تکمیل کنید.'); return; }
    busy = true;
    if (sendBtn) sendBtn.disabled = true;
    msgInp.value = '';
    try {
      await api('send', { token, body: text });
      await fetchNewMessages();
    } catch {
      showError('ارسال پیام ناموفق بود.');
    } finally {
      busy = false;
      if (sendBtn) sendBtn.disabled = false;
      msgInp?.focus();
    }
  }

  sendBtn?.addEventListener('click', sendMessage);
  msgInp?.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { e.preventDefault(); sendMessage(); }
  });
}

/* ── Homepage steps reveal ─────────────────────────────────────────────── */
function initStepsReveal() {
  const cards = document.querySelectorAll('.step-card');
  if (!cards.length) return;

  if (!('IntersectionObserver' in window)) {
    cards.forEach(card => card.classList.add('is-visible'));
    return;
  }

  const observer = new IntersectionObserver((entries, obs) => {
    entries.forEach(entry => {
      if (!entry.isIntersecting) return;
      entry.target.classList.add('is-visible');
      obs.unobserve(entry.target);
    });
  }, {
    threshold: 0.2,
    rootMargin: '0px 0px -40px 0px',
  });

  cards.forEach(card => observer.observe(card));
}

function initListingsSliderArrows() {
  document.querySelectorAll('.listings-scroll-row[id]').forEach(row => {
    if (row.id === 'newest-listings-row') return; // Static grid with load-more, not a carousel.
    const controls = row.parentElement.querySelectorAll('.listings-slider-arrow');
    if (!controls.length || row.dataset.sliderBound) return;
    row.dataset.sliderBound = '1';
    const rtl = getComputedStyle(row).direction === 'rtl';
    const sign = rtl ? -1 : 1;
    const reduced = matchMedia('(prefers-reduced-motion: reduce)');
    const buttons = new Map();
    const dots = row.id === 'featured-listings-row'
      ? [...(row.closest('section') || row.parentElement).querySelectorAll('[data-featured-dots] button')] : [];
    const shift = delta => row.scrollBy({left: sign * delta, behavior: reduced.matches ? 'instant' : 'smooth'});
    dots.forEach((dot, i) => dot.addEventListener('click', () => {
      const card = row.children[i];
      if (card) shift(bounds().offset(card.getBoundingClientRect()));
    }));
    function bounds() {
      const rect = row.getBoundingClientRect();
      // Compare physical edges, independent of the browser's RTL scrollLeft origin.
      const offset = el => sign * (rtl ? el.right - rect.right : el.left - rect.left);
      return {offset, width: rect.width};
    }
    function sync() {
      const {offset, width} = bounds();
      const first = row.firstElementChild?.getBoundingClientRect();
      const last = row.lastElementChild?.getBoundingClientRect();
      const scrollable = first && last && row.scrollWidth > row.clientWidth + 1;
      if (first && width && dots.length && dots[0].offsetWidth) {
        const second = row.children[1]?.getBoundingClientRect();
        const stride = second ? Math.abs(second.right - first.right) : width;
        const atEnd = scrollable && offset(last) + last.width <= width + 1;
        const i = atEnd ? row.children.length - 1 : Math.round(-offset(first) / (stride || width));
        dots.forEach((dot, n) => {
          dot.classList.toggle('is-active', n === i);
          dot.setAttribute('aria-current', String(n === i));
        });
      }
      for (const [step, btn] of buttons) {
        btn.disabled = !scrollable || (step < 0 ? offset(first) >= -1 : offset(last) + last.width <= width + 1);
      }
    }
    function move(step) {
      if (buttons.get(step)?.disabled) return;
      const {offset} = bounds();
      const edges = [...row.children].map(card => offset(card.getBoundingClientRect()));
      const delta = step > 0 ? edges.find(x => x > 1) : edges.reverse().find(x => x < -1);
      if (delta != null) shift(delta);
    }
    controls.forEach(btn => {
      if (btn.dataset.target !== row.id) return;
      // A cached template may still label the right chevron as 'next'.
      const step = btn.querySelector('.bi-chevron-left') ? 1 : -1;
      const noun = row.id === 'home-stores-row' ? 'فروشگاه' : 'آگهی';
      btn.setAttribute('aria-label', noun + (step > 0 ? ' بعدی' : ' قبلی'));
      buttons.set(step, btn);
      btn.setAttribute('aria-controls', row.id);
      btn.addEventListener('click', () => move(step));
    });
    row.addEventListener('keydown', e => {
      if (e.target !== row || !['ArrowLeft','ArrowRight'].includes(e.key)) return;
      e.preventDefault();
      move((e.key === 'ArrowLeft' ? -1 : 1) * sign);
    });
    row.addEventListener('scroll', sync, {passive:true});
    const observer = new ResizeObserver(sync);
    observer.observe(row);
    if (row.firstElementChild) observer.observe(row.firstElementChild);
    new MutationObserver(sync).observe(row, {childList:true});
    sync();

    // Preserve native pan and taps. Suppress only the click from a dragged pointer.
    let start;
    let dragged = false;
    row.addEventListener('pointerdown', e => {
      if (!e.isPrimary) return;
      start = e;
      dragged = false;
    });
    row.addEventListener('pointermove', e => {
      if (start?.pointerId === e.pointerId && Math.abs(e.clientX - start.clientX) > 8) dragged = true;
    });
    row.addEventListener('pointercancel', () => { start = null; });
    row.addEventListener('pointerup', () => { start = null; });
    row.addEventListener('click', e => {
      if (dragged && e.detail) {
        e.preventDefault();
        e.stopImmediatePropagation();
      }
      dragged = false;
    }, true);
  });
}

async function fetchNewestListingsPage(offset, limit) {
  const params = new URLSearchParams(window.location.search);
  params.set('partial', 'newest');
  params.set('offset', String(offset));
  params.set('limit', String(limit));
  try {
    const res = await fetch(getAppUrl() + '/?' + params.toString(), {
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (!res.ok) return null;
    const html = await res.text();
    const m = html.match(/<!--HASMORE:([01])-->/);
    const itemsHtml = html.replace(/<!--HASMORE:[01]-->/, '');
    const count = (itemsHtml.match(/class="listings-scroll-card"/g) || []).length;
    return { itemsHtml, count, hasMore: m ? m[1] === '1' : false };
  } catch (_) {
    return null;
  }
}

/* اسکرول بی‌نهایت «جدیدترین آگهی‌ها» (فقط موبایل): ابتدا کارت‌های پنهانِ همان
   صفحه، سپس دسته‌های بعدی از سرور تا نمایش همهٔ آگهی‌ها بارگذاری می‌شوند. */
function initNewestListingsInfiniteScroll() {
  const section = document.querySelector('.home-listings-section--newest');
  if (!section) return;

  const row = section.querySelector('#newest-listings-row');
  const sentinel = section.querySelector('[data-newest-sentinel]');
  if (!row || !sentinel || !('IntersectionObserver' in window)) return;

  const isMobile = () => window.matchMedia('(max-width: 768px)').matches;

  let nextOffset = parseInt(row.dataset.nextOffset || '0', 10) || 0;
  const total = parseInt(row.dataset.total || '0', 10) || 0;
  let serverDone = nextOffset >= total;
  let loading = false;

  function revealNext(batch) {
    const hidden = row.querySelectorAll('.listings-scroll-card--extra:not(.is-shown)');
    if (!hidden.length) return false;
    Array.prototype.slice.call(hidden, 0, batch).forEach((card) => card.classList.add('is-shown'));
    return true;
  }

  async function loadMore() {
    if (loading || serverDone || !isMobile()) return;
    loading = true;
    const data = await fetchNewestListingsPage(nextOffset, 12);
    loading = false;
    if (!data || !data.count) { serverDone = true; return; }
    row.insertAdjacentHTML('beforeend', data.itemsHtml);
    nextOffset += data.count;
    if (!data.hasMore) serverDone = true;
  }

  const observer = new IntersectionObserver((entries) => {
    entries.forEach((entry) => {
      if (!entry.isIntersecting || !isMobile()) return;
      // تا وقتی کارت پنهانی مانده، دستهٔ بعدیِ همان صفحه را نشان بده
      if (revealNext(10)) {
        observer.unobserve(sentinel);
        requestAnimationFrame(() => observer.observe(sentinel));
        return;
      }
      loadMore();
    });
  }, { rootMargin: '300px 0px' });

  observer.observe(sentinel);
}

/* دکمه «نمایش بیشتر» «جدیدترین آگهی‌ها» (فقط دسکتاپ): ابتدا کارت‌های پنهانِ همان
   صفحه را نمایان می‌کند و پس از اتمام آن‌ها، دستهٔ بعدی را از سرور بارگذاری می‌کند. */
function initNewestListingsShowMore() {
  const section = document.querySelector('.home-listings-section--newest');
  if (!section) return;

  const row = section.querySelector('#newest-listings-row');
  const btn = section.querySelector('[data-newest-more]');
  const wrap = section.querySelector('.newest-listings-more');
  if (!row || !btn || !wrap) return;

  const isDesktop = () => window.matchMedia('(min-width: 992px)').matches;

  let nextOffset = parseInt(row.dataset.nextOffset || '0', 10) || 0;
  const total = parseInt(row.dataset.total || '0', 10) || 0;
  let serverDone = nextOffset >= total;
  let loading = false;

  function hiddenCards() {
    return row.querySelectorAll('.listings-scroll-card--extra:not(.is-shown)');
  }

  // تعداد ستون‌های فعلی گرید تا هر کلیک دقیقاً چند ردیف اضافه کند.
  function rowsPerClick() {
    const cols = (getComputedStyle(row).gridTemplateColumns.match(/\S+/g) || []).length;
    return Math.max(1, (cols || 3) * 3);
  }

  function syncButton() {
    const hasMore = hiddenCards().length > 0 || !serverDone;
    wrap.classList.toggle('is-hidden', !(isDesktop() && hasMore));
  }

  async function loadServerPage() {
    if (loading || serverDone) return;
    loading = true;
    btn.disabled = true;
    const data = await fetchNewestListingsPage(nextOffset, rowsPerClick());
    loading = false;
    btn.disabled = false;
    if (!data || !data.count) { serverDone = true; return; }
    row.insertAdjacentHTML('beforeend', data.itemsHtml);
    nextOffset += data.count;
    if (!data.hasMore) serverDone = true;
  }

  btn.addEventListener('click', async () => {
    const hidden = hiddenCards();
    if (hidden.length) {
      Array.prototype.slice.call(hidden, 0, rowsPerClick()).forEach((card) => card.classList.add('is-shown'));
      syncButton();
      return;
    }
    await loadServerPage();
    syncButton();
  });

  window.addEventListener('resize', syncButton);
  syncButton();
}

function initFilterModal() {
  const openBtn = document.getElementById('open-filter-modal');
  const closeBtn = document.getElementById('close-filter-modal');
  const modal = document.getElementById('filter-modal');
  const overlay = document.getElementById('filter-modal-overlay');

  if (!openBtn || !closeBtn || !modal || !overlay) return;

  const compact = window.matchMedia('(max-width: 991px)');
  const background = [];
  let previousOverflow;
  openBtn.setAttribute('aria-controls', modal.id);
  openBtn.setAttribute('aria-haspopup', 'dialog');

  function openModal() {
    if (!compact.matches || modal.classList.contains('open')) return;
    previousOverflow = document.body.style.overflow;
    modal.inert = false;
    modal.setAttribute('role', 'dialog');
    modal.setAttribute('aria-modal', 'true');
    openBtn.setAttribute('aria-expanded', 'true');
    modal.classList.add('open');
    overlay.classList.add('open');
    document.body.style.overflow = 'hidden';
    for (let node = modal; node && node !== document.body; node = node.parentElement) {
      for (const sibling of node.parentElement.children) {
        if (sibling === node || sibling.contains(overlay) || sibling.inert ||
            sibling.matches('script, style, link')) continue;
        sibling.inert = true;
        background.push(sibling);
      }
    }
    modal.scrollTop = 0;
    closeBtn.focus({preventScroll: true});
  }

  function closeModal() {
    if (modal.classList.contains('open')) {
      for (const sibling of background.splice(0)) sibling.inert = false;
      modal.classList.remove('open');
      overlay.classList.remove('open');
      document.body.style.overflow = previousOverflow;
      modal.removeAttribute('role');
      modal.removeAttribute('aria-modal');
      if (compact.matches) openBtn.focus();
    }
    if (compact.matches && modal.contains(document.activeElement)) openBtn.focus();
    modal.inert = compact.matches;
    openBtn.setAttribute('aria-expanded', 'false');
  }

  compact.addEventListener('change', closeModal);
  closeModal();
  openBtn.addEventListener('click', openModal);
  closeBtn.addEventListener('click', closeModal);
  overlay.addEventListener('click', closeModal);
  modal.addEventListener('keydown', (event) => {
    if (!modal.classList.contains('open') || event.defaultPrevented) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      closeModal();
    }
    if (event.key !== 'Tab') return;
    const items = [...modal.querySelectorAll('button, a[href], input, select, textarea, [tabindex]')]
      .filter(el => el.tabIndex >= 0 && !el.matches(':disabled') && !el.closest('[inert]') &&
        el.getClientRects().length && getComputedStyle(el).visibility === 'visible');
    if (document.activeElement === (event.shiftKey ? items[0] : items.at(-1))) {
      event.preventDefault();
      (event.shiftKey ? items.at(-1) : items[0]).focus();
    }
  });
}

function initSortSheet() {
  const openBtn = document.getElementById('open-sort-sheet');
  const sheet   = document.getElementById('sort-sheet');
  const overlay = document.getElementById('sort-sheet-overlay');

  if (!openBtn || !sheet || !overlay) return;

  const compact = window.matchMedia('(max-width: 991px)');
  const background = [];
  let previousOverflow;
  openBtn.setAttribute('aria-controls', sheet.id);
  openBtn.setAttribute('aria-haspopup', 'dialog');

  function focusables() {
    return [...sheet.querySelectorAll('a[href], button, input, select, textarea, [tabindex]')]
      .filter(el => el.tabIndex >= 0 && !el.matches(':disabled') && !el.closest('[inert]') &&
        el.getClientRects().length && getComputedStyle(el).visibility === 'visible');
  }

  function openSheet() {
    if (!compact.matches || sheet.classList.contains('open')) return;
    previousOverflow = document.body.style.overflow;
    sheet.inert = false;
    sheet.setAttribute('role', 'dialog');
    sheet.setAttribute('aria-modal', 'true');
    openBtn.setAttribute('aria-expanded', 'true');
    sheet.classList.add('open');
    overlay.classList.add('open');
    document.body.style.overflow = 'hidden';
    for (let node = sheet; node && node !== document.body; node = node.parentElement) {
      for (const sibling of node.parentElement.children) {
        if (sibling === node || sibling.contains(overlay) || sibling.inert ||
            sibling.matches('script, style, link')) continue;
        sibling.inert = true;
        background.push(sibling);
      }
    }
    const first = focusables()[0];
    if (first) first.focus({preventScroll: true});
  }

  function closeSheet() {
    if (sheet.classList.contains('open')) {
      for (const sibling of background.splice(0)) sibling.inert = false;
      sheet.classList.remove('open');
      overlay.classList.remove('open');
      document.body.style.overflow = previousOverflow;
      sheet.removeAttribute('role');
      sheet.removeAttribute('aria-modal');
      if (compact.matches) openBtn.focus();
    }
    sheet.inert = compact.matches;
    openBtn.setAttribute('aria-expanded', 'false');
  }

  compact.addEventListener('change', closeSheet);
  closeSheet();
  openBtn.addEventListener('click', openSheet);
  overlay.addEventListener('click', closeSheet);
  sheet.addEventListener('keydown', (event) => {
    if (!sheet.classList.contains('open') || event.defaultPrevented) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      closeSheet();
      return;
    }
    if (event.key !== 'Tab') return;
    const items = focusables();
    if (!items.length) return;
    if (document.activeElement === (event.shiftKey ? items[0] : items.at(-1))) {
      event.preventDefault();
      (event.shiftKey ? items.at(-1) : items[0]).focus();
    }
  });
}

function initListingsLocationFilter() {
  const form = document.getElementById('all-listings-filters');
  const locSelect = document.getElementById('loc-mode');
  const nearbyInput = document.getElementById('nearby-cities');
  const citySelect = document.getElementById('city');
  const alertBox = document.getElementById('loc-filter-alert');

  if (!form || !locSelect || !nearbyInput) return;

  const appUrl = getAppUrl() || window.location.origin;

  function showAlert(message) {
    if (!alertBox) return;
    alertBox.textContent = message;
    alertBox.hidden = false;
  }

  function hideAlert() {
    if (!alertBox) return;
    alertBox.hidden = true;
    alertBox.textContent = '';
  }

  function resetToAllCities() {
    locSelect.value = '';
    nearbyInput.value = '';
    if (citySelect) citySelect.disabled = false;
  }

  function buildFilterUrl(extraParams = {}) {
    const params = new URLSearchParams(new FormData(form));
    params.delete('page');
    // مکان و دسته از مسیر تمیزِ URL گرفته می‌شود؛ پارامتر تکراری city/cat تولید نمی‌شود.
    params.delete('cat');
    params.delete('city');

    if (locSelect.value !== 'nearby') {
      params.delete('loc');
      params.delete('nearby_cities');
    }

    Object.entries(extraParams).forEach(([key, value]) => {
      if (value === '' || value === null || value === undefined) {
        params.delete(key);
      } else {
        params.set(key, value);
      }
    });

    const qs = params.toString();
    const base = (form.getAttribute('action') || `${appUrl}/iran`).split('?')[0];
    return `${base}${qs ? `?${qs}` : ''}`;
  }

  locSelect.addEventListener('change', () => {
    hideAlert();

    if (locSelect.value !== 'nearby') {
      nearbyInput.value = '';
      if (citySelect) citySelect.disabled = false;
      window.location.href = buildFilterUrl({ loc: '', nearby_cities: '' });
      return;
    }

    if (citySelect) {
      citySelect.value = '';
      citySelect.disabled = true;
    }

    if (!navigator.geolocation) {
      showAlert('مرورگر شما از موقعیت مکانی پشتیبانی نمی‌کند. فیلتر به حالت «همه شهرها» برگشت.');
      resetToAllCities();
      return;
    }

    locSelect.disabled = true;

    navigator.geolocation.getCurrentPosition(
      async (position) => {
        try {
          const { latitude, longitude } = position.coords;
          const res = await fetch(
            `${appUrl}/api/nearby_cities.php?lat=${encodeURIComponent(latitude)}&lng=${encodeURIComponent(longitude)}`,
            { credentials: 'same-origin' }
          );
          const data = await res.json();

          if (!res.ok || !data.ok || !Array.isArray(data.cities) || !data.cities.length) {
            throw new Error(data.error || 'no_cities_found');
          }

          nearbyInput.value = data.cities.join(',');
          window.location.href = buildFilterUrl({
            loc: 'nearby',
            nearby_cities: nearbyInput.value,
            city: '',
          });
        } catch {
          showAlert('شهر نزدیکی یافت نشد. فیلتر به حالت «همه شهرها» برگشت.');
          resetToAllCities();
          locSelect.disabled = false;
        }
      },
      () => {
        showAlert('دسترسی به موقعیت مکانی رد شد. فیلتر به حالت «همه شهرها» برگشت.');
        resetToAllCities();
        locSelect.disabled = false;
      },
      { enableHighAccuracy: false, timeout: 15000, maximumAge: 300000 }
    );
  });
}

/* ── OTP / verification input — one box per digit ──────────────────────── */
function initOtpInputs() {
  const faDigits = { '۰':'0','۱':'1','۲':'2','۳':'3','۴':'4','۵':'5','۶':'6','۷':'7','۸':'8','۹':'9' };
  const arDigits = { '٠':'0','١':'1','٢':'2','٣':'3','٤':'4','٥':'5','٦':'6','٧':'7','٨':'8','٩':'9' };
  const normDigit = (ch) => {
    if (!ch || !ch.length) return '';
    const c = ch.charAt(ch.length - 1);
    return (faDigits[c] ?? arDigits[c] ?? c);
  };

  document.querySelectorAll('.otp-group').forEach(group => {
    const inputs = Array.from(group.querySelectorAll('.otp-group__digit'));
    if (!inputs.length) return;

    let target = null;
    const targetName = group.dataset.target || '';
    if (targetName) {
      target = group.closest('form')?.querySelector(`input[name="${targetName}"]`);
    }
    if (!target) {
      const form = group.closest('form');
      target = form?.querySelector('input[name="code"]') || form?.querySelector('input[name="otp"]');
    }

    const digitsOnly = (group.dataset.mode || 'digits') === 'digits';
    const login = group.id === 'loginOtpGroup' && target?.form?.id === 'otpForm' ? target.form : null;
    const verify = login?.querySelector('button[type="submit"]');
    const complete = () => inputs.every(input => /^[0-9]$/.test(input.value));
    let verifying = false;
    if (verify) {
      // Allow the OS to insert the whole SMS suggestion before splitting it into boxes.
      inputs[0].removeAttribute('maxlength');
      login.addEventListener('submit', event => {
        if (verifying || !complete()) {
          event.preventDefault();
          if (!verifying) group.dispatchEvent(new CustomEvent('otp-shake'));
          return;
        }
        if (event.defaultPrevented) return;
        target.value = inputs.map(input => input.value).join('');
        verifying = true;
        verify.disabled = true;
        login.setAttribute('aria-busy', 'true');
      });
      window.addEventListener('pageshow', event => {
        if (!event.persisted || !verifying) return;
        verifying = false;
        verify.disabled = false;
        login.removeAttribute('aria-busy');
      });
    }

    const updateTarget = (autoVerify = false) => {
      const joined = inputs.map(i => i.value || '').join('');
      if (target) target.value = joined;
      group.dispatchEvent(new CustomEvent('otp-change', { detail: { value: joined, complete: joined.length === inputs.length } }));
      if (autoVerify && verify && !verifying && !verify.disabled && complete()) {
        if (login.requestSubmit) login.requestSubmit(verify);
        else verify.click();
      }
    };

    const moveFocus = (idx) => {
      if (idx < 0) idx = 0;
      if (idx >= inputs.length) idx = inputs.length - 1;
      const el = inputs[idx];
      if (!el) return;
      try { el.focus(); } catch {}
      try { el.setSelectionRange(el.value.length, el.value.length); } catch {}
    };

    const setShake = (on) => {
      inputs.forEach(i => i.classList.toggle('is-invalid', !!on));
      if (on) {
        setTimeout(() => inputs.forEach(i => i.classList.remove('is-invalid')), 500);
      }
    };
    group.addEventListener('otp-shake', () => setShake(true));

    inputs.forEach((inp, idx) => {
      if (verify) inp.addEventListener('compositionend', () => updateTarget(true));
      inp.addEventListener('input', (e) => {
        let raw = inp.value || '';
        let cleaned = '';
        for (const ch of raw) {
          const nc = normDigit(ch);
          if (digitsOnly && !/^[0-9]$/.test(nc)) continue;
          if (!/^\s$/.test(nc)) cleaned += nc;
        }
        if (verify && (cleaned.length > inputs.length - idx || /[^0-9۰-۹٠-٩\s-]/.test(raw))) cleaned = '';
        if (!cleaned) {
          inp.value = '';
          inp.classList.remove('is-filled');
          updateTarget();
          return;
        }
        if (cleaned.length > 1) {
          let extras = cleaned.slice(1);
          inp.value = cleaned.charAt(0);
          let next = idx + 1;
          while (extras && next < inputs.length) {
            inputs[next].value = extras.charAt(0);
            inputs[next].classList.add('is-filled');
            extras = extras.slice(1);
            next++;
          }
          inputs.forEach(i => i.classList.toggle('is-filled', i.value.length > 0));
          updateTarget(!e.isComposing);
          moveFocus(next - 1);
          return;
        }
        inp.value = cleaned.charAt(0);
        inp.classList.add('is-filled');
        updateTarget(!e.isComposing);
        if (idx < inputs.length - 1) moveFocus(idx + 1);
      });

      inp.addEventListener('keydown', (e) => {
        const key = e.key;
        if (verify && (e.ctrlKey || e.metaKey)) return;
        if (key === 'Backspace') {
          e.stopPropagation();
          if (!inp.value) {
            if (idx > 0) {
              inputs[idx - 1].value = '';
              inputs[idx - 1].classList.remove('is-filled');
              updateTarget();
              moveFocus(idx - 1);
              e.preventDefault();
            }
          } else {
            // let default behavior clear value; after clearing our input will fire
          }
          return;
        }
        if (key === 'Delete') {
          if (inp.value) {
            inp.value = '';
            inp.classList.remove('is-filled');
            updateTarget();
            e.preventDefault();
          }
          return;
        }
        if (key === 'ArrowLeft') {
          e.preventDefault();
          moveFocus(idx - 1);
          return;
        }
        if (key === 'ArrowRight') {
          e.preventDefault();
          moveFocus(idx + 1);
          return;
        }
        if (key === 'Enter') {
          // let form submit
          return;
        }
        if (key === 'Tab') {
          return;
        }
        if (digitsOnly) {
          if (/^F[0-9]+$/.test(key) || key === 'Escape' || key === 'Control' || key === 'Shift' || key === 'Alt' || key === 'Meta') return;
          if (!/^[0-9۰-۹٠-٩]$/.test(key)) {
            e.preventDefault();
          }
        }
      });

      inp.addEventListener('paste', (e) => {
        e.preventDefault();
        const txt = (e.clipboardData || window.clipboardData).getData('text') || '';
        if (!txt) return;
        let clean = '';
        for (const ch of txt) {
          const nc = normDigit(ch);
          if (digitsOnly && !/^[0-9]$/.test(nc)) continue;
          if (!/^\s$/.test(nc)) clean += nc;
        }
        if (!clean) return;
        const start = verify && clean.length === inputs.length ? 0 : idx;
        if (verify && (clean.length > inputs.length - start || /[^0-9۰-۹٠-٩\s-]/.test(txt))) return;
        for (let i = 0; i < inputs.length - start && i < clean.length; i++) {
          inputs[start + i].value = clean.charAt(i);
          inputs[start + i].classList.add('is-filled');
        }
        inputs.forEach(i => i.classList.toggle('is-filled', i.value.length > 0));
        updateTarget(true);
        const nextIdx = Math.min(start + clean.length, inputs.length - 1);
        moveFocus(nextIdx);
      });

      inp.addEventListener('focus', () => {
        try { inp.setSelectionRange(inp.value.length, inp.value.length); } catch {}
      });
    });

    // Browser one-time-code autofill on any of the inputs
    group.addEventListener('input', () => {
      // already handled above via individual input listeners
    }, true);

    updateTarget();
  });
}

/* ── Reset scroll position on page load/reload ────────────────────────── */
function initScrollReset() {
  // Login owns its scroll position so focus and keyboard adjustments survive pageshow.
  if (document.querySelector('.auth-login-page')) return;
  if ('scrollRestoration' in window.history) {
    window.history.scrollRestoration = 'manual';
  }

  const resetToTop = () => {
    window.scrollTo({ top: 0, left: 0, behavior: 'auto' });
    document.documentElement.scrollTop = 0;
    document.body.scrollTop = 0;
  };

  const restoreTop = () => {
    // اگر آدرس لنگر دارد (#section)، موقعیت نباید به بالای صفحه برگردد؛
    // باید به همان سکشن برود تا منوی «سواپین چگونه کار می‌کند» درست کار کند.
    if (location.hash && location.hash.length > 1) return;
    window.requestAnimationFrame(() => {
      resetToTop();
      window.requestAnimationFrame(resetToTop);
    });
  };

  window.addEventListener('load', restoreTop);
  window.addEventListener('pageshow', restoreTop);
  restoreTop();
}

initScrollReset();

document.addEventListener('DOMContentLoaded', () => {
  // Global forced navigation handler (data-navigate) — register ASAP (before everything else via capture), but also here
  initNavigateHandlers();

  // توکن CSRF را برای سشن جاری تازه کن (محافظت در برابر صفحهٔ کش‌شده/سشن عوض‌شده).
  swaapinRefreshCsrf();

  // Prevent back buttons from accidentally triggering other clicks
  document.querySelectorAll('.dash-back-btn, .trade-room__back, .promote-back-link, .btn').forEach(btn => {
    // Check if the button has a bi-arrow-right icon
    if (btn.querySelector('i.bi-arrow-right') || (btn.querySelector('.bi-arrow-right'))) {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
      });
    }
  });

  initDropdowns();
  initMobileNav();
  initNotifModal();
  initSearchModal();
  initAiChat();
  initAiMatch();
  initCharCounters();
  initAutoDismissAlerts();
  initSmoothAnchors();
  initNavbarScroll();
  initLazyImages();
  initGlobalSearch();
  initHomeFilters();
  initSaveButtons();
  initOfferForm();
  initLoadingForms();
  initStarPicker();
  initTradeTypePicker();
  initImageGallery();
  initUploadZone();
  initQuickAmounts();
  initPasswordStrength();
  initConfirmForms();
  initPwaFloatingLayout();
  initLogoutConfirmation();
  initSupportWidget();
  initStepsReveal();
  initListingsSliderArrows();
  initNewestListingsInfiniteScroll();
  initNewestListingsShowMore();
  initFilterModal();
  initSortSheet();
  initListingsLocationFilter();
  initOtpInputs();
  initCatTreeToggles();
  initNavbarHoverDropdowns();

  // Restore active tab from URL
  const tabParam = new URLSearchParams(window.location.search).get('tab');
  if (tabParam && document.querySelector(`.tab-btn[data-tab="${tabParam}"]`)) {
    switchTab(tabParam);
  }

  // Show success toast if URL has ?toast param
  const toastMsg = new URLSearchParams(window.location.search).get('toast');
  if (toastMsg) {
    const safe = decodeURIComponent(toastMsg).replace(/<[^>]*>/g, '').slice(0, 200);
    if (safe) showToast(safe, 'success');
  }
});


/* ── Filter Chips & Filter Bar Redirect ────────────────────────────── */
(function () {
  function applyFilterAndRedirect(name, value, baseHref) {
    const url = new URL(window.location.href);
    if (value === '' || value == null) {
      url.searchParams.delete(name);
    } else {
      url.searchParams.set(name, value);
    }
    url.searchParams.delete('page');
    window.location.href = url.toString();
  }

  document.addEventListener('click', function (e) {
    const chip = e.target.closest('.filter-chip');
    if (!chip) return;
    const name = chip.getAttribute('data-filter');
    const value = chip.getAttribute('data-value') ?? '';
    if (!name) return;
    applyFilterAndRedirect(name, value);
  });

  function bindAutoSubmitFilterForm() {
    const forms = document.querySelectorAll('form.filter-bar, .home-filter-bar');
    forms.forEach((form) => {
      if (form.dataset.autobound === '1') return;
      form.dataset.autobound = '1';

      const selects = form.querySelectorAll('select');
      selects.forEach((sel) => {
        sel.addEventListener('change', () => {
          const name = sel.name;
          const value = sel.value;
          if (!name) return;
          applyFilterAndRedirect(name, value);
        });
      });

      const searchInputs = form.querySelectorAll('input[type="search"], input[name="q"]');
      searchInputs.forEach((inp) => {
        inp.addEventListener('keydown', (e) => {
          if (e.key === 'Enter') {
            e.preventDefault();
            applyFilterAndRedirect('q', inp.value);
          }
        });
        if (inp.type === 'search') {
          inp.addEventListener('search', () => {
            applyFilterAndRedirect('q', inp.value);
          });
        }
      });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bindAutoSubmitFilterForm);
  } else {
    bindAutoSubmitFilterForm();
  }
})();

/* SWAAPIN_ERROR_MONITOR_V3 - privacy-preserving frontend reporting; no raw messages or URLs with queries. */
;(function () {
  'use strict';
  if (window.__swaapinErrorMonitorV3) return;
  window.__swaapinErrorMonitorV3 = true;
  var endpoint = '/api/monitor_client_error.php';
  var sent = 0;
  var sentAt = {};
  // Only public application files can cross the reporting boundary.
  var files = new Set(('/api/ai_chat.php /api/ai_estimate_log.php /api/ai_estimate_public.php /api/ai_fill_details.php /api/ai_improve_text.php ' +
    '/api/ai_market_query.php /api/ai_match.php /api/ai_search.php /api/ai_valuate.php /api/catalog.php ' +
    '/api/category_keywords.php /api/contact.php /api/discount.php /api/estimate_pipeline.php /api/estimate_public.php ' +
    '/api/listing_location.php /api/listing_nearby.php /api/listing_swap_feedback.php /api/listing_swap_offers.php /api/listing_swap_suggestions.php ' +
    '/api/live_chat.php /api/monitor_client_error.php /api/nearby_cities.php /api/need_discovery.php /api/negotiator_analyze.php ' +
    '/api/notifications.php /api/review.php /api/save_listing.php /api/saved_searches.php /api/tour_seen.php ' +
    '/api/track.php /api/user_assets_value.php /api/user_chat.php /src/css/admin.css /src/css/clubs-club.css ' +
    '/src/css/clubs-create.css /src/css/clubs-page.css /src/css/dashboard.css /src/css/exchange-flow.css /src/css/fonts.css ' +
    '/src/css/listing-card.css /src/css/listing-location.css /src/css/listing-nearby.css /src/css/listing-view-desktop-new.css /src/css/listing-view-desktop.css ' +
    '/src/css/listing-view-mobile.css /src/css/listing-wizard.css /src/css/main.css /src/css/orders.css /src/css/secure-trade.css ' +
    '/src/css/shops.css /src/css/store-offers.css /src/css/store.css /src/css/tour.css /src/css/user-chat.css ' +
    '/src/js/ai-pricing.js /src/js/app.js /src/js/behavior.js /src/js/discount.js /src/js/emailjs-contact.js ' +
    '/src/js/estimate-public.js /src/js/listing-location.js /src/js/listing-nearby.js /src/js/listing-view-mobile.js /src/js/panel.js ' +
    '/src/js/promote.js /src/js/push-alerts.js /src/js/pwa/platform-detector.js /src/js/pwa/pwa-android.js /src/js/pwa/pwa-core.js ' +
    '/src/js/pwa/pwa-ios.js /src/js/tour.js ').trim().split(' '));
  function report(code, url, kind, status) {
    if (sent >= 25 || navigator.onLine === false) return;
    var match = location.pathname.match(/^\/(iran|listings\/create|listings\/view|auth\/login|search\/ai|ai-assistant|trades|dashboard|app|valuation|shops)(?:\/|$)/);
    var path = match ? '/' + match[1] : location.pathname === '/' ? '/' : '/unknown';
    var file = 'unknown';
    if (url) {
      try {
        var u = new URL(url, location.href);
        if (u.origin !== location.origin) file = 'external';
        else if (files.has(u.pathname)) file = u.pathname;
      } catch (ignore) {}
    }
    var key = [code, path, file, kind].join('|');
    var now = Date.now();
    if (sentAt[key] && now - sentAt[key] < 10000) return;
    sentAt[key] = now;
    sent++;
    var payload = JSON.stringify({ code: code, route: path, file: file, kind: kind, status: status });
    try {
      if (navigator.sendBeacon) {
        var blob = new Blob([payload], { type: 'text/plain;charset=UTF-8' });
        if (navigator.sendBeacon(endpoint, blob)) return;
      }
      if (window.fetch) {
        window.fetch(endpoint, { method: 'POST', headers: { 'Content-Type': 'text/plain' }, body: payload,
          keepalive: true, credentials: 'same-origin' }).catch(function () {});
      }
    } catch (ignore) {}
  }
  window.addEventListener('error', function (e) {
    try {
      if (e.target && e.target !== window) {
        var el = e.target;
        if (el.tagName === 'SCRIPT' || el.tagName === 'LINK') {
          var url = el.src || el.href;
          var kind = el.tagName === 'SCRIPT' || el.as === 'script' ? 'js'
            : el.rel === 'stylesheet' || el.as === 'style' ? 'css' : 'other';
          var entries = performance.getEntriesByName(url);
          var entry = entries[entries.length - 1];
          report('RESOURCE_LOAD_FAILED', url, kind, entry && entry.responseStatus);
        }
      } else {
        report('JS_RUNTIME_ERROR', e.filename, 'js');
      }
    } catch (ignore) {}
  }, true);
  window.addEventListener('unhandledrejection', function () { report('JS_PROMISE_REJECTION', null, 'js'); });
  if (typeof window.fetch === 'function') {
    var originalFetch = window.fetch;
    window.fetch = function () {
      var args = arguments;
      var target;
      try {
        target = args[0] && (args[0].url || args[0]);
        target = new URL(target, location.href);
      } catch (ignore) { target = null; }
      var watch = target && target.origin === location.origin && target.pathname.indexOf('/api/') === 0 && target.pathname !== endpoint;
      return originalFetch.apply(this, args).then(function (response) {
        if (watch && response.status >= 400) report('API_HTTP_' + response.status, target, 'api', response.status);
        return response;
      }, function (error) {
        if (watch) report('API_NETWORK_ERROR', target, 'api');
        throw error;
      });
    };
  }
  if (window.XMLHttpRequest && XMLHttpRequest.prototype) {
    var originalOpen = XMLHttpRequest.prototype.open;
    var originalSend = XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.open = function (method, url) {
      try {
        var target = new URL(url, location.href);
        this.__swaapinMonitorTarget = target;
        this.__swaapinMonitorWatch = target.origin === location.origin && target.pathname.indexOf('/api/') === 0 && target.pathname !== endpoint;
      } catch (ignore) { this.__swaapinMonitorWatch = false; }
      return originalOpen.apply(this, arguments);
    };
    XMLHttpRequest.prototype.send = function () {
      if (this.__swaapinMonitorWatch) {
        this.addEventListener('loadend', function () {
          if (this.status >= 400) report('XHR_HTTP_' + this.status, this.__swaapinMonitorTarget, 'api', this.status);
          else if (this.status === 0) report('API_NETWORK_ERROR', this.__swaapinMonitorTarget, 'api');
        }, { once: true });
      }
      return originalSend.apply(this, arguments);
    };
  }
})();
