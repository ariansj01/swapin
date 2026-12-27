"""Deterministic shared-UI screenshot comparison against the approved base commit."""
import hashlib
import json
import os
import subprocess
from pathlib import Path

from PIL import Image, ImageChops
from playwright.sync_api import sync_playwright

BASE = os.environ.get("VISUAL_BASE_SHA", "origin/main")
OUT = Path(os.environ.get("VISUAL_OUTPUT", "tmp/visual-artifacts"))
APPROVALS = json.loads(Path("tests/visual-approved-diffs.json").read_text(encoding="utf8"))
WIDTHS = (320, 360, 375, 390, 414, 430, 768, 1024, 1280, 1440, 1920)
STYLE_PATHS = ("src/css/main.css", "src/css/listing-wizard.css",
               "src/css/listing-view-desktop.css", "src/css/listing-view-mobile.css")
CURRENT_STYLES = {path: Path(path).read_text(encoding="utf8") for path in STYLE_PATHS}
BASE_STYLES = {path: subprocess.check_output(["git", "show", f"{BASE}:{path}"]).decode("utf8")
               for path in STYLE_PATHS}
CSS_DIGEST = hashlib.sha256("".join(CURRENT_STYLES[path] for path in STYLE_PATHS).encode("utf8")).hexdigest()
EXTRA_STYLES = {
    "wizard": ("src/css/listing-wizard.css",),
    "listing_detail": ("src/css/listing-view-desktop.css", "src/css/listing-view-mobile.css"),
}

