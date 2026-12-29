"""Check shared search, sidebar, step cards and gold contrast in isolated markup."""
import os
import re
import subprocess
from pathlib import Path
from playwright.sync_api import sync_playwright

css = Path('src/css/main.css').read_text(encoding='utf-8')
layout = Path('includes/layout.php').read_text(encoding='utf-8')
form = re.search(r'<form class="navbar-searchbar-form".*?</form>', layout, re.S).group(0)
form = form.replace('{$url}', 'https://fixture.invalid').replace('{$search}', '').replace('{$cityHiddenInput}', '')
assert 'navbar-searchbar-form__submit' in form
modal_form = re.search(r'<form id="search-modal-form".*?</form>', layout, re.S).group(0)
modal_form = modal_form.replace('{$url}', 'https://fixture.invalid').replace('{$searchValue}', '')
listings_source = Path('listings/all.php').read_text(encoding='utf-8')
assert re.search(r'<form method="GET" action="<\?= APP_URL \?>/iran".*?<button type="submit" class="btn btn-primary">\s*<i class="bi bi-search"></i> جستجو', listings_source, re.S)
home = Path('index.php').read_text(encoding='utf-8')
section = re.search(r'<section class="home-steps .*?</section>', home, re.S).group()
steps = subprocess.check_output([os.getenv('PHP_BIN', 'php'), '-n'], input=section.encode()).decode()
assert 'tabindex=' not in steps and steps.count('<article') == 4
markup = f'''<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8"><style>{css}</style></head>
<body><header class="navbar"><div class="navbar-top"><div class="navbar-inner navbar-top-inner">
<button id="nav-hamburger">منو</button><div class="navbar-city-search-wrapper"><div class="navbar-city-select">
<button class="navbar-city-select__btn">تهران</button></div>{form}</div><a class="navbar-brand">سواپین</a>
</div></div></header><main><div class="container">{steps}
<aside class="home-sidebar"><nav class="home-sidebar-cats"><a class="home-sidebar-cats__item" href="#">
<span class="home-sidebar-cats__icon"><span class="home-sidebar-cats__icon-img">◆</span></span>
<span class="home-sidebar-cats__label">لوازم خانه و آشپزخانه</span></a></nav></aside></div></main></body></html>'''

