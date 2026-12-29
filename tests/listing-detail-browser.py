"""Render the production view with deterministic data, network disabled."""
import os, re, subprocess, tempfile
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright

OUT = Path('tmp/visual-artifacts/detail')
OUT.mkdir(exist_ok=True, parents=True)
PHP = os.getenv('PHP_BIN', 'php')
styles = ['fonts.css','bootstrap-icons.css','main.css','listing-view-mobile.css',
          'listing-view-desktop-new.css','listing-nearby.css','listing-card.css']
origin = 'https://fixture.invalid'
template = Path('listings/view.php').read_text(encoding='utf8')
fragment = template[template.index('<link rel="stylesheet"',template.index('render_navbar')):]
pages = {}
with tempfile.TemporaryDirectory() as temp:
    path = Path(temp)/'render.php'
    path.write_text(fragment.replace('__DIR__', "'listings'"), encoding='utf8')
    for role in ['member','owner','guest','empty','short','mixed']:
        body = subprocess.check_output([PHP,'-n','tests/listing-detail-fixture.php',role,str(path)]).decode()
        assert 'Warning:' not in body and 'Fatal error:' not in body
        assert re.findall(r'href="[^"]*/src/[^"]*/([^"/?]+\.css)',body) == styles, role
        pages[role] = body

def route(r):
    req = r.request
    url = urlsplit(req.url)
    path = url.path
    if url.hostname != 'fixture.invalid':
        return r.abort()
    if req.method == 'GET' and path.startswith('/src/') and '..' not in path:
        return r.fulfill(path=Path(path[1:]))
    if path.startswith('/images/'):
        color='#267684' if 'one' in path else '#ffc928'
        return r.fulfill(content_type='image/svg+xml',body=f'<svg xmlns="http://www.w3.org/2000/svg" width="240" height="420"><rect width="100%" height="100%" fill="{color}"/><circle cx="120" cy="210" r="95" fill="white"/></svg>')
    if req.method == 'GET' and path[1:] in pages:
        return r.fulfill(content_type='text/html; charset=utf-8',body=pages[path[1:]])
    if path.endswith('listing_nearby.php'):
        return r.fulfill(json={'ok':True,'listings':[]})
    if path.endswith('save_listing.php'):
        return r.fulfill(json={'ok':True,'saved':True})
    return r.fulfill(status=404, json={})

def check(page):
    return page.evaluate("""() => {
      const bad=[], rect = el=>el.getBoundingClientRect();
      if(document.documentElement.scrollWidth>innerWidth+1)bad.push('overflow');
      const root=document.querySelector(innerWidth<=768?'.lv-mobile':'.lv-desktop');
      const warn=rect(root.querySelector('[data-risk-open]'));
      if (warn.height<44 || parseFloat(getComputedStyle(root.querySelector('[data-risk-open]')).marginBottom)<20) bad.push('spacing');
      if(innerWidth>768)return bad;
      const nav=rect(document.querySelector('.mobile-bottom-nav'));
      const bar=rect(document.querySelector('.lv-bottom-bar'));
      if (nav.height && bar.bottom>nav.top+.5)bad.push('nav');
      for(const el of document.querySelectorAll('.lv-bottom-bar__btn')){
        const b=rect(el);
        for(const x of [b.x+10,b.x+b.width/2,b.right-10])
          for(const y of [b.y+9,b.y+b.height/2,b.bottom-9])
            if(!el.contains(document.elementFromPoint(x,y)))bad.push('touch');
      }
      const support=rect(document.querySelector('.support-widget__toggle'));
      const prompt=document.querySelector('.pwa-install-banner');
      if (support.bottom> (prompt?rect(prompt):bar).top-10)bad.push('support');
      if (prompt && rect(prompt).bottom>bar.top-10) bad.push('banner');
      return bad;
    }""")

