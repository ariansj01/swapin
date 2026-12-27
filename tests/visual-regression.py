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
CURRENT_CSS = Path("src/css/main.css").read_text(encoding="utf8")
BASE_CSS = subprocess.check_output(["git", "show", f"{BASE}:src/css/main.css"]).decode("utf8")
CSS_DIGEST = hashlib.sha256(CURRENT_CSS.encode("utf8")).hexdigest()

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
        # A fresh browser per fixture avoids retaining the large shared CSS
        # across all 33 screenshots on a CI runner with limited memory.
        browser = pw.chromium.launch(headless=True, args=["--disable-dev-shm-usage"],
                                     **({"channel": channel} if channel else {}))
        for width in WIDTHS:
            key = f"{name}-{width}"
            print(f"visual fixture: {key}", flush=True)
            page = browser.new_page(viewport={"width": width, "height": 900}, device_scale_factor=1,
                                    service_workers="block", reduced_motion="reduce")
            page.set_content(html(markup, BASE_CSS))
            page.screenshot(path=str(OUT / f"{key}-base.png"))
            page.set_content(html(markup, CURRENT_CSS))
            page.screenshot(path=str(OUT / f"{key}-candidate.png"))
            geometry = page.evaluate("""() => ({width:document.documentElement.clientWidth,
              scroll:document.documentElement.scrollWidth,
              controls:[...document.querySelectorAll('.btn')]
                .filter(e=>getComputedStyle(e).display!=='none').map(e=>{
                const r=e.getBoundingClientRect();return {left:r.left,right:r.right,width:r.width};})})""")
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
