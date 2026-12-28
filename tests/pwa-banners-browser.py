"""Keep PWA prompts clear of the mobile navigation and safe area."""
import os
from pathlib import Path
from playwright.sync_api import sync_playwright

css = Path('src/css/main.css').read_text(encoding='utf-8')
markup = f'''<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><style>{css}</style></head>
<body><nav class="mobile-bottom-nav" aria-label="ناوبری موبایل">
<a class="mobile-bottom-nav__item" href="#">خانه</a>
<button class="mobile-bottom-nav__btn" type="button">هوش مصنوعی</button>
<a class="mobile-bottom-nav__item" href="#">حساب من</a></nav>
<div class="pwa-notify-hint"><div class="pwa-install-banner__inner">
<p class="pwa-install-banner__text">راهنمای اعلان‌ها</p>
<button class="btn btn-accent btn-sm" type="button">باشه</button></div></div></body></html>'''

with sync_playwright() as pw:
    options = {'channel': os.environ['VISUAL_BROWSER_CHANNEL']} if os.environ.get('VISUAL_BROWSER_CHANNEL') else {}
    browser = pw.chromium.launch(headless=True, **options)
    for banner_class in ('pwa-notify-hint', 'pwa-install-banner'):
      for width, height in ((320, 568), (390, 850), (768, 850), (991, 850)):
        page = browser.new_page(viewport={'width': width, 'height': height})
        page.set_content(markup.replace('class="pwa-notify-hint"', f'class="{banner_class}"'))
        page.add_style_tag(content=f'.{banner_class} {{animation: none !important}}')
        bounds = page.evaluate('''() => {
          const nav = document.querySelector('.mobile-bottom-nav').getBoundingClientRect();
          const hint = document.querySelector('.pwa-install-banner, .pwa-notify-hint').getBoundingClientRect();
          return {navTop:nav.top, hintBottom:hint.bottom, hintHeight:hint.height,
            viewportHeight:innerHeight,
            overflow:document.documentElement.scrollWidth > innerWidth + 1};
        }''')
        assert bounds['hintBottom'] <= bounds['navTop'] + 1, (width, bounds)
        assert bounds['hintHeight'] <= height * .4 + 1, (width, bounds)
        assert not bounds['overflow'], (width, bounds)
        page.locator('.mobile-bottom-nav__btn').click()
        print(f'PASS {banner_class} clears mobile navigation at {width}px')
        page.close()
    browser.close()