def run(page):
    page.route('**/*',route)
    page.set_default_timeout(2800)
    errors=[]
    page.on('pageerror', lambda e:errors.append(str(e)[:120]))
    def load(role):
        page.goto(origin+'/'+role)
        page.evaluate('document.fonts.ready')
        page.wait_for_timeout(175)
        assert not errors, errors
    def shot(key):
        page.screenshot(path=OUT/(str(width)+'-'+key+'.png'),animations='disabled')
    for width,height in [(320,568),(360,640),(375,667),(390,740),(414,896),(430,932),(768,1024),
                         (769,740),(992,740),(993,740),(1024,768),(1280,800),(1440,900),(1920,1080)]:
        page.set_viewport_size(dict(width=width,height=height))
        mobile=width<=768
        load('member')
        print('detail',width,flush=True)
        shot('listing')
        assert not check(page), (width,check(page))
        root=page.locator('.lv-mobile' if mobile else '.lv-desktop')
        assert root.locator('.lv-want-text').inner_text().endswith('پایان')
        assert root.locator('.lv-specs__value').first.evaluate('e=>e.scrollWidth<=e.clientWidth+1')
        assert root.locator('.lv-chip').first.inner_text()=='گوشی'
        risk=root.locator('[data-risk-open]')
        risk.click()
        page.wait_for_timeout(100)
        shot('warning')
        for key in ['Tab','Shift+Tab','Tab']:
            page.keyboard.press(key)
            assert page.evaluate("!!document.activeElement.closest('#risk-note')")
        page.keyboard.press('Escape')
        page.wait_for_timeout(160)
        assert risk.evaluate('el=>el===document.activeElement')
        root.locator('[data-report-open]').click()
        assert page.locator('#lv-report-modal').is_visible()
        page.keyboard.press('Escape')
        gallery=root.locator('.lv-gallery__slide' if mobile else '#lv-gallery-main').first
        if mobile:
            gallery.focus()
            page.keyboard.press('ArrowRight')
            assert page.locator('.lv-gallery__slide').nth(1).evaluate('e=>e===document.activeElement')
            page.keyboard.press('ArrowLeft')
        else:
            thumbs=root.locator('.lv-gallery-thumb')
            thumbs.first.focus()
            page.keyboard.press('ArrowLeft')
            assert thumbs.nth(1).get_attribute('aria-pressed')=='true'
        gallery.focus()
        page.keyboard.press('Enter')
        assert page.locator('#image-lightbox').is_visible()
        page.keyboard.press('Escape')
        opener=root.locator('#lv-open-offer' if mobile else '[data-offer-open]').first
        panel=page.locator('#lv-offer-sheet' if mobile else '#lv-offer-modal')
        for dismiss in ['.trade-note__backdrop','Escape','button[data-trade-note-close]']:
            opener.click()
            if dismiss=='Escape':
                page.keyboard.press('Escape')
            else:
                page.locator('#trade-note '+dismiss).click(position={'x':4,'y':4})
            assert not panel.is_visible()
        opener.click()
        page.locator('[data-trade-confirm]').click()
        panel.wait_for(state='visible')
        page.wait_for_timeout(400)
        shot('offer')
        if not mobile:
            panel.locator('#offer-listing').select_option('4')
        panel.locator('[for$="-credit-pay"]').click()
        credit=panel.locator('[data-credit-input]')
        for raw,expected in [('۰',''),('-123',''),('۱,۲۳',''),('123456','123456'),('١٢٣٬٤٥٦','123456'),
                             ('۱۲۳٬۴۵۶ تومان','123456'),('100000000',''),('۹۹٬۹۹۹٬۹۹۹','99999999')]:
            credit.fill(raw)
            actual=panel.locator('[name=credit_amount]').input_value()
            assert actual==expected and panel.locator('[type=submit]').is_enabled()==bool(expected),(width,raw,actual)
        panel.locator('[data-mode=message]' if mobile else '[data-type=message]').click()
        assert panel.locator('form').evaluate("f=>!new FormData(f).has('offer_listing_id')&&!new FormData(f).has('credit_amount')")
        panel.locator('textarea').fill('پیام نمونه')
        assert panel.locator('[type=submit]').is_enabled()
        page.keyboard.press('Escape')
        page.wait_for_timeout(180)
        assert not page.locator('html.lv-locked').count()
        assert not errors, errors
    for width,height in [(320,568),(360,800),(375,812),(390,844),(430,932),(768,1024),(1440,900)]:
        page.set_viewport_size(dict(width=width,height=height))
        root=page.locator('.lv-mobile' if width<=768 else '.lv-desktop')
        btn=root.locator('.lv-read-more')
        desc=root.locator('.lv-desc, .lv-description')
        load('short')
        assert btn.is_hidden() and 'با جعبه' in desc.inner_text()
        load('mixed')
        assert not desc.locator('img').count()
        assert btn.get_attribute('aria-controls')==desc.get_attribute('id')
        assert btn.get_attribute('aria-expanded')=='false'
        assert 'مشاهده کامل توضیحات' in btn.inner_text()
        assert desc.evaluate("""e=>Math.abs(e.getBoundingClientRect().height -
            5*parseFloat(getComputedStyle(e).lineHeight))<1 && e.scrollWidth<=e.clientWidth+1"""), width
        assert 'خط پنجم' in desc.inner_text() and '\n\n' not in desc.inner_text()
        btn.evaluate("e=>e.scrollIntoView({block:'center',behavior:'instant'})")
        shot('preview')
        btn.tap()
        assert btn.get_attribute('aria-expanded')=='true' and 'نمایش کمتر' in btn.inner_text()
        assert '\n\nEnglish' in desc.inner_text() and desc.inner_text().endswith('پایان')
        assert desc.evaluate('e=>e.scrollHeight<=e.clientHeight+1 && e.scrollWidth<=e.clientWidth+1')
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
        btn.evaluate("e=>e.scrollIntoView({block:'center',behavior:'instant'})")
        shot('expanded')
        btn.tap()
        assert btn.get_attribute('aria-expanded')=='false'
        assert btn.evaluate("""e=>{const r=e.getBoundingClientRect();
            return r.height>=44 && e.contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2))}""")
    load('member')
    btn.tap()
    for w in [390,1440,390]:
        page.set_viewport_size(dict(width=w,height=810))
        page.wait_for_function("""()=>document.querySelector('.lv-read-more:not([hidden])')
          && [...document.querySelectorAll('.lv-read-more')].some(b=>b.offsetWidth && b.ariaExpanded==='true')""")
    page.locator('.lv-read-more:visible').tap()
    print('PASS short and mixed descriptions, five lines, escaping, tap, resize and collapse')
    # These are mutations of the isolated DOM only. Require the exact detector to trip.
    width=390
    page.set_viewport_size(dict(width=width,height=740))
    load('member')
    page.add_style_tag(content='*{transition:none!important;animation:none!important}')
    assert not check(page),check(page)
    assert page.locator('.lv-mobile [data-nearby-empty]').is_visible()
    assert 'یافت نشد' in page.locator('.lv-mobile [data-nearby-empty]').inner_text()
    page.route('**/api/listing_nearby.php*',lambda route:route.fulfill(status=503,json={'ok':False}))
    page.evaluate("listingNearbyDataCache.clear(); new ListingNearbySection(document.querySelector('.lv-mobile .lv-nearby-section'));void 0")
    page.wait_for_function("document.querySelector('.lv-mobile [data-nearby-empty]').textContent.includes('دسترس نیست')")
    page.unroute('**/api/listing_nearby.php*')
    for rule,reason in [
        ('.lv-risk-link{margin-bottom:0!important}', 'spacing'),
        ('.lv-bottom-bar{bottom:-80px!important}', 'touch'),
        ('.support-widget{bottom:80px!important}', 'support'),
        ('.lv-bottom-bar{bottom:0!important}', 'nav')
    ]:
        style=page.add_style_tag(content=rule)
        page.wait_for_timeout(120)
        assert reason in check(page), (reason,check(page))
        style.evaluate('e=>e.remove()')
    page.wait_for_timeout(120)
    assert not check(page)
    page.evaluate("""() => {
      document.body.insertAdjacentHTML('beforeend','<div class="pwa-install-banner" style="height:84px">نصب</div><div class="pwa-notify-hint">اعلان</div>');
    }""")
    page.wait_for_timeout(220)
    assert not check(page),check(page)
    assert page.locator('.pwa-notify-hint').is_hidden()
    shot('banner')
    page.evaluate("document.querySelector('.pwa-install-banner').remove()")
    page.wait_for_timeout(180)
    assert page.locator('.pwa-notify-hint').is_visible()
    page.evaluate("document.querySelector('.pwa-notify-hint').remove()")
    assert page.locator('.lv-related .lc-title a').first.get_attribute('href')=='/item/5'
    badges=page.locator('.lv-related .lc-badges-row').first
    assert badges.locator('.lc-badge').count()==3
    assert badges.evaluate("""e=>{ e.scrollLeft=-999;
        return e.scrollWidth<=e.clientWidth || Math.abs(e.scrollLeft)>0 }""")
    badges.click(position=dict(x=8,y=8))
    assert page.url==origin+'/member'
    page.locator('.lv-gallery [data-save-toggle]').click()
    page.wait_for_function("document.querySelector('.lv-action-row [data-save-toggle]').dataset.saveToggle==='true'")
    page.evaluate('''() => {
      const t=document.createElement('button'); t.id='search-modal-trigger-test';
      t.onclick=()=>openModal('search-modal'); document.body.append(t);
      t.insertAdjacentHTML('afterend','<div id="search-modal" class="modal-overlay"><div class="modal"><input id="search-modal-input"><button id="search-modal-close">×</button></div></div>');
      document.querySelector('#search-modal-close').onclick=()=>closeModal('search-modal');
      t.click();
    }''')
    for _ in range(6):
        page.keyboard.press('Tab')
        assert page.evaluate("!!document.activeElement.closest('#search-modal')")
    page.keyboard.press('Escape')
    for w in [1024,390]:
        page.set_viewport_size(dict(width=w,height=740))
        page.wait_for_timeout(250)
        btn=page.locator('.lv-read-more:visible')
        assert btn.count()==1 and btn.get_attribute('aria-expanded')=='false'
        btn.click()
        assert btn.get_attribute('aria-expanded')=='true'
        btn.click()
    page.evaluate('''() => {
      for (let i=0;i<2;i++) {
        const node=document.createElement('section');
        node.dataset.canOffer='1';
        node.innerHTML='<div data-swap-suggestions></div>';
        document.body.appendChild(node);
        new ListingSwapSuggestionsSection(node).openOfferModal('2','هدف');
      }
    }''')
    assert page.locator('[data-swap-offer-modal]:visible').count()==1
    page.keyboard.press('Escape')
    assert page.locator('[data-swap-offer-modal]').is_hidden()
    page.locator('#lv-open-offer').tap()
    page.locator('[data-trade-confirm]').tap()
    page.wait_for_timeout(400)
    page.locator('[for=lv-credit-pay]').tap()
    credit=page.locator('#lv-credit-amount')
    page.set_viewport_size(dict(width=390,height=330))
    credit.fill('۱۲۳٬۴۵۶')
    page.wait_for_timeout(200)
    assert page.locator('#lv-offer-form [name=credit_amount]').input_value()=='123456'
    assert page.locator('.lv-sheet__submit').evaluate("""e=>{const r=e.getBoundingClientRect();
      return r.bottom<=innerHeight && e.contains(document.elementFromPoint(r.x+r.width/2,r.y+12))}""")
    assert credit.evaluate("e=>e.getBoundingClientRect().bottom<=document.querySelector('.lv-sheet__footer').getBoundingClientRect().top")
    shot('short')
    page.evaluate("window.originalAmount=lvAmount; lvAmount=()=>''")
    credit.fill('123456')
    assert page.locator('.lv-sheet__submit').is_disabled()
    page.evaluate("lvAmount=window.originalAmount;void 0")
    page.set_viewport_size(dict(width=1024,height=768))
    page.wait_for_timeout(350)
    assert not page.locator('html.lv-locked,.lv-sheet.is-open').count()
    for role in ['owner','guest','empty']:
        load(role)
        for width in [390,1280]:
            page.set_viewport_size(dict(width=width,height=740))
            page.wait_for_timeout(250)
            assert page.locator('[data-report-open]:visible').count()==1
            if role=='owner':
                assert not page.locator('[data-offer-open]:visible,#lv-open-offer:visible').count()
                assert page.locator('.lv-gallery__empty:visible,.lv-gallery-main--empty:visible').count()==1
            if role=='guest':
                assert not page.locator('#offer-form').count()
                assert page.locator('[data-trade-gate]:visible').count()
            if role=='owner':
                assert page.locator('a[href*="/listings/promote"]:visible').count()==1
            shot(role)
    page.set_viewport_size(dict(width=390,height=740))
    page.locator('#lv-open-offer').click()
    page.locator('[data-trade-confirm]').click()
    page.wait_for_timeout(420)
    form=page.locator('#lv-offer-form')
    assert form.locator('[name=offer_type]').input_value()=='message'
    form.locator('textarea').fill('متن آزمون')
    assert form.evaluate("""f=>{
      const send=()=>f.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));
      return send()&&!send()&&f.getAttribute('aria-busy')==='true';
    }""")
    assert not errors,errors
    print('PASS negative controls, width changes, guest, owner, no item, duplicate submission')

with sync_playwright() as pw:
    channel=os.getenv('VISUAL_BROWSER_CHANNEL')
    browser=pw.chromium.launch(**({'channel':channel} if channel else {}))
    run(browser.new_page(has_touch=True,service_workers='block',reduced_motion='reduce'))
    browser.close()
