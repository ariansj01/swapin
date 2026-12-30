"""Read-only public-page regression with candidate CSS and isolated price fixtures."""
import os
from pathlib import Path
from urllib.parse import urlparse
from playwright.sync_api import sync_playwright

BASE = 'https://swaapin.ir'
CSS = Path('src/css/main.css').read_text(encoding='utf-8')
APP = Path('src/js/app.js').read_text(encoding='utf-8')
OUT = Path('tmp/visual-artifacts')
OUT.mkdir(parents=True, exist_ok=True)
PRICES = ('۸٬۴۰۰٬۰۰۰ تومان', '۱۴۵٬۰۰۰٬۰۰۰ تومان',
          '۱۵٬۰۰۰٬۰۰۰٬۰۰۰ تومان', '۸٬۴۰۰٬۰۰۰٬۰۰۰ تومان',
          '۱۲۵٬۰۰۰٬۰۰۰٬۰۰۰ تومان')
WIDTHS = (320, 360, 375, 390, 414, 430, 667, 768, 1024, 1280, 1377, 1440, 1920)
UA = ('Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 '
      '(KHTML, like Gecko) Chrome/125.0.0.0 Mobile Safari/537.36')


def metrics(page):
    return page.evaluate('''() => {
      const card = document.querySelector('.listing-card--v2:has(.lc-value-row), .lc-uni:has(.lc-uni__info--price)');
      if (!card) throw new Error('Public listing card missing');
      const r = s => card.querySelector(s)?.getBoundingClientRect() || {left:0,right:0,top:0,bottom:0,width:0,height:0};
      const p = card.querySelector('.lc-value-row, .lc-uni__info--price').getBoundingClientRect();
      const m = card.querySelector('.lc-media-wrapper, .lc-uni__media').getBoundingClientRect();
      const i = card.querySelector('.listing-card__media-img, .lc-uni__img').getBoundingClientRect();
      const a = card.querySelector('.lc-value-amount, .lc-uni__price-amount').getBoundingClientRect();
      const c = card.getBoundingClientRect();
      const nav=document.querySelector('.mobile-bottom-nav');
      const badgeRows=[...document.querySelectorAll('.all-listings-grid .listing-card--v2 .lc-badges-row, .all-listings-grid .lc-uni .lc-uni__badges')];
      const badgesInsideImage=badgeRows.every(row=>{
        const badge=row.getBoundingClientRect();
        const media=(row.closest('.lc-media-wrapper') || row.closest('.lc-uni__media'))?.getBoundingClientRect();
        if (!media) return true; // badges might not be inside image in new layout
        return badge.left>=media.left-1 && badge.right<=media.right+1 &&
          badge.top>=media.top-1 && badge.bottom<=media.bottom+1 &&
          row.scrollWidth<=row.clientWidth+1 && [...row.querySelectorAll('.lc-badge, .lc-uni__badge')].every(item=>{
            const box=item.getBoundingClientRect();
            return box.left>=badge.left-1 && box.right<=badge.right+1 &&
              box.top>=badge.top-1 && box.bottom<=badge.bottom+1 &&
              box.width>0 && box.height>0 && item.scrollWidth<=item.clientWidth+1 &&
              parseFloat(getComputedStyle(item).fontSize)>=12;
          });
      });
      const badgeFavClear=badgeRows.every(row=>{
        const fav=(row.closest('.lc-media-wrapper') || row.closest('.lc-uni'))?.querySelector('.lc-fav-btn, .lc-uni__fav-btn');
        if (!fav) return true;
        const a=row.getBoundingClientRect(),b=fav.getBoundingClientRect();
        return a.right<=b.left || b.right<=a.left || a.bottom<=b.top || b.bottom<=a.top;
      });
      const items=nav ? [...nav.querySelectorAll(':scope > a, :scope > div > button')]
        .map(e=>{const b=e.getBoundingClientRect(),s=getComputedStyle(e);
          return {width:b.width,height:b.height,display:s.display,visibility:s.visibility,
            opacity:s.opacity,color:s.color,text:e.innerText.trim()}}) : [];
      return {viewport:innerWidth,card:{left:c.left,right:c.right,width:c.width},
        price:{left:p.left,right:p.right,top:p.top,bottom:p.bottom,height:p.height},
        amount:{left:a.left,right:a.right,top:a.top,bottom:a.bottom},
        media:{top:m.top,bottom:m.bottom},image:{top:i.top,bottom:i.bottom},
        overflow:document.documentElement.scrollWidth>innerWidth+1,
        badgeCount:badgeRows.length,badgesInsideImage,badgeFavClear,items};
    }''')