with sync_playwright() as pw:
    options = {'channel': os.environ['VISUAL_BROWSER_CHANNEL']} if os.environ.get('VISUAL_BROWSER_CHANNEL') else {}
    browser = pw.chromium.launch(headless=True, **options)
    for width in (280, 320, 360, 375, 390, 430, 768, 992, 1024, 1440):
        page = browser.new_page(viewport={'width': width, 'height': 850})
        page.route('https://fixture.invalid/**', lambda route: route.fulfill(body='<h1>نتایج جستجو</h1>', content_type='text/html'))
        page.emulate_media(reduced_motion='reduce' if width != 390 else 'no-preference')
        page.set_content(markup)
        if width in (390, 430):
            app = Path('src/js/app.js').read_text(encoding='utf-8')
            reveal = app[app.index('function initStepsReveal()'):app.index('function initListingsSliderArrows()')]
            page.add_script_tag(content=reveal + 'initStepsReveal();')
            page.wait_for_function("document.querySelectorAll('.step-card.is-visible').length === 4")
        if width == 390:
            page.evaluate("""async () => {
                const animations = document.querySelector('#home-steps').getAnimations({subtree:true});
                await Promise.all(animations.map(a => a.finished));
            }""")
            assert page.locator('.step-card').first.evaluate("""e=>getComputedStyle(e).animationName==='step-enter'
                && getComputedStyle(e).animationIterationCount==='1'""")
        else:
            assert page.locator('.step-card').first.evaluate("e=>getComputedStyle(e).animationName==='none'")
        metrics = page.evaluate('''() => {
          const box = s => document.querySelector(s).getBoundingClientRect();
          const color = s => getComputedStyle(document.querySelector(s));
          const track = document.querySelector('.steps-grid--compact');
          return {search: box('.navbar-searchbar-form__submit').toJSON(),
            input: box('.navbar-searchbar-form__input').toJSON(),
            icon: box('.home-sidebar-cats__icon').toJSON(),
            iconBg: color('.home-sidebar-cats__icon').backgroundColor,
            card: box('.step-card--compact').toJSON(),
            cardCount: [...track.children].filter(e => e.getBoundingClientRect().width > 0).length,
            trackOverflow: track.scrollWidth > track.clientWidth,
            iconColor: color('.step-card__icon--compact i').color,
            trackDisplay: color('.steps-grid--compact').display,
            parentDisplay: color('#home-steps').display,
            scrollWidth: document.documentElement.scrollWidth,
            clientWidth: document.documentElement.clientWidth};
        }''')
        assert metrics['search']['width'] >= 40 and metrics['search']['height'] >= 40, metrics
        assert metrics['search']['left'] >= -1 and metrics['search']['right'] <= width + 1, metrics
        assert metrics['input']['width'] >= 55, metrics
        assert metrics['iconBg'] == 'rgb(255, 255, 255)', metrics
        assert metrics['icon']['width'] >= 48, metrics
        assert metrics['parentDisplay'] != 'none' and metrics['cardCount'] == 4, metrics
        assert metrics['trackDisplay'] == 'grid' and not metrics['trackOverflow'], metrics
        assert metrics['iconColor'] != 'rgb(255, 255, 255)', metrics
        grid = page.locator('.steps-grid--compact')
        assert grid.evaluate("""el => {
          const cards = [...el.children];
          const bounds = cards.map(c => c.getBoundingClientRect());
          const cols = el.clientWidth <= 270 ? 1 : innerWidth <= 992 ? 2 : 4;
          const style = getComputedStyle(el);
          return style.scrollSnapType === 'none' && style.overflowX === 'visible'
            && new Set(bounds.map(b => b.top)).size === 4 / cols
            && cards.every((c,i) => {
              const b=bounds[i];
              const num=c.querySelector('.step-card__number');
              return b.width > 0 && b.left >= 0 && b.right <= innerWidth
                && num.innerText === '۱۲۳۴'[i] && num.offsetHeight > 0
                && (!i || (i%cols ? b.right < bounds[i-1].left : b.top > bounds[i-1].bottom))
                && [...c.querySelectorAll('h3,p,.step-card__icon,.step-card__number')].every(e=>{
                  const r=e.getBoundingClientRect();
                  return r.width>0 && r.height>0 && r.left>=b.left && r.right<=b.right
                    && r.top>=b.top && r.bottom<=b.bottom && e.scrollWidth<=e.clientWidth+1
                    && e.scrollHeight<=e.clientHeight+1;
                });
            });
        }"""), (width, metrics)
        assert metrics['scrollWidth'] <= metrics['clientWidth'] + 1, metrics
        if width in (390, 1440):
            output = Path('tmp/visual-artifacts')
            output.mkdir(parents=True, exist_ok=True)
            page.screenshot(path=str(output / f'pwa-design-{width}.png'), full_page=True)
        page.locator('.navbar-searchbar-form__input').fill('گوشی')
        page.locator('.navbar-searchbar-form__submit').click()
        page.wait_for_url('**/?q=*')
        assert 'q=' in page.url
        print(f'PASS search, sidebar and step layout at {width}px')
        page.close()
    for width in (390, 1440):
        page = browser.new_page(viewport={'width': width, 'height': 850})
        page.route('https://fixture.invalid/**', lambda route: route.fulfill(body='<h1>نتایج جستجو</h1>', content_type='text/html'))
        page.set_content(f'<!doctype html><html dir="rtl" lang="fa"><meta charset="utf-8"><style>{css}</style><body><main class="container"><div class="search-modal-body">{modal_form}</div></main></body></html>')
        assert page.locator('#search-modal-input').get_attribute('aria-label') == 'جستجوی کالا'
        assert page.locator('.search-modal-submit').bounding_box()['height'] >= 44
        page.locator('#search-modal-input').fill('دوچرخه')
        page.locator('.search-modal-submit').click()
        page.wait_for_url('**/?q=*')
        print(f'PASS modal search CTA at {width}px')
        page.close()
    browser.close()
