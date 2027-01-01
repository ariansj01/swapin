"""Isolated application JS, CSS and PHP cards. No user actions reach the network."""
import json
import os
import subprocess
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright

cards = json.loads(subprocess.check_output(['php','tests/pwa-market-fixture.php']))
home = Path('index.php').read_text(encoding='utf8')
start = home.index('<div class="listings-rows-container">',home.index('aria-label="آگهی‌های ویژه"'))
fragment = home[start:home.index('</section>',start)]
track = fragment[:fragment.index('<?php foreach')] + cards['premium-horizontal'] + fragment[fragment.index('<?php endforeach; ?>')+len('<?php endforeach; ?>'):]
track = track.split('<div class="featured-slider-dots"')[0] + '<div data-featured-dots>' + ''.join(f'<button class="featured-slider-dot" data-index="{i}"></button>' for i in range(7)) + '</div>'
layout = Path('includes/layout.php').read_text(encoding='utf8')
menu = layout[layout.index('<div class="mobile-nav-overlay"'):layout.index('<nav class="mobile-drawer__nav">')]
links = ''.join(f'<a href="/item/{i}" class="mobile-drawer__link">آگهی {i}</a>' for i in range(24))
markup = f"""<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="/src/css/fonts.css">
<link rel="stylesheet" href="/src/vendor/bootstrap-icons/bootstrap-icons.css">
<link rel="stylesheet" href="/src/css/main.css"><link rel="stylesheet" href="/src/css/listing-card.css">
<body><header class="navbar" style="position:fixed;inset:0 0 auto;background:#071a33"><button class="navbar-hamburger" id="nav-hamburger">منو</button></header>{menu}
<nav class="mobile-drawer__nav">{links}</nav></aside>
<main><section class="home-listings-section home-listings-section--yellow">{track}</section>
<div class="all-listings-grid">{cards['vertical']}</div></main>
<script src="/src/js/app.js"></script></body></html>"""
out = Path('tmp/visual-artifacts')
out.mkdir(exist_ok=True,parents=True)


def route(r):
    path = urlsplit(r.request.url).path
    if path == '/images/fixture.svg':
        return r.fulfill(body='<svg xmlns="http://www.w3.org/2000/svg" width="300" height="200"><rect width="300" height="200" fill="#c3ceda"/></svg>',content_type='image/svg+xml')
    if path.startswith('/src/') and '..' not in path:
        return r.fulfill(path=Path(path[1:]))
    if path == '/stores':
        return r.fulfill(body=markup.replace('featured-listings-row','home-stores-row')
                         .replace('home-listings-section--yellow','home-listings-section--yellow home-stores-section'),
                         content_type='text/html;charset=utf-8')
    if path in ('/', '/iran'):
        return r.fulfill(body=markup, content_type='text/html;charset=utf-8')
    if path.startswith('/item/'):
        return r.fulfill(body='<main>کالا</main>', content_type='text/html')
    r.fulfill(status=204)


def swipe(page, x, y, distance, steps, delay):
    session = page.context.new_cdp_session(page)
    for i in range(steps+1):
        session.send('Input.dispatchTouchEvent',dict(type='touchMove' if i else 'touchStart',
            touchPoints=[dict(x=x+distance*i/steps, y=y)]))
        page.wait_for_timeout(delay)
    session.send('Input.dispatchTouchEvent', dict(type='touchEnd',touchPoints=[]))
    session.detach()
    page.wait_for_timeout(650)


def drawer(page):
    trigger,close = page.locator('#nav-hamburger'),page.locator('#nav-hamburger-close')
    menu = page.locator('#mobile-drawer')
    for action in ('back','escape','outside','x'):
        trigger.tap()
        origin=page.evaluate('scrollY')
        page.wait_for_function("document.activeElement.id === 'nav-hamburger-close'")
        page.wait_for_timeout(270)
        assert menu.evaluate('m=>m.getBoundingClientRect().right===innerWidth && m.offsetWidth<=innerWidth-44 && m.offsetHeight<=innerHeight')
        assert page.locator('main').evaluate('m=>m.inert')
        assert close.bounding_box()['width']>=44
        page.keyboard.press('Shift+Tab')
        assert page.evaluate("document.activeElement === document.querySelector('#mobile-drawer nav a:last-child')")
        page.wait_for_function("document.querySelector('#mobile-drawer nav').scrollTop>0")
        assert page.evaluate('scrollY')==origin
        page.keyboard.press('Tab')
        if action=='back':
            page.go_back()
        elif action=='outside':
            page.touchscreen.tap(12,120)
        elif action=='x':
            close.tap()
        else:
            page.keyboard.press('Escape')
        page.wait_for_function("document.getElementById('mobile-drawer').inert && !history.state?.swaapinDrawer")
        assert trigger.evaluate("b=>b===document.activeElement && b.getAttribute('aria-expanded')==='false'")
    page.evaluate("""()=>{for(let i=0;i<5;i++){ document.querySelector('#nav-hamburger').click();
        document.querySelector('#nav-hamburger-close').click() }}""")
    page.wait_for_function("!history.state?.swaapinDrawer && !document.querySelector('main').inert")
    trigger.tap()
    page.locator('#mobile-drawer a').first.tap()
    page.wait_for_url('**/item/0')
    page.go_back()
    page.wait_for_function("document.querySelector('#mobile-drawer')?.inert")
    assert page.url=='https://fixture.invalid/'


