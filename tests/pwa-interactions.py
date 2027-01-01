"""Read-only PWA interaction acceptance with candidate CSS and public routes.

Browser POSTs are blocked. The application never receives test form submissions.
"""
import os
import re
from pathlib import Path
from urllib.parse import urlparse
from candidate_assets import live_document, serve_candidate_asset
from playwright.sync_api import sync_playwright

CSS = Path('src/css/main.css').read_text(encoding='utf-8')
APP_JS = Path('src/js/app.js').read_text(encoding='utf-8')
LAYOUT = Path('includes/layout.php').read_text(encoding='utf-8')
SEARCH_LINK = re.search(r"echo '(<button[^']*id=\"mobile-search-link\"[^']*</button>)';", LAYOUT).group(1)
assert re.search(r'id="close-filter-modal"[^>]*aria-label="بستن فیلترها"',
                 Path('listings/all.php').read_text(encoding='utf-8'))


def browser_options():
    channel = os.environ.get('VISUAL_BROWSER_CHANNEL')
    return {'channel': channel} if channel else {}


with sync_playwright() as pw:
    browser = pw.chromium.launch(headless=True, **browser_options())
    public_pages = {}
    for width in (320, 390, 768, 1440):
        page = browser.new_page(viewport={'width': width, 'height': 850}, service_workers='block')
        errors = []
        css_hits = []
        js_hits = []
        page.on('pageerror', lambda error: errors.append(str(error)))

        def route(request):
            if request.request.method != 'GET':
                return request.abort()
            parsed = urlparse(request.request.url)
            if request.request.is_navigation_request() and parsed.netloc == 'swaapin.ir' and parsed.path in ('/', '/iran'):
                path = parsed.path
                if path not in public_pages:
                    response = live_document(request)
                    assert response.status == 200, (path, response.status)
                    public_pages[path] = response.text()
                html = public_pages[path]
                if path == '/' and 'id="mobile-search-link"' not in html:
                    html = html.replace('<nav class="mobile-drawer__nav">',
                                        '<nav class="mobile-drawer__nav">' + SEARCH_LINK, 1)
                return request.fulfill(status=200, body=html, content_type='text/html; charset=utf-8')
            if '/src/css/main.css' in request.request.url:
                css_hits.append(request.request.url)
                return request.fulfill(body=CSS, content_type='text/css')
            if '/src/js/app.js' in request.request.url:
                js_hits.append(request.request.url)
                return request.fulfill(body=APP_JS, content_type='application/javascript')
            return serve_candidate_asset(request)

        page.route('**/*', route)
        page.goto('https://swaapin.ir/', wait_until='domcontentloaded', timeout=30000)
        page.locator('#city-select-btn').wait_for()
        assert css_hits, 'Candidate CSS was not loaded'
        assert js_hits, 'Candidate JS was not loaded'
        header_search = page.locator('.navbar-searchbar-form__submit').bounding_box()
        assert header_search['height'] >= (44 if width <= 768 else 40), header_search
        if width == 1440:
            assert page.locator('.home-sidebar-apply-btn').bounding_box()['height'] >= 44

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

            toggle.click()
            page.locator('#mobile-search-link').click()
            assert menu.get_attribute('inert') is not None
            search_modal = page.locator('#search-modal')
            search_modal.wait_for(state='visible', timeout=5000)
            close_target = page.locator('#search-modal-close').bounding_box()
            assert close_target['width'] >= 44 and close_target['height'] >= 44, close_target
            try:
                page.wait_for_function("document.activeElement?.id === 'search-modal-input'", timeout=5000)
            except Exception:
                print('search focus diagnostics', width, page.evaluate('''() => ({
                  active: document.activeElement?.id,
                  modal: document.getElementById('search-modal')?.className,
                  drawer: document.getElementById('mobile-drawer')?.className,
                  bodyOverflow: document.body.style.overflow,
                  inputVisible: getComputedStyle(document.getElementById('search-modal-input')).visibility,
                  inputDisplay: getComputedStyle(document.getElementById('search-modal-input')).display
                })'''))
                raise
            page.keyboard.press('Escape')
            search_modal.wait_for(state='hidden', timeout=5000)
            assert toggle.evaluate('(e) => document.activeElement === e')
            toggle.click()
            page.locator('#mobile-search-link').click()
            page.locator('#search-modal-close').click()
            search_modal.wait_for(state='hidden', timeout=5000)
            assert toggle.evaluate('(e) => document.activeElement === e')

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
            assert filter_open.bounding_box()['height'] >= 44
            filter_open.click()
            filter_panel = page.locator('#filter-modal')
            assert filter_panel.evaluate('(e) => e.classList.contains("open")')
            assert page.evaluate('document.body.style.overflow') == 'hidden'
            filter_close = page.locator('#close-filter-modal')
            # Wait for the transformed drawer to settle before measuring CSS pixels.
            filter_panel.evaluate("e => Promise.all(e.getAnimations().map(a=>a.finished))")
            assert filter_close.evaluate("e=>e===document.activeElement")
            close_target = filter_close.bounding_box()
            assert close_target['width'] >= 44 and close_target['height'] >= 44, close_target
            page.locator('#close-filter-modal').press('Escape')
            assert not filter_panel.evaluate('(e) => e.classList.contains("open")')
            assert page.evaluate('document.body.style.overflow') == ''
            assert filter_open.evaluate('(e) => document.activeElement === e')

        assert not errors, (width, errors)
        print(f'PASS PWA menu, AI menu, city, story, filters at {width}px')
        page.close()
    browser.close()
