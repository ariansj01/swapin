"""Exercise the actual story viewer script against isolated public fixtures."""
import json
import os
import re
from pathlib import Path
from playwright.sync_api import sync_playwright

source = Path('includes/stories.php').read_text(encoding='utf-8')
style = re.search(r'<style>(.*?)</style>', source, re.S).group(1)
script = re.search(r'<script>(.*?)</script>', source, re.S).group(1)
data = [{'image': 'data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=',
         'title': f'استوری {number}', 'caption': '', 'link': ''} for number in range(1, 4)]
script = script.replace("<?= $json ?: '[]' ?>", json.dumps(data, ensure_ascii=False))
assert '<?=' not in script
buttons = ''.join(f'<button type="button" class="sw-story" data-story-index="{i % 3}">'
                  f'<span class="sw-story__ring">{i + 1}</span></button>' for i in range(13))
markup = f'''<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8"><style>{style}.container{{max-width:520px;margin:auto}}</style></head>
<body><section class="sw-stories"><div class="container"><div class="sw-stories__head">
<h2 class="sw-stories__title">استوری‌ها</h2><div class="sw-stories__controls">
<button type="button" data-stories-prev>قبلی</button><button type="button" data-stories-next>بعدی</button>
</div></div><div class="sw-stories__track" id="sw-stories-track" tabindex="0">{buttons}</div></div></section>
<div class="sw-story-modal" id="sw-story-modal" hidden aria-hidden="true"><div class="sw-story-modal__backdrop" data-story-close></div>
<div class="sw-story-modal__stage" role="dialog"><div class="sw-story-modal__bars" id="sw-story-bars"></div>
<header class="sw-story-modal__head"><img id="sw-story-avatar"><span id="sw-story-name"></span>
<button class="sw-story-modal__close" data-story-close>بستن</button></header>
<div class="sw-story-modal__media"><img id="sw-story-image"><button class="sw-story-modal__nav sw-story-modal__nav--prev" data-story-prev>قبلی</button>
<button class="sw-story-modal__nav sw-story-modal__nav--next" data-story-next>بعدی</button>
<div id="sw-story-bottom"><p id="sw-story-caption"></p><a id="sw-story-link"></a></div></div></div></div>
<script>{script}</script></body></html>'''

with sync_playwright() as pw:
    options = {'channel': os.environ['VISUAL_BROWSER_CHANNEL']} if os.environ.get('VISUAL_BROWSER_CHANNEL') else {}
    browser = pw.chromium.launch(headless=True, **options)
    for width in (320, 390, 768, 1440):
        page = browser.new_page(viewport={'width': width, 'height': 850})
        errors = []
        page.on('pageerror', lambda error: errors.append(str(error)))
        page.set_content(markup)
        origin = page.locator('.sw-story').nth(1)
        origin.click()
        modal = page.locator('#sw-story-modal')
        assert modal.is_visible()
        assert page.locator('#sw-story-name').inner_text() == 'استوری 2'
        assert page.locator('.sw-story-modal__close').evaluate('(e) => document.activeElement === e')
        assert page.locator('#sw-story-image').evaluate('(e) => getComputedStyle(e).objectFit') == 'contain'
        assert page.locator('.sw-story-modal__close').evaluate('(e) => e.getBoundingClientRect().width') >= 44
        if width in (390, 1440):
            output = Path('tmp/visual-artifacts')
            output.mkdir(parents=True, exist_ok=True)
            page.screenshot(path=str(output / f'story-viewer-{width}.png'))
        page.locator('[data-story-next]').click()
        assert page.locator('#sw-story-name').inner_text() == 'استوری 3'
        page.locator('[data-story-prev]').click()
        assert page.locator('#sw-story-name').inner_text() == 'استوری 2'
        page.locator('.sw-story-modal__close').press('Escape')
        assert not modal.is_visible()
        assert origin.evaluate('(e) => document.activeElement === e')
        assert page.locator('#sw-stories-track').evaluate('(e) => e.scrollWidth > e.clientWidth')
        if width > 560:
            page.locator('[data-stories-next]').click()
            page.wait_for_function('document.querySelector("#sw-stories-track").scrollLeft < -1')
        assert not errors, (width, errors)
        print(f'PASS story viewer at {width}px')
        page.close()
    browser.close()
