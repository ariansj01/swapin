"""Listing preview, gallery and trade disclosure. No real offer or network."""
import os
from pathlib import Path
from playwright.sync_api import sync_playwright

template = Path('listings/view.php').read_text(encoding='utf8')
note = template[template.index('<div class="trade-note" id="trade-note"'):template.index('<div class="trade-note" id="risk-note"')]
assert '<?' not in note
app = Path('src/js/app.js').read_text(encoding='utf8')
scripts = Path('src/js/listing-view-mobile.js').read_text(encoding='utf8')
styles = '\n'.join(Path(f'src/css/{name}.css').read_text(encoding='utf8')
                   for name in ['main', 'listing-view-mobile', 'listing-view-desktop-new'])


def render(text):
    markup = '<!doctype html><html dir=rtl lang=fa><meta charset=utf-8><meta name="viewport" content="width=device-width,initial-scale=1">'
    markup += f'<style>{styles}</style><body><button data-trade-gate>درخواست معاوضه</button>{note}'
    for mode, cls in [('mobile','lv-desc'),('desktop','lv-description')]:
        markup += f'<main id="main-content{"-desktop" if mode=="desktop" else ""}" class="lv-{mode}">'
        if mode == 'mobile':
            markup += '<div class="lv-gallery"><div class="lv-gallery__track"><div class="lv-gallery__slide">۱</div><div class="lv-gallery__slide">۲</div></div><span class="lv-gallery__counter"></span></div>'
        markup += f'<div class="{cls}" id="description-{mode}">{text}</div>'
        start = template.index('<button type="button" class="lv-read-more"',template.index(f'id="description-{mode}"'))
        markup += template[start:template.index('</button>', start)+9] + '</main>'
    markup += '''<div class="lv-mobile"><div class="lv-bottom-bar lv-bottom-bar--dual">
        <button class="lv-bottom-bar__btn lv-bottom-bar__btn--chat">چت با آگهی دهنده</button>
        <button class="lv-bottom-bar__btn">درخواست معاوضه</button></div></div>
        <nav class="mobile-bottom-nav"><a class="mobile-bottom-nav__item mobile-bottom-nav__item--fab">
        <span class="mobile-bottom-nav__fab">+</span></a></nav>
        <div class="support-widget"><button class="support-widget__toggle">؟</button></div>
        <div class="pwa-install-banner" hidden style="height:76px"></div>'''
    markup += '<script>' + app + '</script>'
    return markup + '<script>window.calls=0;document.querySelector("[data-trade-gate]").onclick=()=>window.calls++;</script><script>' + scripts + '</script>'


with sync_playwright() as pw:
    channel = os.getenv('VISUAL_BROWSER_CHANNEL')
    browser = pw.chromium.launch(**({'channel':channel} if channel else {}))
    for width in [320,360,375,390,414,430,768,1024,1440]:
        p = browser.new_page(viewport=dict(width=width,height=568 if width==320 else 820),has_touch=width<=768)
        p.set_default_timeout(5000)
        errors = []
        p.on('pageerror', lambda e: errors.append(e.name))
        fixtures = {'https://fixture.invalid/':render('توضیح کالا QCY 👋 و لوازم\n'*18),
                    'https://fixture.invalid/short':render('نو')}
        def route(r):
            if r.request.url in fixtures:
                return r.fulfill(body=fixtures[r.request.url],content_type='text/html;charset=utf-8')
            r.fulfill(status=204)
        p.route('**/*',route)
        if width==320:
            p.add_init_script("Object.defineProperty(window,'localStorage',{get(){throw Error('unavailable')}})")
        p.goto('https://fixture.invalid/')
        trigger=p.locator('[data-trade-gate]')
        ok=p.locator('[data-trade-note-confirm]')
        for action in ['escape','cancel','backdrop','confirm']:
            trigger.click()
            p.wait_for_selector('#trade-note.is-open')
            p.keyboard.press('Shift+Tab')
            assert ok.evaluate('e=>e===document.activeElement')
            if action=='escape':
                p.keyboard.press('Escape')
            elif action=='cancel':
                p.locator('.trade-note__cancel').click()
            elif action=='backdrop':
                p.mouse.click(2,4)
            else:
                ok.click()
            p.wait_for_selector('#trade-note.is-open',state='detached')
            assert p.evaluate('calls')==int(action=='confirm')
            assert trigger.evaluate('e=>e===document.activeElement')
        if width<=768:
            for hidden in [True,False,True]:
                p.locator('.pwa-install-banner').evaluate('(e,v)=>e.hidden=v',hidden)
                p.wait_for_function("""()=>{const rect=s=>document.querySelector(s).getBoundingClientRect();
                    const prompt=rect('.pwa-install-banner'), bar=rect('.lv-bottom-bar');
                    const support=rect('.support-widget__toggle'), plus=rect('.mobile-bottom-nav__fab');
                    return bar.bottom<=plus.top+1 && (prompt.height?prompt.bottom<=bar.top-12:true)
                        && support.bottom<=(prompt.height?prompt.top:bar.top)-12}""")
                assert p.locator('.lv-bottom-bar__btn').evaluate_all("""buttons=>buttons.length===2&&buttons.every(b=>{
                  const r=b.getBoundingClientRect();
                  return r.height>=44 && b.scrollWidth<=b.clientWidth+1 && b.scrollHeight<=b.clientHeight+1 &&
                    [0.12,0.5,0.88].every(x=>[0.2,0.5,0.8].every(y=>
                        b.contains(document.elementFromPoint(r.left+r.width*x,r.top+r.height*y))));
                })"""),width
            gallery=p.locator('.lv-gallery')
            gallery.press('ArrowLeft')
            assert '۲' in p.locator('.lv-gallery__counter').inner_text().split()[0]
            gallery.press('ArrowRight')
            assert p.locator('.lv-gallery__counter').inner_text().startswith('۱')
        toggle=p.locator('.lv-read-more:visible')
        p.wait_for_function('document.querySelector(".is-collapsed")?.clientHeight>0')
        desc=p.locator('.lv-desc:visible,.lv-description:visible')
        assert desc.evaluate("e=>Math.abs(e.clientHeight-5*parseFloat(getComputedStyle(e).lineHeight))<=1")
        toggle.click()
        assert toggle.get_attribute('aria-expanded')=='true' and desc.evaluate('e=>e.scrollHeight<=e.clientHeight+1')
        p.set_viewport_size(dict(width=1024 if width<=768 else 375,height=810))
        p.wait_for_function("Array.from(document.querySelectorAll('.lv-read-more')).some(e=>e.offsetWidth&&e.ariaExpanded==='true')")
        toggle.click()
        assert toggle.get_attribute('aria-expanded')=='false'
        p.goto('https://fixture.invalid/short')
        assert not toggle.count() and not errors, (width,errors)
        p.close()
        print('PASS notice, preview, responsive state',width,flush=True)
    browser.close()
