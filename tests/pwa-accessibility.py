"""Isolated Chrome gate. Zoom is browser zoom, text resizing is a separate stress test."""
import json
import math
import re
import os
import subprocess
import tempfile
from pathlib import Path
from playwright.sync_api import sync_playwright


def source(path):
    return Path(path).read_text(encoding="utf-8")


styles = "\n".join(source(f"src/css/{sheet}.css") for sheet in (
    "main", "listing-card", "listing-view-mobile", "listing-view-desktop-new"))
app = source("src/js/app.js")
detail = source("src/js/listing-view-mobile.js")
banner = source("includes/banners.php").split("<script>")[-1].split("</script>")[0]
assert "setInterval" not in banner
for path in ("ai-assistant.php", "installment-swap.php"):
    assert "startAuto" not in source(path)

# Render the real banner template with a read-only in-memory data source.
banner_html = subprocess.check_output(["php", "-r", """
    define('UPLOAD_URL','/uploads/');
    function h($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
    function db_has_table($name) { return true; }
    class DB {
      static function fetchAll($sql) {
        return [
          ['title'=>'پیوند <اول>', 'image'=>'one.png', 'link_url'=>'/about'],
          ['title'=>'', 'subtitle'=>'دوم', 'image'=>'two.png', 'link_url'=>'']
        ];
      }
    }
    require 'includes/banners.php';
    banners_render_slider();
"""]).decode()
assert 'alt="پیوند &lt;اول&gt;"' in banner_html and 'alt="دوم"' in banner_html
assert banner_html.count('<a href=') == 1 and 'javascript:void' not in banner_html

fixture = """<!doctype html><html dir=rtl lang=fa><meta charset=utf-8>
<meta name=viewport content="width=device-width,initial-scale=1">
<style>""" + styles + """</style><body>
<header><div class="navbar-top"><button id="outside">خانه</button></div></header>
<main id="main-content" class="lv-mobile">
 <div class="lv-gallery">
  <div class="lv-gallery__toolbar"><button class="lv-gallery__btn">قبل</button></div>
  <div class="lv-gallery__track">
   <div class="lv-gallery__slide"><img width=400 alt="یک"></div>
   <div class="lv-gallery__slide"><img width=400 alt="دو"></div>
  </div><span class="lv-gallery__counter"></span>
 </div>
 <div class="lv-bottom-bar lv-bottom-bar--dual">
  <button class="lv-bottom-bar__btn">درخواست معاوضه</button>
  <button class="lv-bottom-bar__btn">چت با آگهی دهنده</button>
 </div>
</main>
<button id="open-filter-modal">فیلتر</button>
<div><div id="filter-modal-overlay" class="filter-modal-overlay"></div>
<aside id="filter-modal" aria-label="فیلترها">
 <button id="close-filter-modal">بستن</button><input id="last" aria-label="شهر">
</aside></div>
<div class="mobile-bottom-nav">
 <a href="#home" class="mobile-bottom-nav__item"><span>خانه</span></a>
 <div class="mobile-bottom-nav__item"><button class="mobile-bottom-nav__btn"><span>دستیار هوشمند</span></button></div>
 <a href="#new" class="mobile-bottom-nav__item mobile-bottom-nav__item--fab"><span class="mobile-bottom-nav__fab">+</span></a>
 <a href="#chat" class="mobile-bottom-nav__item"><span>اتاق گفتگو</span></a>
 <a href="#user" class="mobile-bottom-nav__item"><span>پروفایل</span></a>
</div>
<div class="support-widget" id="support-widget"><button class="support-widget__toggle">؟</button></div>
<div style="width:75%;margin:auto">""" + banner_html + """</div>
<div class="ai-fade-dots"><button class="ai-fade-dot"></button></div>
<div class="inst-fade-dots"><button class="inst-fade-dot"></button></div>
<span class="lc-uni__badge lc-uni__badge--sell">فروش</span>
<span class="badge-warning">هشدار</span><span class="badge-success">موفق</span>
<span class="badge-danger">خطا</span>
<div style="height:600px"></div>
""" + "".join("<script>" + js + "</script>" for js in (app, detail))

