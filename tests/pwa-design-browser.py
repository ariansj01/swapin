"""Check shared search, sidebar, step cards and gold contrast in isolated markup."""
import os
import re
from pathlib import Path
from playwright.sync_api import sync_playwright

css = Path('src/css/main.css').read_text(encoding='utf-8')
layout = Path('includes/layout.php').read_text(encoding='utf-8')
form = re.search(r'<form class="navbar-searchbar-form".*?</form>', layout, re.S).group(0)
form = form.replace('{$url}', 'https://fixture.invalid').replace('{$navSearchAction}', 'https://fixture.invalid').replace('{$search}', '').replace('{$cityHiddenInput}', '')
assert 'navbar-searchbar-form__submit' in form
modal_form = re.search(r'<form id="search-modal-form".*?</form>', layout, re.S).group(0)
modal_form = modal_form.replace('{$url}', 'https://fixture.invalid').replace('{$searchValue}', '')
listings_source = Path('listings/all.php').read_text(encoding='utf-8')
assert re.search(r'<form method="GET" action="<\?= APP_URL \?>/iran".*?<button type="submit" class="btn btn-primary">\s*<i class="bi bi-search"></i> جستجو', listings_source, re.S)
cards = ''.join(f'''<article class="step-card step-card--compact is-visible"><div class="step-card__content step-card__content--compact">
<div class="step-card__icon-wrap"><div class="step-card__icon step-card__icon--compact"><i>◆</i></div></div>
<div class="step-card__text step-card__text--compact"><h3>مرحله {i}</h3><p>توضیح کوتاه و خوانا برای مرحله</p></div>
</div></article>''' for i in range(1, 5))
markup = f'''<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8"><style>{css}</style></head>
<body><header class="navbar"><div class="navbar-top"><div class="navbar-inner navbar-top-inner">
<button id="nav-hamburger">منو</button><div class="navbar-city-search-wrapper"><div class="navbar-city-select">
<button class="navbar-city-select__btn">تهران</button></div>{form}</div><a class="navbar-brand">سواپین</a>
</div></div></header><main><div class="container"><section class="home-steps home-steps--compact" id="home-steps">
<div class="steps-grid steps-grid--compact">{cards}</div></section>
<aside class="home-sidebar"><nav class="home-sidebar-cats"><a class="home-sidebar-cats__item" href="#">
<span class="home-sidebar-cats__icon"><span class="home-sidebar-cats__icon-img">◆</span></span>
<span class="home-sidebar-cats__label">لوازم خانه و آشپزخانه</span></a></nav></aside></div></main></body></html>'''

with sync_playwright() as pw:
    options = {'channel': os.environ['VISUAL_BROWSER_CHANNEL']} if os.environ.get('VISUAL_BROWSER_CHANNEL') else {}
    browser = pw.chromium.launch(headless=True, **options)
    for width in (320, 390, 768, 1024, 1440):
        page = browser.new_page(viewport={'width': width, 'height': 850})
        page.route('https://fixture.invalid/**', lambda route: route.fulfill(body='<h1>نتایج جستجو</h1>', content_type='text/html'))
        page.set_content(markup)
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
        assert metrics['cardCount'] == 4, metrics
        assert metrics['card']['width'] >= 115, metrics
        assert not metrics['trackOverflow'] and metrics['trackDisplay']=='grid', metrics
        boxes=page.locator('.step-card--compact').evaluate_all('els=>els.map(e=>e.getBoundingClientRect().toJSON())')
        assert boxes[0]['x']>boxes[1]['x'] and boxes[0]['top']==boxes[1]['top']
        assert (boxes[2]['top']>boxes[0]['top']) == (width<=768)
        assert metrics['iconColor'] != 'rgb(255, 255, 255)', metrics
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
