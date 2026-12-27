"""Exercise the shared logout confirmation without submitting a live session."""
import os
from pathlib import Path
from urllib.parse import urlparse
from playwright.sync_api import sync_playwright

BASE = 'https://swaapin.ir'
CSS = Path('src/css/main.css').read_text(encoding='utf-8')
APP = Path('src/js/app.js').read_text(encoding='utf-8')
OUT = Path('tmp/visual-artifacts')
OUT.mkdir(parents=True, exist_ok=True)

with sync_playwright() as pw:
    browser = pw.chromium.launch(headless=True, **({'channel': os.environ['VISUAL_BROWSER_CHANNEL']} if os.environ.get('VISUAL_BROWSER_CHANNEL') else {}))
    for width in (320, 390, 768, 1440):
        context = browser.new_context(viewport={'width': width, 'height': 844},
            locale='fa-IR', service_workers='block', reduced_motion='reduce')
        page = context.new_page()
        requests = []

        def route(r):
            parsed = urlparse(r.request.url)
            path = parsed.path
            if r.request.method != 'GET':
                if path in ('/auth/logout', '/admin/logout.php'):
                    requests.append(path)
                return r.fulfill(status=200, body='POST intercepted in isolated browser', content_type='text/plain')
            if parsed.netloc != 'swaapin.ir': return r.abort()
            if path == '/':
                response = r.fetch(timeout=30000)
                html = response.text().replace('</body>', '''
                  <form id="test-site-logout" method="POST" action="/auth/logout">
                    <input type="hidden" name="_csrf" value="isolated-fixture">
                    <button type="submit">خروج از حساب</button>
                  </form>
                  <form id="test-admin-logout" method="POST" action="/admin/logout.php">
                    <input type="hidden" name="_csrf" value="isolated-fixture">
                    <button type="submit">خروج مدیر</button>
                  </form></body>''')
                return r.fulfill(status=200, body=html, content_type='text/html; charset=utf-8')
            if path == '/src/css/main.css': return r.fulfill(body=CSS, content_type='text/css')
            if path == '/src/js/app.js': return r.fulfill(body=APP, content_type='application/javascript')
            return r.continue_()

        page.route('**/*', route)
        page.goto(BASE + '/', wait_until='domcontentloaded', timeout=45000)
        page.wait_for_selector('.logout-confirm', state='attached', timeout=10000)
        page.locator('#test-site-logout button').click()
        dialog = page.locator('.logout-confirm')
        assert dialog.evaluate('(e)=>e.open') and not requests, (page.url, requests, page.evaluate("document.querySelector('.logout-confirm')?.outerHTML.slice(0,200)"))
        assert dialog.locator('h2').inner_text() == 'خروج از حساب کاربری'
        assert dialog.evaluate('(e)=>e.getBoundingClientRect().right <= innerWidth')
        if width == 390: page.screenshot(path=str(OUT/'logout-confirm-390.png'))
        dialog.locator('.logout-confirm__cancel').click()
        assert not dialog.evaluate('(e)=>e.open') and not requests
        page.locator('#test-site-logout button').click()
        page.keyboard.press('Escape')
        assert not dialog.evaluate('(e)=>e.open') and not requests
        page.locator('#test-admin-logout button').click()
        assert dialog.evaluate('(e)=>e.open') and not requests
        dialog.locator('.logout-confirm__submit').click()
        page.wait_for_url('**/admin/logout.php')
        assert requests == ['/admin/logout.php'], requests
        print(f'PASS site/admin logout cancel, Escape, confirm at {width}px', flush=True)
        page.unroute_all(behavior='ignoreErrors')
        context.close()
    browser.close()
