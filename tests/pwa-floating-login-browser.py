"""PWA floating controls and login layout, with read-only public HTML and candidate assets."""
import os
from pathlib import Path
from urllib.parse import urlparse
from candidate_assets import live_document, serve_candidate_asset
from playwright.sync_api import sync_playwright

BASE = 'https://swaapin.ir'
CSS = Path('src/css/main.css').read_text(encoding='utf-8')
APP = Path('src/js/app.js').read_text(encoding='utf-8')
CORE = Path('src/js/pwa/pwa-core.js').read_text(encoding='utf-8')
ANDROID = Path('src/js/pwa/pwa-android.js').read_text(encoding='utf-8')
LOGIN = Path('auth/login.php').read_text(encoding='utf-8')
assert 'class="auth-login-page"' in LOGIN and 'class="card auth-login-card"' in LOGIN
OUT = Path('tmp/visual-artifacts')
OUT.mkdir(parents=True, exist_ok=True)
ANDROID_UA = ('Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 '
              '(KHTML, like Gecko) Chrome/125.0.0.0 Mobile Safari/537.36')
WIDTHS = ((320, 568), (360, 740), (375, 812), (390, 844), (414, 896),
          (430, 932), (768, 1024), (900, 700), (1024, 768), (1440, 900))
pages = {}

def check_login_touches(page, width, height, stage):
    field = page.locator('#login-phone, .otp-group__digit').first
    field.focus()
    page.evaluate("""() => {
      window.testLoginTaps = 0;
      window.tapTrace = [];
      for (const type of ['touchstart','touchend','touchcancel','click']) {
        document.addEventListener(type, event => {
          window.tapTrace.push([type, event.target.tagName,
            !!event.target.closest('#sendBtn, #otpForm button[type=submit]'),
            Math.round(scrollY), Math.round(visualViewport.height)]);
        }, true);
      }
      document.addEventListener('click', event => {
        event.preventDefault();
        event.stopImmediatePropagation();
        if (event.target.closest('#sendBtn, #otpForm button[type=submit]')) window.testLoginTaps++;
      }, true);
    }""")
    assert page.evaluate('!SwaapinPWA.showNotifyHint() && !SwaapinPWA.canShowInstallBanner()')
    page.evaluate('document.fonts.ready.then(() => true)')
    for count, short in enumerate((568, 640, 740, 325, 400, 442), 1):
        page.set_viewport_size({'width':width, 'height':short})
        field.focus()
        page.wait_for_function("""() => document.body.classList.contains('auth-login-keyboard-open')
          === (innerHeight < 510)""")
        # A resize can schedule a second scroll after the first successful hit test.
        page.evaluate("""() => {window.tapTrace = []; window.stableSince = performance.now();
          window.lastGeometry = null;}""")
        page.wait_for_function("""() => {
          const button = document.querySelector('#sendBtn,#otpForm button[type=submit]');
          const b = button.getBoundingClientRect();
          const f = document.querySelector('#login-phone,.otp-group').getBoundingClientRect();
          const current = [innerWidth, innerHeight, visualViewport.height, visualViewport.offsetTop,
            b.x, b.y, b.width, b.height, f.y, scrollY].join(',');
          if (current !== window.lastGeometry) {
            window.lastGeometry = current;
            window.stableSince = performance.now();
          }
          if (performance.now() - window.stableSince < 300) return false;
          return f.top >= document.querySelector('.navbar-top').getBoundingClientRect().bottom &&
            b.bottom <= innerHeight && b.top >= f.bottom &&
            [b.left+12, b.x+b.width/2, b.right-12].every(x =>
              [b.top+9, b.y+b.height/2, b.bottom-9].every(y => button.contains(document.elementFromPoint(x,y))));
        }""", timeout=3500)
        if width == 390 and short == 400:
            page.screenshot(path=str(OUT/f'login-{stage}-compact.png'))
        box = page.locator('#sendBtn, #otpForm button[type=submit]').bounding_box()
        page.touchscreen.tap(box['x'] + box['width']/2, box['y'] + box['height']/2)
        try:
            page.wait_for_function('count => window.testLoginTaps === count', arg=count, timeout=1500)
        except Exception as exc:
            raise AssertionError((stage, width, short, box, page.evaluate(
                '() => [window.testLoginTaps, window.tapTrace, window.lastGeometry]'))) from exc
    page.set_viewport_size({'width':width, 'height':height})
    field.focus()
    # A mobile keyboard may shrink visualViewport without resizing the layout.
    page.evaluate("""() => {
      Object.defineProperty(visualViewport,'height',{configurable:true,value:310});
      visualViewport.dispatchEvent(new Event('resize'));
    }""")
    page.wait_for_function("""() => {
        const btn = document.querySelector('#sendBtn,#otpForm button[type=submit]');
        const b = btn.getBoundingClientRect();
        const f = document.querySelector('#login-phone,.otp-group').getBoundingClientRect();
        return document.body.classList.contains('auth-login-keyboard-open') &&
          f.top >= document.querySelector('.navbar-top').getBoundingClientRect().bottom &&
          b.bottom <= visualViewport.height &&
          btn.contains(document.elementFromPoint(b.x+b.width/2,b.y+b.height/2));
    }""", timeout=3500)
    page.evaluate("""() => {
      delete visualViewport.height;
      visualViewport.dispatchEvent(new Event('resize'));
    }""")
    page.wait_for_function("!document.body.classList.contains('auth-login-keyboard-open')")