hit = """el => {
 const r=el.getBoundingClientRect();
 return r.width>=24 && r.height>=24 && [[.5,.5],[.25,.5],[.75,.5],[.5,.25],[.5,.75]]
    .every(([x,y])=>el.contains(document.elementFromPoint(r.left+x*r.width,r.top+y*r.height)));
}"""
contrast = r"""el => {
 function lum(rgb) {
   const c=rgb.match(/[\d.]+/g).map(Number);
   if (c.length!==3) throw Error('Expected solid pair: '+rgb);
   return c.map(n=>n/255).map(v=>v<=.04045?v/12.92:((v+.055)/1.055)**2.4)
       .reduce((a,v,i)=>a+v*[.2126,.7152,.0722][i],0);
 }
 const s=getComputedStyle(el);
 let bg=s.backgroundColor;
 if (el.closest('[data-white-surface]')) {
    const [r,g,b,a=1]=bg.match(/[\d.]+/g).map(Number);
    bg=[r,g,b].map(n => n*a+255*(1-a)).join(' ');
 }
 const x=lum(s.color), y=lum(bg);
 return (Math.max(x,y)+.05)/(Math.min(x,y)+.05);
}"""
fits = """() => document.documentElement.scrollWidth <= innerWidth+1 &&
 [...document.querySelectorAll('.mobile-bottom-nav__item,.mobile-bottom-nav__btn')].every(e=>{
 const n=e.closest('.mobile-bottom-nav').getBoundingClientRect(), r=e.getBoundingClientRect();
 return r.top>=n.top-1 && r.bottom<=n.bottom+1 && e.scrollWidth<=e.clientWidth+1;
 })"""
scale = """() => {
 const sizes=[...document.querySelectorAll('body *')].map(e=>[e,parseFloat(getComputedStyle(e).fontSize)]);
 for(const [el,px] of sizes) el.style.setProperty('font-size',px*2+'px','important');
}"""


def rejected(page, css, check):
    style = page.add_style_tag(content=css)
    page.evaluate("document.getAnimations().filter(a=>a instanceof CSSTransition).forEach(a=>a.finish())")
    assert not check(), f"Undetected regression: {css}"
    style.evaluate("e=>e.remove()")


def load(page):
    page.goto("about:blank")
    page.set_content(fixture)
    page.wait_for_function("document.documentElement.style.getPropertyValue('--pwa-visible-height')")
    page.evaluate("window.scrollTo({top:0,behavior:'instant'})")


def check_controls(p):
    for sel in (".lv-gallery__btn", ".lv-gallery__step--next", ".lv-gallery__step--prev",
                ".lv-bottom-bar__btn", ".banner-dot"):
        for button in p.locator(sel).all():
            button.evaluate("e=>e.scrollIntoView({block:'center',behavior:'instant'})")
            assert button.evaluate(hit), (sel, button.bounding_box())
    p.locator(".lv-gallery__step--next").click()
    assert p.locator(".lv-gallery__counter").inner_text().startswith("۲")
    p.locator(".lv-gallery__step--prev").press("Enter")
    assert p.locator(".lv-gallery__counter").inner_text().startswith("۱")
    assert p.locator(".lv-gallery__slide").first.evaluate("s=>s.offsetWidth===s.closest('.lv-gallery').clientWidth")
    p.locator(".banner-dot").last.click()
    assert p.locator(".banner-slide").first.evaluate("e=>e.inert")
    assert p.locator(".banner-dot").last.get_attribute("aria-current") == "true"


