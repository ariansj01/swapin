"""Verify the login component without contacting an SMS or authentication service."""
import os
from pathlib import Path
from urllib.parse import parse_qs

from playwright.sync_api import sync_playwright


app = Path('src/js/app.js').read_text(encoding='utf8')
login = Path('auth/login.php').read_text(encoding='utf8')
assert 'id="loginOtpGroup"' in login and 'id="otpForm"' in login
assert 'name="action" value="verify_otp"' in login
assert 'for ($i = 0; $i < 6; $i++)' in login
url = 'https://login.invalid/auth/login?step=otp&redirect=%2Fmy'
html = """<form method="post" id="otpForm" target="response">
<input type="hidden" name="action" value="verify_otp">
<input type="hidden" name="code">
<div class="otp-group" data-target="code" id="loginOtpGroup">""" + (
    '<input class="otp-group__digit" pattern="[0-9]" maxlength="1" inputmode="numeric">' * 6
) + '</div><button type="submit">Continue</button></form><iframe name="response"></iframe>'


def check(browser, mode):
    with browser.new_context(has_touch=True, viewport={'width': 360, 'height': 568}) as ctx:
        page = ctx.new_page()
        posts = []

        def intercept(route):
            req = route.request
            if req.url != url:
                return route.abort()
            if req.method == 'POST':
                data = parse_qs(req.post_data or '')
                posts.append(data.get('action') == ['verify_otp'] and data.get('code') == ['123456'])
                return route.fulfill(status=200, body='OK')
            return route.fulfill(content_type='text/html', body=html if mode != 'other' else
                                 html.replace('loginOtpGroup', 'otherGroup'))

        page.route('**/*', intercept)
        page.goto(url)
        page.add_script_tag(content=app[app.index('function initOtpInputs()'):app.index('function initScrollReset()')]
                            + '\ninitOtpInputs();')
        digits = page.locator('.otp-group__digit')
        digits.first.focus()
        if mode == 'typed':
            page.keyboard.type('12345')
            page.keyboard.press('Enter')
            page.wait_for_timeout(150)
            assert not posts
            page.keyboard.press('6')
        elif mode == 'paste':
            digits.nth(3).evaluate("""el => {
                const clipboardData = new DataTransfer();
                clipboardData.setData('text/plain', '۱۲۳-۴۵۶');
                el.dispatchEvent(new ClipboardEvent('paste',{clipboardData,bubbles:true,cancelable:true}));
            }""")
        elif mode == 'autofill':
            page.keyboard.insert_text('١٢٣٤٥٦')
        elif mode == 'invalid':
            page.keyboard.insert_text('1234567')
            page.keyboard.insert_text('123x456')
        elif mode == 'other':
            page.keyboard.type('123456')
        if mode in ('invalid', 'other'):
            page.wait_for_timeout(200)
            assert not posts
        else:
            page.wait_for_function("document.querySelector('#otpForm button').disabled", timeout=2000)
            page.wait_for_timeout(200)
            assert posts == [True], mode
            page.evaluate("""() => {
              const form = document.getElementById('otpForm');
              form.querySelector('input.otp-group__digit').dispatchEvent(new Event('input'));
              form.requestSubmit();
              form.querySelector('button').click();
            }""")
            page.wait_for_timeout(350)
            assert posts == [True] and page.locator('button').is_disabled(), mode
        print('PASS login OTP', mode)


with sync_playwright() as pw, pw.chromium.launch(channel=os.getenv('VISUAL_BROWSER_CHANNEL')) as browser:
    for mode in ('typed', 'paste', 'autofill', 'invalid', 'other'):
        check(browser, mode)