FIXTURES = {
    "home": """
      <header class='navbar' style='position:relative'><div class='navbar-inner'>
        <a class='navbar-brand'>سواپین</a><nav class='navbar-nav'>
        <a class='navbar-nav__link'>دسته‌بندی</a><a class='navbar-nav__link'>آگهی‌ها</a></nav>
        <a class='btn btn-primary'>ثبت آگهی</a></div></header>
      <main class='container section-sm'><h1>معاوضه کالا در سواپین</h1>
        <p>کالای مورد نظر خود را پیدا کنید و یک پیشنهاد واقعی ثبت کنید.</p>
        <a class='btn btn-primary btn-lg'>شروع ثبت آگهی</a></main>
    """,
    "listings": """
      <main class='section-sm'><div class='container all-listings-layout'>
        <aside class='all-listings-sidebar'>فیلترهای آگهی</aside>
        <section class='all-listings-results'><h1>آگهی‌های تازه</h1>
          <div class='all-listings-grid'>
            <article class='all-page-listing-card listing-card--v2'>
              <div class='lc-media-wrapper fixture-image'></div>
              <div class='lc-content'><h3 class='lc-title'>دوچرخه شهری سالم</h3>
                <div class='lc-want-box'><span class='lc-want-text'>معاوضه با کالای مشابه</span></div>
                <div class='lc-value-row'>قیمت: ۸۵,۰۰۰,۰۰۰ تومان</div>
                <div class='lc-meta'>تهران · ۴ روز پیش</div>
                <a class='lc-cta btn btn-primary'>مشاهده آگهی</a></div>
            </article>
          </div>
        </section></div></main>
    """,
    "form": """
      <main class='container-sm section-sm'><h1>ثبت آگهی</h1>
        <label for='title'>عنوان کالا</label><input id='title' value='کالای نمونه'>
        <p>برای ادامه، اطلاعات الزامی را تکمیل کنید.</p>
        <button class='btn btn-primary' disabled>ادامه</button>
      </main>
    """,
    "login": """
      <main style='min-height:calc(100vh - 130px);display:flex;align-items:center;padding:32px 0'>
      <div class='container-sm' style='width:80vh'>
        <div class='card' style='max-width:440px;margin:0 auto;min-height:520px'>
          <div class='card-body'><div class='text-center mb-8'><strong>سواپین</strong></div>
            <h1 class='text-center'>ورود / ثبت‌نام</h1>
            <form><div class='form-group'><label class='form-label' for='login-phone'>شماره تلفن</label>
              <input id='login-phone' class='form-control login-input-tall' type='tel' value=''></div>
              <button class='btn btn-primary w-100 btn-lg' type='button'>ارسال کد</button></form>
          </div></div></div></main>
    """,
    "wizard": """
      <main class='wizard-page listing-create-page'><header class='wizard-header'>
        <div class='wizard-container'><div class='stepper'><div class='stepper-step active'>
          <span class='stepper-circle'></span><span class='stepper-label'>نوع آگهی</span>
        </div></div></div></header><div class='wizard-container'><div class='wizard-card'>
          <section class='wizard-step'><h1 class='wizard-step-title'>با کالای خود چه کاری می‌خواهید انجام دهید؟</h1>
            <div class='listing-mode-switch'><label class='listing-mode-option'>
              <span class='listing-mode-option__inner'><span class='listing-mode-option__copy'>فروش</span></span>
            </label><label class='listing-mode-option'><span class='listing-mode-option__inner'>
              <span class='listing-mode-option__copy'>معاوضه</span></span></label></div>
          </section><div class='wizard-footer'><div class='wizard-footer-right'>
            <button id='wizard-next-btn' class='wizard-btn wizard-btn-primary' disabled>ادامه</button>
          </div></div></div></div></main>
    """,
    "listing_detail": """
      <main id='main-content' class='lv-mobile'><div class='lv-gallery'><div class='lv-gallery__track'>
        <div class='lv-gallery__slide fixture-image'></div></div>
        <div class='lv-gallery__toolbar'><button class='lv-gallery__btn'>بازگشت</button></div>
      </div><div class='lv-body'><div class='lv-header-mobile'><div class='lv-header-content'>
        <h1 class='lv-title'>گوشی سالم با جعبه و لوازم</h1></div></div>
        <section class='lv-section'><h2 class='lv-section__title'>درباره کالا</h2>
          <div class='lv-section__card'><p class='lv-desc'>کالای سالم و آماده معاوضه</p></div></section>
      </div><div class='lv-bottom-bar lv-bottom-bar--dual'>
        <button class='lv-bottom-bar__btn lv-bottom-bar__btn--buy'>ورود برای خرید</button>
        <button class='lv-bottom-bar__btn'>درخواست معاوضه</button></div></main>
      <main id='main-content-desktop' class='lv-desktop'><div class='container'>
        <div class='lv-main-grid'><div class='lv-content-col'><section class='lv-details-section'>
          <div class='lv-title-row'><h1 class='lv-title'>گوشی سالم با جعبه و لوازم</h1></div>
          <div class='lv-action-row'><button class='lv-row-btn lv-row-btn--primary'>ورود برای خرید</button>
            <button class='lv-row-btn lv-row-btn--swap'>درخواست معامله</button></div>
        </section></div></div></div></main>
    """,
    "navigation": """
      <header class='navbar' style='position:relative'><div class='navbar-inner'>
        <a class='navbar-brand'>سواپین</a><nav class='navbar-nav'><a class='navbar-nav__link'>آگهی‌ها</a></nav>
        <button class='btn btn-primary'>ثبت آگهی</button></div></header>
      <main class='container section-sm'><h1>مسیرهای اصلی</h1></main>
      <nav class='mobile-bottom-nav' aria-label='ناوبری موبایل'>
        <a class='mobile-bottom-nav__item'>خانه</a><a class='mobile-bottom-nav__item'>معامله</a>
        <a class='mobile-bottom-nav__item mobile-bottom-nav__item--fab'><span class='mobile-bottom-nav__fab'>+</span></a>
        <a class='mobile-bottom-nav__item'>جست‌وجو</a><a class='mobile-bottom-nav__item'>پروفایل</a>
      </nav>
    """,
}


def html(markup, css):
    # The fixture has no external data, animations, font download or network requests.
    return ("<!doctype html><html lang='fa' dir='rtl'><meta charset='utf-8'>"
            "<style>" + css + "</style><style>*{animation:none!important;transition:none!important}"
            ".fixture-image{aspect-ratio:4/3;background:#dbe4ed;margin-bottom:12px}"
            "</style><body>" + markup + "</body></html>")


