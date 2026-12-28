"""Use the public guest markup in memory. All browser traffic stays inside the fixture."""
from pathlib import Path
import base64, json, os, re
from urllib.request import urlopen
from playwright.sync_api import sync_playwright

with urlopen('https://swaapin.ir/listings/create', timeout=20) as response:
    html = response.read().decode('utf8')
def read(file):
    return Path(file).read_text(encoding="utf8")

script = read("listings/create.php").split('const STORE_MODE =',1)[1]
script = 'const STORE_MODE = false;\nconst IS_GUEST=false;\nconst DRAFT_KEY="fixture";\nconst DRAFT_KEY_GUEST="guest";\n' + '\n'.join(
    re.search('const '+name+r' = .*?;\n',html)[0] for name in
    ['SWAAPIN_SUBCATS','SWAAPIN_CAT_SCHEMA','SWAAPIN_SUBCAT_PRESELECT','SWAAPIN_CONDITION_LABELS'])
script += """
const root = Object.keys(SWAAPIN_SUBCATS).find(k=>SWAAPIN_SUBCATS[k].length);
const BRAND_CATEGORIES = new Set([Number(root)]);
const showToast = msg => window.lastMessage=msg;
const swaapinAiValuateFromBrowser = async()=>{throw Error('offline')};
const swaapinAiFillDetailsFromBrowser = async()=>{throw Error('offline')};
const swaapinAiImproveTextFromBrowser = async()=>{throw Error('خطای آزمایشی')};
const L={map:()=>({on(k,f){window.pick=f},setView(){return this},getZoom(){return 13},invalidateSize(){}}),
 tileLayer:()=>({addTo(){}}),marker:()=>({addTo(){return this},on(){},setLatLng(){}})};
""" + read('src/js/listing-location.js') + '\nlet currentStep = 1;' + read('listings/create.php').split('let currentStep = 1;')[1].split('</script>')[0].replace('<?= MAX_IMAGES ?>','8')
markup = html[html.index('<div class="wizard-page'):html.index('const STORE_MODE =')].split('<script')[0]
markup = re.sub(r'<input[^>]*csrf[^>]*>', '', markup, flags=re.I)
page = '<meta charset="utf-8"><style>'+read('src/css/listing-wizard.css')+'</style>'+markup+'<script>'+script+'</script>'
tiny = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZsAAAAASUVORK5CYII=")
pic = {'name':'fixture.png','mimeType':'image/png','buffer':tiny}
with sync_playwright() as pw:
    browser=pw.chromium.launch(headless=True, **({'channel': os.environ['VISUAL_BROWSER_CHANNEL']} if os.environ.get('VISUAL_BROWSER_CHANNEL') else {}))
    for width in [390,768,1440]:
        p=browser.new_page(viewport={'width':width,'height':900},service_workers='block')
        errors=[]
        delayed=[]
        p.on("pageerror",lambda e: errors.append(str(e)[:100]))
        p.set_default_timeout(3500)
        def route(r):
            if r.request.method=='POST':
                r.abort()
                raise AssertionError('unexpected network submit')
            if r.request.is_navigation_request():
                return r.fulfill(content_type='text/html',body=page)
            if 'listing_location.php' in r.request.url:
                if 'city_center' in r.request.url and not delayed:
                    delayed.append(r)
                    return
                return r.fulfill(json={'ok':True,'lat':35.7,'lng':51.4,'neighborhoods':['آزمایشی'],'neighborhood':'آزمایشی'})
            if 'catalog.php' in r.request.url:
                if '&model=' in r.request.url:
                    return r.fulfill(json={'trims':[]})
                if '&brand=' in r.request.url:
                    return r.fulfill(json={'models':[{'id':1,'name':'مدل'}]})
                return r.fulfill(json={'brands':[{'id':1,'name':'نمونه'}]})
            r.fulfill(body='')
        p.route('**/*',route)
        p.goto("https://fixture.invalid/listings/create")
        def js(s): return p.evaluate(s)
        def next_step():
            assert not btn.is_disabled(), (width,js('currentStep'),errors)
            btn.click()
        btn=p.locator('#wizard-next-btn')
        assert not errors,errors
        js("document.querySelectorAll('[name=deal_type]').forEach(x=>x.checked=false); applyDealType()")
        p.wait_for_function("getComputedStyle(document.querySelector('#wizard-next-btn')).opacity < 1")
        assert btn.is_disabled() and float(btn.evaluate('e=>getComputedStyle(e).opacity'))<1
        js("document.querySelector('#deal-type-both').click()")
        next_step()
        assert btn.is_disabled()
        p.fill('#wz-title','کالای آزمایشی')
        p.fill('#wz-desc','این توضیحات فقط برای آزمایش فرم در محیط ایزوله است')
        js("__swaapinCatPickers['cat-pick'].setCategory(root,SWAAPIN_SUBCATS[root][0].id)")
        p.select_option('#wz-city',index=1)
        p.wait_for_function("document.querySelector('.listing-location-picker').classList.contains('is-loading')")
        p.select_option('#wz-city',index=2)
        p.wait_for_function('!!window.pick')
        delayed[0].fulfill(json={'ok':True,'lat':30,'lng':45,'neighborhoods':['old']})
        p.wait_for_function("!document.querySelector('.listing-location-picker').classList.contains('is-loading')")
        assert float(p.input_value('#wz-latitude'))==35.7
        js("pick({latlng:{lat:35.72,lng:51.42}})")
        p.wait_for_function("document.querySelector('#wz-neighborhood-hidden').value !== ''")
        assert btn.is_disabled()
        p.set_input_files('#wz-images',dict(pic,mimeType='text/plain'))
        assert btn.is_disabled()
        p.set_input_files('#wz-images',[pic]*8)
        p.wait_for_function("document.querySelectorAll('.image-preview').length===8")
        js("for(let i=0;i<8;i++) removeImg(i)")
        assert btn.is_disabled()
        p.set_input_files('#wz-images',pic)
        p.wait_for_function("document.querySelectorAll('.image-preview').length===1")
        next_step()
        js("document.querySelectorAll('#wz-cat-fields select').forEach(e=>{e.selectedIndex=1;e.dispatchEvent(new Event('change'))})")
        p.wait_for_function("document.querySelector('#catalog-picker').style.display !== 'none'")
        assert btn.is_disabled()
        p.fill('#catalog-brand','نمونه')
        p.locator('#catalog-brand').press('Tab')
        p.wait_for_function("document.querySelector('#catalog-model-list option') !== null")
        p.fill('#catalog-model','مدل')
        assert not btn.is_disabled()
        p.fill('#catalog-model','')
        assert btn.is_disabled()
        p.fill('#catalog-model','مدل')
        p.locator('#catalog-model').press('Tab')
        next_step()
        assert btn.is_disabled()
        p.fill('#wz-sell-price','150000')
        assert not btn.is_disabled()
        next_step()
        assert p.locator('#wz-review-images img').count()==1
        p.locator('#wizard-back-btn').click()
        assert p.input_value('#wz-sell-price').replace(',', '')=='150000'
        next_step()
        js("""document.querySelector('#wizard-form').addEventListener('submit',e=>{
            window.sent=!e.defaultPrevented && new FormData(e.target).getAll('images[]').length===1;
            e.preventDefault();})""")
        p.locator('#wizard-submit-btn').click()
        assert js('window.sent'),errors
        assert p.locator('#wizard-submit-btn').is_disabled()
        assert not errors, errors
        print('PASS wizard',width)
        p.close()
    browser.close()
