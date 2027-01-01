"""Exercise the shared logout confirmation without submitting a live session."""
import os
from pathlib import Path
from urllib.parse import urlparse
from candidate_assets import live_document, serve_candidate_asset
from playwright.sync_api import sync_playwright

BASE = 'https://swaapin.ir'
CSS = Path('src/css/main.css').read_text(encoding='utf-8')
APP = Path('src/js/app.js').read_text(encoding='utf-8')
# Exercise the actual account CTA, in document flow before the sticky footer.
account = Path('my.php').read_text(encoding='utf8').split('class="my-logout">', 1)[1]
account_button = account[account.index('<button'):account.index('</button>') + 9]
assert '<?' not in account_button


def press_logout(page, selector):
    button = page.locator(selector)
    button.scroll_into_view_if_needed()
    button.evaluate("b=>b.scrollIntoView({block:'center',behavior:'instant'})")
    page.wait_for_function('''selector=>{
        const b=document.querySelector(selector), r=b.getBoundingClientRect();
        return [0.2,0.5,0.8].every(f=>b.contains(document.elementFromPoint(r.left+r.width*f,r.top+r.height/2)));
    }''', arg=selector, timeout=5000)
    button.click(timeout=5000)


OUT = Path('tmp/visual-artifacts')
OUT.mkdir(parents=True, exist_ok=True)

with sync_playwright() as pw:
    browser = pw.chromium.launch(headless=True, **({'channel': os.environ['VISUAL_BROWSER_CHANNEL']} if os.environ.get('VISUAL_BROWSER_CHANNEL') else {}))
    # Capture the same public shell for all widths. Each test still runs in a fresh context.
    shells = {}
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
            if path == '/' and r.request.is_navigation_request():
                if path not in shells:
                    response = live_document(r)
                    assert response.status == 200
                    shells[path] = response.text()
                html = shells[path].replace('</head>', '<link rel="stylesheet" href="/src/css/dashboard.css"></head>')
                assert '</main>' in html
                # Isolate the account controls from live marketplace lazy loading.
                start = html.index('<main ')
                end = html.index('</main>', start)
                html = html[:start] + f'''<main class="my-page">
                  <h1 class="my-title">حساب من</h1>
                  <div class="my-group">{'<a class="my-row" href="/dashboard">داشبورد</a>' * 16}</div>
                  <form class="my-logout" id="test-site-logout" method="POST" action="/auth/logout">
                    <input type="hidden" name="_csrf" value="isolated-fixture">
                    {account_button}
                  </form>
                  <form id="test-admin-logout" method="POST" action="/admin/logout.php">
                    <input type="hidden" name="_csrf" value="isolated-fixture">
                    <button type="submit">خروج مدیر</button>
                  </form>''' + html[end:]
                return r.fulfill(status=200, body=html, content_type='text/html; charset=utf-8')
            if path == '/src/css/dashboard.css': return r.fulfill(path='src/css/dashboard.css')
            if path == '/src/css/main.css': return r.fulfill(body=CSS, content_type='text/css')
            if path == '/src/js/app.js': return r.fulfill(body=APP, content_type='application/javascript')
            return serve_candidate_asset(r)

        page.route('**/*', route)
        page.goto(BASE + '/', wait_until='domcontentloaded', timeout=45000)
        page.wait_for_selector('.logout-confirm', state='attached', timeout=10000)
        press_logout(page, '#test-site-logout button')
        dialog = page.locator('.logout-confirm')
        assert dialog.evaluate('(e)=>e.open') and not requests, (page.url, requests, page.evaluate("document.querySelector('.logout-confirm')?.outerHTML.slice(0,200)"))
        assert dialog.locator('h2').inner_text() == 'خروج از حساب کاربری'
        assert dialog.evaluate('(e)=>e.getBoundingClientRect().right <= innerWidth')
        if width == 390: page.screenshot(path=str(OUT/'logout-confirm-390.png'))
        dialog.locator('.logout-confirm__cancel').click()
        assert not dialog.evaluate('(e)=>e.open') and not requests
        press_logout(page, '#test-site-logout button')
        page.keyboard.press('Escape')
        assert not dialog.evaluate('(e)=>e.open') and not requests
        press_logout(page, '#test-admin-logout button')
        assert dialog.evaluate('(e)=>e.open') and not requests
        dialog.locator('.logout-confirm__submit').click()
        page.wait_for_url('**/admin/logout.php')
        assert requests == ['/admin/logout.php'], requests
        print(f'PASS site/admin logout cancel, Escape, confirm at {width}px', flush=True)
        page.unroute_all(behavior='ignoreErrors')
        context.close()
    browser.close()