OUT.mkdir(parents=True, exist_ok=True)
failures = []
with sync_playwright() as pw:
    channel = os.environ.get("VISUAL_BROWSER_CHANNEL")
    for name, markup in FIXTURES.items():
        style_paths = (STYLE_PATHS[0],) + EXTRA_STYLES.get(name, ())
        base_css = "\n".join(BASE_STYLES[path] for path in style_paths)
        current_css = "\n".join(CURRENT_STYLES[path] for path in style_paths)
        # A fresh browser per fixture avoids retaining the large shared CSS
        # across all 33 screenshots on a CI runner with limited memory.
        browser = pw.chromium.launch(headless=True, args=["--disable-dev-shm-usage"],
                                     **({"channel": channel} if channel else {}))
        for width in WIDTHS:
            key = f"{name}-{width}"
            print(f"visual fixture: {key}", flush=True)
            page = browser.new_page(viewport={"width": width, "height": 900}, device_scale_factor=1,
                                    service_workers="block", reduced_motion="reduce")
            page.set_content(html(markup, base_css))
            page.screenshot(path=str(OUT / f"{key}-base.png"))
            page.set_content(html(markup, current_css))
            page.screenshot(path=str(OUT / f"{key}-candidate.png"))
            geometry = page.evaluate("""() => ({width:document.documentElement.clientWidth,
              scroll:document.documentElement.scrollWidth,
              controls:[...document.querySelectorAll('.btn, .wizard-btn, .lv-bottom-bar__btn, .lv-row-btn, .mobile-bottom-nav__item')]
                .map(e=>e.getBoundingClientRect()).filter(r=>r.width>0&&r.height>0)
                .map(r=>({left:r.left,right:r.right,width:r.width}))})""")
            if geometry["scroll"] > geometry["width"] + 1 or any(
                c["width"] < 40 or c["left"] < -1 or c["right"] > width + 1
                for c in geometry["controls"]
            ):
                failures.append(f"{key}: overflow or clipped CTA")
            if name == "listings":
                bounds = page.evaluate("""() => {
                  const parent=document.querySelector('.all-listings-layout').getBoundingClientRect();
                  const card=document.querySelector('.all-page-listing-card').getBoundingClientRect();
                  const parts=[...document.querySelectorAll('.all-page-listing-card .lc-title, .all-page-listing-card .lc-media-wrapper, .all-page-listing-card .lc-want-box, .all-page-listing-card .lc-value-row, .all-page-listing-card .lc-meta')]
                    .map(e=>({class:e.className,left:e.getBoundingClientRect().left,right:e.getBoundingClientRect().right}));
                  return {parent:[parent.left,parent.right],card:[card.left,card.right],parts};
                }""")
                if bounds["card"][0] < bounds["parent"][0] - 1 or bounds["card"][1] > bounds["parent"][1] + 1:
                    failures.append(f"{key}: listing card extends beyond layout {bounds}")
                if any(p["left"] < bounds["parent"][0] - 1 or p["right"] > bounds["parent"][1] + 1 for p in bounds["parts"]):
                    failures.append(f"{key}: listing content extends beyond layout {bounds}")
            base = Image.open(OUT / f"{key}-base.png").convert("RGB")
            current = Image.open(OUT / f"{key}-candidate.png").convert("RGB")
            diff = ImageChops.difference(base, current)
            diff.save(OUT / f"{key}-diff.png")
            changed_pixels = sum(1 for pixel in diff.getdata() if pixel != (0, 0, 0))
            if changed_pixels > 10:
                if CSS_DIGEST != APPROVALS.get("css_sha256") or key not in APPROVALS.get("approved_fixtures", []):
                    failures.append(f"{key}: {changed_pixels} changed pixels require reviewed screenshot approval")
            page.close()
        browser.close()

if failures:
    raise SystemExit("\n".join(failures))
print(f"PASS visual comparison: {len(FIXTURES) * len(WIDTHS)} fixed screenshots")