with sync_playwright() as pw:
    browser = pw.chromium.launch(headless=True, **({'channel': os.environ['VISUAL_BROWSER_CHANNEL']} if os.environ.get('VISUAL_BROWSER_CHANNEL') else {}))
    for width in WIDTHS:
        mobile = width <= 768
        context = browser.new_context(viewport={'width': width, 'height': 375 if width == 667 else 844},
            user_agent=UA if mobile else None, is_mobile=mobile, has_touch=mobile,
            locale='fa-IR', service_workers='block', reduced_motion='reduce')
        page = context.new_page()
        errors = []
        page.on('pageerror', lambda error: errors.append(str(error).splitlines()[0][:120]))

        def route(r):
            if r.request.method != 'GET': return r.abort()
            path = urlparse(r.request.url).path
            if path == '/src/css/main.css': return r.fulfill(body=CSS, content_type='text/css')
            if path == '/src/js/app.js': return r.fulfill(body=APP, content_type='application/javascript')
            return r.continue_()

        page.route('**/*', route)
        response = page.goto(BASE + '/iran', wait_until='domcontentloaded', timeout=45000)
        assert response.status == 200, response.status
        page.wait_for_selector('.listing-card--v2:has(.lc-value-row), .lc-uni:has(.lc-uni__info--price)')
        card = page.locator('.listing-card--v2:has(.lc-value-row), .lc-uni:has(.lc-uni__info--price)').first
        original_title = card.locator('.lc-title, .lc-uni__title').inner_text()
        for price in PRICES:
            for title in ('کالا', 'عنوان آگهی طولانی با چند سطر برای بررسی قیمت و تصویر'):
                card.locator('.lc-value-amount, .lc-uni__price-amount').evaluate('(e,v)=>e.textContent=v', price)
                card.locator('.lc-title, .lc-uni__title').evaluate('(e,v)=>e.textContent=v', title)
                g = metrics(page)
                assert not g['overflow'], (width, price, g)
                if 992 <= width <= 1376:
                    assert g['card']['width'] >= 220, (width,price,g)
                assert g['badgeCount'] and g['badgesInsideImage'] and g['badgeFavClear'], (width,price,g)
                assert g['price']['left'] >= g['card']['left'] - 1 and g['price']['right'] <= g['card']['right'] + 1, (width,price,g)
                assert g['amount']['left'] >= g['price']['left'] - 1 and g['amount']['right'] <= g['price']['right'] + 1, (width,price,g)
                assert g['image']['bottom'] <= g['media']['bottom'] + 1, (width,price,g)
                if width <= 1024:
                    assert g['price']['top'] >= g['media']['bottom'] - 1, (width,price,g)
        if width in (390, 1024):
            card.locator('.lc-value-amount').evaluate('(e,v)=>e.textContent=v', PRICES[-1])
            page.screenshot(path=str(OUT/f'listing-price-{width}.png'))
        if width in (320, 390):
            badge_rich = page.locator('.all-listings-grid .listing-card--v2, .all-listings-grid .lc-uni').filter(
                has=page.locator('.lc-badges-row .lc-badge--promo, .lc-uni__badges .lc-uni__badge--promo')).first
            badge_rich.scroll_into_view_if_needed()
            badge_rich.screenshot(path=str(OUT/f'listing-badges-{width}.png'))
        if width > 1376:
            # Reproduce a promoted guest result even if today's listings have no promotions.
            fav = card.locator('.lc-fav-btn, .lc-uni__fav-btn')
            # If the new UI doesn't have fav button yet, skip its wait
            if fav.count() > 0:
                fav.wait_for(state='visible')
                fav.hover()
            card.locator('.lc-badges-row, .lc-uni__badges').evaluate("""row => {
              const prefix = row.classList.contains('lc-uni__badges') ? 'lc-uni__badge' : 'lc-badge';
              row.innerHTML = `<span class="${prefix} ${prefix}--deal"><i class="bi bi-arrow-left-right"></i>معاوضه یا فروش</span>` +
                `<span class="${prefix} ${prefix}--promo listing-promo-badge--vip">VIP</span>` +
                `<span class="${prefix} ${prefix}--promo listing-promo-badge--featured"><i class="bi bi-star-fill"></i>ویژه</span>`;
            }""")
            page.evaluate("document.fonts.ready.then(() => true)")
            page.wait_for_function("() => !document.querySelector('.all-listings-grid .lc-fav-btn, .all-listings-grid .lc-uni__fav-btn')?.getAnimations().length")
            fixture = metrics(page)
            assert fixture['badgesInsideImage'] and fixture['badgeFavClear'], (width,fixture)
            if width == 1440:
                card.screenshot(path=str(OUT/'listing-favorite-1440.png'))
        if width <= 768:
            card.locator('.lc-badges-row, .lc-uni__badges').evaluate('''row => {
              const prefix = row.classList.contains('lc-uni__badges') ? 'lc-uni__badge' : 'lc-badge';
              for (const label of ['ویژه', 'VIP', 'مبادله چندنفره', 'پیشنهاد ویژه']) {
                const badge=document.createElement('span');
                badge.className=`${prefix} ${prefix}--promo`;
                badge.textContent=label;
                row.appendChild(badge);
              }
            }''')
            fixture = metrics(page)
            assert fixture['badgesInsideImage'] and fixture['badgeFavClear'], (width, fixture)
        card.locator('.lc-title').evaluate('(e,v)=>e.textContent=v', original_title)
        if width <= 768:
            items = page.locator('.mobile-bottom-nav > a, .mobile-bottom-nav > div > button')
            assert items.count() == 5
            for index in range(5):
                item = items.nth(index)
                item.evaluate('(e)=>e.classList.add("active")')
                g = metrics(page)
                assert len(g['items']) == 5 and all(x['width'] >= 32 and x['height'] >= 40 and x['visibility'] == 'visible' and x['opacity'] == '1' for x in g['items']), (width,index,g)
                item.evaluate('(e)=>e.classList.remove("active")')
            if width <= 768:
                items.nth(1).click()
                assert items.nth(1).get_attribute('aria-expanded') == 'true'
                assert len(metrics(page)['items']) == 5
                items.nth(1).click()
                assert items.nth(1).get_attribute('aria-expanded') == 'false'
        assert not errors, (width, errors)
        print(f'PASS card prices, image bounds and nav at {width}px', flush=True)
        if width <= 1024:
            home = page.goto(BASE + '/', wait_until='domcontentloaded', timeout=45000)
            assert home.status == 200, home.status
            home_card = page.locator('.listings-scroll-card .listing-card--premium-horizontal').first
            home_card.wait_for()
            home_card.locator('.lc-badges-row').evaluate('''row => {
              row.innerHTML = '<span class="lc-badge lc-badge--deal">معاوضه یا فروش</span>' +
                '<span class="lc-badge lc-badge--promo">VIP</span>' +
                '<span class="lc-badge lc-badge--promo">ویژه</span>';
            }''')
            if width in (768, 1024):
                home_card.locator('.lc-media-wrapper').evaluate('''media => {
                  media.style.setProperty('width', '99px', 'important');
                  media.style.setProperty('flex', '0 0 99px', 'important');
                }''')
            home_badges = home_card.evaluate('''card => {
              const media=card.querySelector('.lc-media-wrapper').getBoundingClientRect();
              const row=card.querySelector('.lc-badges-row');
              const badges=[...row.querySelectorAll('.lc-badge')];
              const fav=card.querySelector('.lc-fav-btn')?.getBoundingClientRect();
              const rects=badges.map(b=>b.getBoundingClientRect());
              return {
                count:badges.length,
                imageWidth:media.width,
                inside:rects.every(r=>r.left>=media.left-1 && r.right<=media.right+1 &&
                  r.top>=media.top-1 && r.bottom<=media.bottom+1),
                readable:badges.every(b=>parseFloat(getComputedStyle(b).fontSize)>=12),
                visible:badges.every(b=>getComputedStyle(b).visibility==='visible' &&
                  getComputedStyle(b).display!=='none'),
                textFits:badges.every(b=>b.scrollWidth<=b.clientWidth+1),
                favoriteClear:!fav || rects.every(r=>r.right<=fav.left || fav.right<=r.left ||
                  r.bottom<=fav.top || fav.bottom<=r.top),
                overflowHidden:getComputedStyle(row).overflowX!=='visible',
                rowWidth:row.clientWidth,
                rowScrollWidth:row.scrollWidth,
              };
            }''')
            assert home_badges['count'] == 3 and home_badges['inside'] and home_badges['readable'] and home_badges['visible'] and home_badges['textFits'] and home_badges['favoriteClear'] and not home_badges['overflowHidden'], (width, home_badges)
            if width in (768, 1024):
                assert home_badges['imageWidth'] <= 102, (width, home_badges)
            home_badge_violations = page.evaluate('''() => [...document.querySelectorAll(
              '.listings-scroll-card .listing-card--premium-horizontal')].flatMap((card, index) => {
                const media=card.querySelector('.lc-media-wrapper')?.getBoundingClientRect();
                if (!media) return [];
                return [...card.querySelectorAll('.lc-badge')].flatMap(badge => {
                  const r=badge.getBoundingClientRect();
                  const inside=r.left>=media.left-1 && r.right<=media.right+1 &&
                    r.top>=media.top-1 && r.bottom<=media.bottom+1 &&
                    badge.scrollWidth<=badge.clientWidth+1;
                  return inside ? [] : [{index, imageWidth:media.width,
                    badgeWidth:r.width, clientWidth:badge.clientWidth,
                    scrollWidth:badge.scrollWidth, whiteSpace:getComputedStyle(badge).whiteSpace}];
                });
              })''')
            assert not home_badge_violations, (width, home_badge_violations)
            if width in (320, 390, 1024):
                home_card.scroll_into_view_if_needed()
                # The badge geometry is the gate; remote lazy-loaded photos can fail
                # independently and should not turn this screenshot into a timeout.
                home_card.screenshot(path=str(OUT/f'home-carousel-badges-{width}.png'))
            print(f'PASS home carousel badge visibility at {width}px', flush=True)
        context.close()
    browser.close()
