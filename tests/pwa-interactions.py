"""Read-only PWA interaction acceptance with candidate CSS and public routes.

Browser POSTs are blocked. The application never receives test form submissions.
"""
import os
from pathlib import Path
from playwright.sync_api import sync_playwright

CSS = Path('src/css/main.css').read_text(encoding='utf-8')
APP_JS = Path('src/js/app.js').read_text(encoding='utf-8')


def browser_options():
    channel = os.environ.get('VISUAL_BROWSER_CHANNEL')
    return {'channel': channel} if channel else {}


with sync_playwright() as pw:
    browser = pw.chromium.launch(headless=True, **browser_options())
    for width in (320, 390, 768, 1440):
        page = browser.new_page(viewport={'width': width, 'height': 850}, service_workers='block')
        errors = []
        css_hits = []
        page.on('pageerror', lambda error: errors.append(str(error)))

        def route(request):
            if request.request.method != 'GET':
                return request.abort()
            if '/src/css/main.css' in request.request.url:
                css_hits.append(request.request.url)
                return request.fulfill(body=CSS, content_type='text/css')
            if '/src/js/app.js' in request.request.url:
                return request.fulfill(body=APP_JS, content_type='application/javascript')
            return request.continue_()

        page.route('**/*', route)
        page.goto('https://swaapin.ir/', wait_until='domcontentloaded', timeout=30000)
        page.locator('#city-select-btn').wait_for()
        assert css_hits, 'Candidate CSS was not loaded'

        if width <= 768:
            menu = page.locator('#mobile-drawer')
            toggle = page.locator('#nav-hamburger')
            assert menu.get_attribute('inert') is not None
            toggle.click()
            assert menu.evaluate('(e) => e.classList.contains("is-open")')
            assert toggle.get_attribute('aria-expanded') == 'true'
            page.locator('#nav-hamburger-close').click()
            assert menu.get_attribute('inert') is not None
            assert toggle.get_attribute('aria-expanded') == 'false'

            ai_toggle = page.locator('#mobile-ai-dropdown-btn')
            ai_menu = page.locator('#mobile-ai-submenu')
            ai_toggle.click()
            assert ai_toggle.get_attribute('aria-expanded') == 'true'
            assert ai_menu.evaluate('(e) => e.classList.contains("open")')
            ai_toggle.click()
            assert ai_toggle.get_attribute('aria-expanded') == 'false'
            assert not ai_menu.evaluate('(e) => e.classList.contains("open")')

        city_button = page.locator('#city-select-btn')
        city_button.click()
        city_menu = page.locator('#city-select-menu')
        assert city_menu.is_visible()
        colors = city_menu.evaluate('''(e) => {
          const item = e.querySelector('button');
          const rgb = (value) => value.match(/[\\d.]+/g).slice(0, 3).map(Number);
          const light = (value) => rgb(value).map(c => {
            c /= 255; return c <= .04045 ? c / 12.92 : ((c + .055) / 1.055) ** 2.4;
          }).reduce((sum, c, i) => sum + c * [.2126, .7152, .0722][i], 0);
          const a = light(getComputedStyle(e).backgroundColor);
          const b = light(getComputedStyle(item).color);
          return {contrast: (Math.max(a, b) + .05) / (Math.min(a, b) + .05),
                  menu: e.getBoundingClientRect().toJSON()};
        }''')
        assert colors['contrast'] >= 4.5, colors
        assert colors['menu']['left'] >= -1 and colors['menu']['right'] <= width + 1, colors
        city_button.click()
        assert not city_menu.is_visible()

        page.get_by_role('button', name='مشاهده استوری').first.click()
        story = page.locator('.sw-story-modal')
        assert story.is_visible()
        page.locator('body').press('Escape')
        assert not story.is_visible()

        page.goto('https://swaapin.ir/iran', wait_until='domcontentloaded', timeout=30000)
        filter_open = page.locator('#open-filter-modal')
        if filter_open.is_visible():
            filter_open.click()
            filter_panel = page.locator('#filter-modal')
            assert filter_panel.evaluate('(e) => e.classList.contains("open")')
            assert page.evaluate('document.body.style.overflow') == 'hidden'
            page.locator('#close-filter-modal').press('Escape')
            assert not filter_panel.evaluate('(e) => e.classList.contains("open")')
            assert page.evaluate('document.body.style.overflow') == ''
            assert filter_open.evaluate('(e) => document.activeElement === e')

        assert not errors, (width, errors)
        print(f'PASS PWA menu, AI menu, city, story, filters at {width}px')
        page.close()
    browser.close()