def browser_options():
    channel = os.environ.get('VISUAL_BROWSER_CHANNEL')
    return {'channel': channel} if channel else {}

def geometry(page):
    return page.evaluate('''() => {
      const box = (selector) => {
        const el = document.querySelector(selector);
        if (!el || el.hidden || getComputedStyle(el).display === 'none' || getComputedStyle(el).visibility === 'hidden') return null;
        const r = el.getBoundingClientRect();
        return {left:r.left,right:r.right,top:r.top,bottom:r.bottom,width:r.width,height:r.height};
      };
      return {nav:box('.mobile-bottom-nav'),support:box('#support-widget-toggle'),
        chat:box('#support-chat'),install:box('.pwa-install-banner'),notify:box('.pwa-notify-hint'),
        card:box('.auth-login-card'),phone:box('#login-phone'),otp:box('.otp-group'),
        cta:box('#sendBtn, #otpForm button[type=submit]'),
        overflow:document.documentElement.scrollWidth > innerWidth + 1};
    }''')

def clear(gap, upper, lower):
    assert upper and lower and upper['bottom'] <= lower['top'] - gap + 1, (upper, lower)

def adapt_old_login(page):
    # Pre-release public markup uses the old inline wrappers. Apply the exact
    # candidate classes in the isolated browser; the source contract is checked above.
    page.evaluate('''() => {
      if (document.querySelector('.auth-login-page')) return;
      const wrapper = document.querySelector('div[style*="min-height:calc(100vh - 130px)"]');
      if (!wrapper) throw new Error('Production login wrapper changed');
      wrapper.className = 'auth-login-page'; wrapper.removeAttribute('style');
      const container = wrapper.querySelector('.container-sm');
      container.classList.add('auth-login-container'); container.removeAttribute('style');
      const card = wrapper.querySelector('.card');
      card.classList.add('auth-login-card'); card.removeAttribute('style');
      const body = card.querySelector('.card-body');
      body.classList.add('auth-login-card__body'); body.removeAttribute('style');
      const heading = body.querySelector('.text-center.mb-8');
      heading.className = 'text-center auth-login-heading';
      const logo = heading.querySelector('.brand-logo');
      logo.classList.add('auth-login-logo'); logo.removeAttribute('style');
      const description = heading.querySelector('p');
      description.classList.add('auth-login-description'); description.removeAttribute('style');
      const content = [...body.children].find(e => e.style.flexGrow === '1');
      content.className = 'auth-login-content'; content.removeAttribute('style');
      const google = document.getElementById('googleSigninTrigger');
      if (google) {google.classList.add('auth-login-google');google.removeAttribute('style');}
    }''')

