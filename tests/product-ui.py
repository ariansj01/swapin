"""Public GETs only. Run with --local for the release JS on the public template."""
from pathlib import Path
import sys
from urllib.parse import urlparse
from playwright.sync_api import sync_playwright
local = '--local' in sys.argv
with sync_playwright() as pw:
    b = pw.chromium.launch(channel='chrome',headless=True)
    p = b.new_page(viewport={'width':390,'height':844},service_workers='block')
    p.set_default_timeout(8000)
    errors=[]
    p.on('pageerror',lambda e: errors.append(str(e)[:80]))
    def route(r):
        url=urlparse(r.request.url)
        if r.request.method!='GET' or url.hostname!='swaapin.ir' or r.request.resource_type in ['image','media']:
            return r.fulfill(body='')
        if local and url.path in ['/src/js/app.js','/src/js/listing-location.js','/src/js/pwa/platform-detector.js']:
            return r.fulfill(content_type='application/javascript',body=Path(url.path[1:]).read_text(encoding='utf8'))
        r.continue_()
    p.route('**/*',route)
    def visit(path):
        status=p.goto('https://swaapin.ir'+path,wait_until='load',timeout=45000).status
        assert status==200,status
    visit('/listings/create')
    assert p.evaluate('''()=>{SwaapinPWA.canShowInstallBanner();
        return typeof SwaapinPlatform.isStandalone()==='boolean' &&
            typeof SwaapinPlatform.supportsBadge()==='boolean' && typeof SwaapinPlatform.isSafari()==='boolean';
    }''')
    print('PASS PWA capabilities')
    print('steps',p.locator('.wizard-step:visible').count())
    focus=p.evaluate("()=>{const a=document.querySelector('#mobile-drawer a');a.focus();return a===document.activeElement}")
    p.locator('#nav-hamburger').click()
    p.keyboard.press('Escape')
    opened=p.locator('#mobile-drawer').evaluate("e=>e.classList.contains('is-open')")
    print('closed focus',focus,'escape left open',opened)
    if opened: p.locator('#nav-hamburger-close').click()
    p.set_viewport_size({'width':1440,'height':900})
    visit('/iran')
    d=p.locator('.navbar-nav .dropdown:visible')
    counts=[]
    for i in range(min(3,d.count())):
        d.nth(i).hover()
        counts.append(p.locator('.navbar-nav .dropdown > .dropdown-menu:visible').count())
    print('hover counts',counts)
    print('chips',p.locator('[data-filter=time_ago]').evaluate_all("""els=>els.slice(0,7).map(e=>{
        const s=getComputedStyle(e);return [e.dataset.value,s.color,s.backgroundColor,s.fontSize,e.clientWidth,e.scrollWidth]})"""))
    print('page errors',errors)
    b.close()
    assert not focus and not opened and not errors and counts and max(counts)==1