def run(page, width):
    errors=[]
    page.on('pageerror',lambda e: errors.append(e.name))
    page.route('**/*',route)
    page.set_default_timeout(4500)
    page.goto('https://fixture.invalid/',wait_until='networkidle')
    if width<992:
        drawer(page)
    page.evaluate('document.fonts.ready')
    row=page.locator('#featured-listings-row')
    next_btn=page.locator('.listings-slider-arrow--next')
    prev=page.locator('.listings-slider-arrow--prev')
    assert page.evaluate('document.documentElement.scrollWidth <= innerWidth+1')
    assert row.evaluate("e=>Math.abs(e.getBoundingClientRect().right-e.firstElementChild.getBoundingClientRect().right)<2")
    assert prev.is_disabled() and next_btn.is_enabled()
    for area in ['#featured-listings-row','.all-listings-grid']:
        root=page.locator(area)
        assert root.locator('.listing-plan-vip .lc-uni__badge--promo').count()==2
        assert root.locator('[data-listing-id="2"] .lc-uni__info--want').count()==0
        assert root.locator('[data-listing-id="2"] .lc-uni__price-amount').inner_text()=='12,000 تومان'
        assert root.locator('[data-listing-id="1"] .lc-uni__price-amount').inner_text()=='125,000,000,000 تومان'
        assert root.locator('.lc-uni__info--want span').first.evaluate('e=>e.clientHeight<=2*parseFloat(getComputedStyle(e).lineHeight)+1')
        issues=root.locator('article').evaluate_all("""cards=>cards.flatMap(c=>{
          const rect=c.getBoundingClientRect();
          return [...c.querySelectorAll('.lc-uni__title,.lc-uni__meta,.lc-uni__info,.lc-uni__price-amount,.lc-uni__badge')].filter(el=>{
            const r=el.getBoundingClientRect();
            return !r.width||r.right>rect.right+1||r.left<rect.left-1||r.bottom>rect.bottom+1||
              (el.matches('.lc-uni__price-amount,.lc-uni__badge')&&el.scrollWidth>el.clientWidth+1);
          }).map(el=>el.className)
        })""")
        assert not issues,(width,area,issues)
    page.screenshot(path=out/f'market-{width}.png')
    if width<992:
        assert not next_btn.is_visible() and not prev.is_visible()
        assert row.evaluate('e=>e.children[1].getBoundingClientRect().right>e.getBoundingClientRect().left+12')
        rect=row.bounding_box()
        y=rect['y']+70
        for delay in [4,28]:
            row.evaluate("e=>e.scrollTo({left:0,behavior:'instant'})")
            swipe(page,rect['x']+16,y,rect['width']*.75,12,delay)
            assert page.url=='https://fixture.invalid/' and row.evaluate('e=>Math.abs(e.scrollLeft)>50'), (width,rect,page.url,row.evaluate('e=>e.scrollLeft'))
        row.focus()
        before=row.evaluate('e=>Math.abs(e.scrollLeft)')
        page.keyboard.press('ArrowRight')
        page.wait_for_function("n=>Math.abs(document.getElementById('featured-listings-row').scrollLeft)<n-10",arg=before)
        page.wait_for_timeout(550)
    else:
        assert next_btn.is_visible() and prev.is_visible()
        next_btn.click()
        page.wait_for_function("Math.abs(document.getElementById('featured-listings-row').scrollLeft)>50")
        page.wait_for_timeout(500)
        prev.click()
        page.wait_for_function("Math.abs(document.getElementById('featured-listings-row').scrollLeft)<1")
        row.focus()
        page.keyboard.press('ArrowLeft')
        page.wait_for_function("Math.abs(document.getElementById('featured-listings-row').scrollLeft)>50")
        page.wait_for_timeout(500)
    row.evaluate("e=>e.scrollTo({left:-10000,behavior:'instant'})")
    page.wait_for_function("document.querySelector('.listings-slider-arrow--next').disabled")
    assert prev.is_enabled()
    if width<992:
        swipe(page,rect['x']+18,y,125,8,7)
        assert next_btn.is_disabled()
        row.locator('article').last.locator('.lc-uni__title a').tap()
        page.wait_for_url('**/item/7')
        page.go_back()
        page.wait_for_function("document.querySelector('#featured-listings-row')?.dataset.sliderBound")
    for n in [2,1,0]:
        row.evaluate("(e,n)=>{while(e.children.length>n)e.lastElementChild.remove();e.scrollLeft=0}",n)
        page.wait_for_timeout(90)
        assert next_btn.is_disabled()==row.evaluate('e=>e.scrollWidth<=e.clientWidth+1')
        assert prev.is_disabled()
    if width==1440:
        # The store carousel uses the same controls. Test trackpad and resize
        # on real DOM geometry, including the no-overflow transition.
        page.goto('https://fixture.invalid/stores',wait_until='networkidle')
        store=page.locator('#home-stores-row')
        store.hover()
        page.mouse.wheel(-400,0)
        page.wait_for_function("Math.abs(document.getElementById('home-stores-row').scrollLeft)>40")
        page.wait_for_timeout(600)
        assert prev.is_enabled()
    if width==1024:
        page.set_viewport_size(dict(width=390,height=844))
        page.wait_for_function("!document.querySelector('.listings-slider-arrow--prev').offsetWidth")
        assert page.evaluate('document.documentElement.scrollWidth===innerWidth')
    assert not errors,errors
    print('PASS drawer, RTL paging, cards, gestures and empty states',width,flush=True)


with sync_playwright() as pw:
    channel=os.environ.get('VISUAL_BROWSER_CHANNEL')
    browser=pw.chromium.launch(headless=True,**({'channel':channel} if channel else {}))
    for w,h in [(320,568),(360,800),(375,812),(390,844),(414,896),(430,932),(768,1024),(820,900),(1024,840),(1440,900)]:
        page=browser.new_page(viewport=dict(width=w,height=h),is_mobile=w<992,has_touch=w<992,
                              reduced_motion='reduce' if w!=390 else 'no-preference')
        run(page,w)
        page.close()
    browser.close()