with sync_playwright() as pw:
    browser = pw.chromium.launch(headless=True, **browser_options())
    for width, height in WIDTHS:
        mobile = width <= 900
        context = browser.new_context(viewport={'width': width, 'height': height},
            user_agent=ANDROID_UA if mobile else None, is_mobile=mobile, has_touch=mobile,
            locale='fa-IR', service_workers='block', reduced_motion='reduce')
        page = context.new_page()
        errors = []
        page.on('pageerror', lambda error: errors.append(str(error).splitlines()[0][:140]))
        hits = {'css':0, 'js':0}

        def route(r):
            if r.request.method != 'GET': return r.abort()
            url = r.request.url
            path = urlparse(url).path
            if r.request.is_navigation_request() and urlparse(url).netloc == 'swaapin.ir' and path in ('/', '/auth/login'):
                key = (path, urlparse(url).query)
                if key not in pages:
                    response = live_document(r, max_redirects=20)
                    assert response.status == 200, (key, response.status)
                    html = response.text()
                    if path == '/auth/login':
                        if not key[1] and 'id="rememberDevice"' not in html:
                            label = LOGIN[LOGIN.index('<label class="device-choice">'):]
                            label = label[:label.index('</label>')+8]
                            pos = html.index('</form>',html.index('id="phoneForm"'))
                            html = html[:pos] + label + html[pos:]
                        start = html.index('function syncLoginKeyboard()')
                        end = html.index('if (phoneInput)', start)
                        candidate = LOGIN[LOGIN.index('// Login viewport:'):LOGIN.index('if (phoneInput)')]
                        if '// Login viewport:' in html:
                            start = html.index('// Login viewport:')
                        html = html[:start] + candidate + html[end:]
                    pages[key] = html
                return r.fulfill(status=200, body=pages[key], content_type='text/html; charset=utf-8')
            if '/src/css/main.css' in url:
                hits['css'] += 1
                return r.fulfill(body=CSS, content_type='text/css')
            if '/src/js/app.js' in url:
                hits['js'] += 1
                return r.fulfill(body=APP, content_type='application/javascript')
            if '/src/js/pwa/pwa-core.js' in url:
                return r.fulfill(body=CORE, content_type='application/javascript')
            if '/src/js/pwa/pwa-android.js' in url:
                return r.fulfill(body=ANDROID, content_type='application/javascript')
            return serve_candidate_asset(r)

        page.route('**/*', route)
        page.goto(BASE + '/', wait_until='domcontentloaded', timeout=45000)
        page.wait_for_function('window.SwaapinPWAAndroid && window.SwaapinPWA' if mobile else 'window.SwaapinPWA')
        assert hits['css'] and hits['js'], hits
        try:
            page.wait_for_function("document.documentElement.style.getPropertyValue('--pwa-nav-height') !== ''", timeout=5000)
        except Exception:
            raise AssertionError((width, errors, hits, page.evaluate("document.documentElement.style.cssText")))
        if mobile:
            page.evaluate('''() => {SwaapinPWAAndroid.showInstallBanner({force:true});SwaapinPWA.showNotifyHint();}''')
            # Test immediately after insertion at the first paint, not only after animation.
            page.evaluate("() => new Promise(resolve => requestAnimationFrame(() => resolve()))")
            initial = geometry(page)
            clear(12, initial['support'], initial['install'])
            clear(12, initial['install'], initial['nav'])
            page.wait_for_timeout(350)
            g = geometry(page)
            assert g['install'] and not g['notify'], (width,g)
            clear(12, g['install'], g['nav'])
            clear(12, g['support'], g['install'])
            assert g['support']['top'] >= 0 and not g['overflow'], (width,g)
            if width == 390: page.screenshot(path=str(OUT/'floating-install-390.png'))
            page.locator('#support-widget-toggle').click()
            page.wait_for_function("""() => document.documentElement.classList.contains('pwa-support-open')
              && getComputedStyle(document.querySelector('.pwa-install-banner')).visibility === 'hidden'
              && document.querySelector('#support-widget-toggle').getBoundingClientRect().top > innerHeight / 2""")
            g = geometry(page)
            assert g['chat'] and not g['install'] and g['chat']['top'] >= 0, (width,g)
            clear(12, g['support'], g['nav'])
            if width == 390: page.screenshot(path=str(OUT/'floating-support-open-390.png'))
            page.locator('#support-chat-close').click()
            page.wait_for_function("!document.documentElement.classList.contains('pwa-support-open')")
            page.locator('.pwa-install-banner__dismiss').click()
            page.wait_for_timeout(50)
            g = geometry(page)
            assert g['notify'] and not g['install'], (width,g)
            clear(12, g['notify'], g['nav'])
            clear(12, g['support'], g['notify'])
            page.locator('.pwa-notify-hint__close').click()
            page.wait_for_timeout(50)
            g = geometry(page)
            clear(12, g['support'], g['nav'])
        else:
            g = geometry(page)
            assert not g['nav'] and g['support']['height'] >= 44, (width,g)
        page.goto(BASE + '/auth/login', wait_until='domcontentloaded', timeout=45000)
        adapt_old_login(page)
        page.locator('#login-phone').fill('')
        page.wait_for_timeout(250)
        g = geometry(page)
        assert g['card'] and g['phone'] and g['cta'] and not g['overflow'], (width,g)
        choice = page.locator('#rememberDevice')
        assert choice.is_visible() and not choice.is_checked()
        assert choice.locator('..').bounding_box()['height'] >= 44
        assert g['card']['left'] >= -1 and g['card']['right'] <= width + 1, (width,g)
        if mobile:
            assert g['cta']['bottom'] <= g['nav']['top'] + 1, (width,g)
        if width == 390: page.screenshot(path=str(OUT/'login-phone-390.png'))
        if width <= 430: check_login_touches(page, width, height, 'phone')
        page.goto(BASE + '/auth/login?step=otp', wait_until='domcontentloaded', timeout=45000)
        adapt_old_login(page)
        page.wait_for_timeout(250)
        g = geometry(page)
        assert g['card'] and g['otp'] and g['cta'] and not g['overflow'], (width,g)
        assert g['card']['left'] >= -1 and g['card']['right'] <= width + 1, (width,g)
        assert g['otp']['left'] >= 0 and g['otp']['right'] <= width, (width,g)
        if mobile:
            assert g['cta']['bottom'] <= g['nav']['top'] + 1, (width,g)
        if width == 390: page.screenshot(path=str(OUT/'login-otp-390.png'))
        if width <= 430: check_login_touches(page, width, height, 'otp')
        assert not errors, (width, errors)
        print(f'PASS floating controls and login phone/OTP at {width}px', flush=True)
        context.close()
    browser.close()