with sync_playwright() as pw:
    channel = os.environ.get("VISUAL_BROWSER_CHANNEL", "chrome")
    for zoom in (2, 4):
        with tempfile.TemporaryDirectory(ignore_cleanup_errors=True) as profile:
            prefs = Path(profile, "Default", "Preferences")
            prefs.parent.mkdir()
            prefs.write_text(json.dumps({"partition": {"default_zoom_level": {"x": math.log(zoom, 1.2)}}}))
            ctx = pw.chromium.launch_persistent_context(profile, channel=channel, no_viewport=True,
                args=["--window-size=1280,1024"], reduced_motion="reduce")
            p = ctx.new_page()
            p.route("**/*", lambda route: route.abort())
            load(p)
            dimensions = p.evaluate("[innerWidth,innerHeight,devicePixelRatio]")
            assert dimensions[2] == zoom and dimensions[0] <= 1280 / zoom + 1, dimensions
            check_controls(p)
            assert p.evaluate(fits)
            print("PASS browser zoom", dimensions)
            ctx.close()

    b = pw.chromium.launch(channel=channel)
    p = b.new_page(reduced_motion="reduce", has_touch=True)
    p.set_default_timeout(4500)
    p.route("**/*", lambda route: route.abort())
    errors = []
    p.on("pageerror", lambda e: errors.append(e.name))
    for w, h in ((320, 240), (320, 256), (320, 568), (360, 800), (390, 844), (768, 1024)):
        p.set_viewport_size({"width": w, "height": h})
        load(p)
        check_controls(p)
        assert p.locator("#filter-modal").evaluate("e=>e.inert")
        p.locator("#open-filter-modal").click()
        p.keyboard.press("Shift+Tab")
        assert p.evaluate("document.activeElement.id==='last' && document.getElementById('outside').closest('[inert]')")
        p.keyboard.press("Tab")
        assert p.evaluate("document.activeElement.id==='close-filter-modal'")
        p.keyboard.press("Escape")
        assert p.evaluate("document.activeElement.id==='open-filter-modal' && !document.getElementById('outside').closest('[inert]')")
        p.add_style_tag(content="*{line-height:1.5!important;letter-spacing:.12em!important;word-spacing:.16em!important}p{margin-block-end:2em!important}")
        assert p.evaluate(fits), (w, h)
        load(p)
        p.evaluate(scale)
        p.wait_for_timeout(150)
        assert p.evaluate(fits), (w, h)
        if w == 320 and h == 568:
            rejected(p, ".mobile-bottom-nav{height:45px}", lambda: p.evaluate(fits))
        print("PASS reflow, dialog, text and navigation", w, h)

    p.set_viewport_size({"width": 320, "height": 568})
    load(p)
    cdp = p.context.new_cdp_session(p)
    cdp.send("Emulation.setSafeAreaInsetsOverride", {"insets": {"bottom": 34}})
    p.wait_for_function("""() => {
      const r=s=>document.querySelector(s).getBoundingClientRect();
      return r('.mobile-bottom-nav').bottom<=525 &&
             r('.lv-bottom-bar').bottom<=r('.mobile-bottom-nav__fab').top+1;
    }""")
    back = p.locator(".lv-gallery__btn")
    assert back.evaluate(hit)
    rejected(p, ".lv-gallery__toolbar{display:none}", lambda: back.evaluate(hit))
    rejected(p, ".navbar-top{height:200px!important;z-index:9999}", lambda: back.evaluate(hit))
    dots = p.locator(".banner-dot,.ai-fade-dot,.inst-fade-dot")
    def targets():
        return dots.evaluate_all("a=>a.length===4 && a.every(e=>e.offsetWidth>=24 && e.offsetHeight>=24)")
    assert targets()
    rejected(p, ".banner-dot{width:10px}", targets)
    for selector in (".lc-uni__badge--sell", ".badge-success", ".badge-danger", ".badge-warning"):
        assert p.locator(selector).evaluate(contrast) >= 4.5, selector
    rejected(p, ".badge-success{color:#fff}", lambda: p.locator(".badge-success").evaluate(contrast) >= 4.5)
    p.locator("#open-filter-modal").click()
    p.set_viewport_size({"width": 1024, "height": 768})
    p.wait_for_function("!document.querySelector('#filter-modal').inert && !document.getElementById('outside').closest('[inert]') && !document.body.style.overflow")
    assert not errors, errors
    # Check actual parent bounds. Global overflow clipping can hide a wider child.
    p.goto("about:blank")
    p.set_content("""<!doctype html><html dir=rtl lang=fa><style>""" + styles + """</style>
      <main id="main-content"><div class="container">
        <div class="home-main-layout" id="home-sliders-area">
          <div class="home-main-content"><section class="home-listings-section--newest">
            <div class="listings-rows-container"><div class="listings-row-wrapper">
              <div id="newest-listings-row" class="listings-scroll-row">
                <div class="listings-scroll-card"><article class="listing-card lc-uni">عنوان آگهی</article></div>
              </div></div></div>
          </section></div></div>
        <div class="all-listings-map-toggle">
          <button class="btn btn-outline" id="open-filter-modal">فیلترها</button>
          <button class="btn btn-outline" id="toggle-listings-map">نمایش روی نقشه</button>
        </div>
        <nav class="pagination"><a href="#2" class="page-link">۲</a></nav>
        <div class="lv-price-badge-row"><div class="lv-price-col">
          <span class="lv-price">۱۲۵٬۰۰۰٬۰۰۰٬۰۰۰ تومان</span></div></div>
      </div></main>""")
    p.set_viewport_size({"width": 320, "height": 568})
    bounds = """() => [...document.querySelectorAll('.listing-card, #toggle-listings-map, .lv-price')].every(e=>{
      const r=e.getBoundingClientRect();
      return r.width>0 && r.left>=15 && r.right<=305 && e.scrollWidth<=e.clientWidth+1;
    })"""
    assert p.evaluate(bounds)
    p.evaluate(scale)
    assert p.evaluate(bounds)
    assert p.locator(".page-link").evaluate("e=>e.scrollHeight<=e.clientHeight+1 && e.offsetHeight>=44")
    rejected(p, ".home-main-content{min-width:126%!important}", lambda: p.evaluate(bounds))
    rejected(p, ".lv-price{white-space:nowrap}", lambda: p.evaluate(bounds))
    fees = source("installment-swap.php")
    fee_css = fees.split("<style>", 1)[1].split("</style>", 1)[0]
    assert "padding:var(--fee-padding, var(--sp-10))" in fees
    p.set_content('<html dir=rtl><style>' + styles + fee_css + '</style>' + """
       <div class="container-md"><section class="card">
       <div class="card-body" style="padding:var(--fee-padding, var(--sp-10))">
       <table class="inst-fee-table"><tbody><tr>
       <td class="inst-fee-table__cell">وسایل نقلیه (خودرو، موتورسیکلت)</td>
       <td class="inst-fee-table__pct">۱٫۲۵٪</td>
       </tr></tbody></table></div></section></div></html>""")
    p.evaluate(scale)
    assert p.locator(".inst-fee-table__pct").evaluate("""e=>{
       const b=e.getBoundingClientRect(), c=e.closest('.card').getBoundingClientRect();
       return b.width>0 && b.left>=c.left && b.right<=c.right && getComputedStyle(e).whiteSpace==='nowrap'
    }""")
    p.set_content(source("offline.html").replace("</head>", "<style>"+styles+"</style></head>"))
    assert p.locator(".offline__btn").evaluate(contrast) >= 4.5
    form = source("auth/store-login.php").split('<form method="POST"', 1)[1].split('</form>', 1)[0]
    p.set_content('<form method="POST"' + re.sub(r"<\?.*?\?>", "", form, flags=re.S) + "</form>")
    for name in ("نام کاربری فروشگاه", "رمز عبور"):
        field = p.get_by_label(name, exact=True)
        assert field.count() == 1
        p.locator("label", has_text=name).click()
        assert field.evaluate("e => e === document.activeElement")
    print("PASS store sign-in accessible names and label activation")
    # Render the three store selects using the real helpers. No user or database access.
    store = subprocess.check_output(["php", "-r", """
        function h($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
        require 'includes/store.php';
        echo render_provider_type_select('provider_type', 'normal_store', 'form-control', 'request-provider-type');
        echo render_store_build_type_select('build_type', 'coded', 'form-control', 'request-build-type');
        echo render_store_type_select('store_type', 'both');
        if (str_contains(render_provider_type_select('provider_type'), ' id=')) exit(2);
    """]).decode()
    for template, prefix, minimum in [
        ("iso/edit", "need-", 5), ("profile/edit", "profile-", 9),
        ("store/request", "request-", 21), ("trades", "review-", 1)
    ]:
        html = re.sub(r"<\?.*?\?>", "", source(template + ".php"), flags=re.S)
        # Keep form markup only, stripping scripts, actions and unrelated page content.
        fields = re.findall(r"<label\b[^>]*>.*?</label>|<input\b[^>]*>|<(?:textarea|select)\b[^>]*>", html, re.S)
        markup = "".join(tag + ("</select>" if tag.startswith("<select") else
                               "</textarea>" if tag.startswith("<textarea") else "") for tag in fields)
        p.set_content(markup + (store if template == "store/request" else ""))
        labels = p.locator(f'label[for^="{prefix}"],label[for="seller-type"],label[for="store_type"]')
        assert labels.count() >= minimum, template
        assert labels.evaluate_all("""ls => ls.every(l => l.control && l.innerText.trim() &&
            document.querySelectorAll('#' + CSS.escape(l.htmlFor)).length === 1)"""), template
    for template, count in [("trades/view", 3), ("listings/map_view", 1)]:
        html = re.sub(r"<\?.*?\?>", "", source(template + ".php"), flags=re.S)
        tags = re.findall(r'<(?:div|h3) id="(?:room-[^"]+|neighborhood-label)"[^>]*>[^<]+</(?:div|h3)>'
                          r'|<select aria-label(?:ledby)?="[^"]+"[^>]*>', html)
        p.set_content("".join(tag + ("</select>" if tag.startswith("<select") else "") for tag in tags))
        assert p.get_by_role("combobox", name=re.compile(r"\S")).count() >= count, template
    print("PASS profile, needs, map, store and trade control names")
    # Check rendered text tokens on the light surfaces used in forms and offer steps.
    extra_styles = "".join(source("src/css/" + sheet + ".css") for sheet in (
        "clubs-create", "clubs-club", "clubs-page", "exchange-flow", "listing-wizard"))
    p.set_viewport_size({"width": 1440, "height": 900})
    p.set_content('<!doctype html><html lang="fa" dir="rtl"><style>' + styles + extra_styles + """</style><body data-white-surface>
      <span class="lv-chip lv-chip--gold">معاوضه</span>
      <div class="listing-mode-option__copy"><small>راهنمای نوع آگهی</small></div>
      <div class="club-field"><div class="form-hint">توضیحات</div></div>
      <span class="club-privacy__desc">دسترسی</span><span class="clubp-chat__on">آنلاین</span>
      <span class="clubs-rail__meta">زمان</span>
      <div class="ex-step is-active"><div class="ex-step__circle">۱</div>
      <div class="ex-step__label">تأیید</div></div>
      <a class="ex-btn ex-btn--swap">معاوضه</a>""")
    for selector in (".lv-chip--gold", "small", ".form-hint", ".club-privacy__desc",
                     ".clubp-chat__on", ".clubs-rail__meta", ".ex-step__label",
                     ".ex-step__circle", ".ex-btn--swap"):
        field = p.locator(selector)
        ratio = field.evaluate(contrast)
        assert ratio >= 4.5, (selector, ratio)
    print("PASS text ink on store, club, wizard and listing surfaces")
    b.close()
    print("PASS safe area, responsive reset, contrast and seven negative controls")
