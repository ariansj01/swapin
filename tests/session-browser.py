"""Loopback HTTP test of the app session helpers, worker and logout dialog.

The test server only exists in a temporary directory. Identity verification,
the user lookup and event recording are stubs. No application DB is opened.
"""
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
from playwright.sync_api import sync_playwright


def build_site(site):
    source = Path('includes/config.php').read_text(encoding='utf8')
    bootstrap = source[source.index("if (!defined('SKIP_SESSION')"):source.index("// First observed touch")]
    helpers = source[source.index('function auth_user()'):source.index('function user_profile_is_complete(')]
    for path in ('includes/security.php', 'src/js/app.js', 'sw-core.js', 'sw.js', 'sw-android.js'):
        shutil.copyfile(path, site / Path(path).name)
    (site / 'behavior.php').write_text('<?php function behavior_record_business_event(...$args) {}')
    logout = Path('auth/logout.php').read_text(encoding='utf8')
    (site / 'logout.php').write_text(logout.replace("require_once __DIR__ . '/../includes/config.php';", ''))
    (site / 'router.php').write_text("""<?php
    define('STORAGE_DIR', __DIR__);
    define('APP_URL', 'http://127.0.0.1:' . $_SERVER['SERVER_PORT']);
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (in_array($path, ['/sw-core.js','/sw.js','/sw-android.js','/app.js'], true)) return false;
    if (str_starts_with($path, '/src/') || $path === '/offline.html') { echo 'offline'; exit; }
    require __DIR__.'/security.php';
    class DB {
        static function query(...$args) {}
        static function fetch($query, $args) {return $args[0] === 17 ? ['id'=>17] : null;}
    }
    function user_profile_is_complete($user) {return true;}
    if ($path === '/gc') ini_set('session.gc_maxlifetime', '1');
    """ + bootstrap + helpers + """
    switch ($path) {
        case '/':
        case '/auth/login':
            echo '<form method="post" action="/signin"><input type="hidden" name="_csrf" value="'.csrf_token().'"><button>Sign in</button></form>';
            break;
        case '/signin':
            csrf_verify_or_fail();
            login_user(17);
            header('Location: /my');
            break;
        case '/auth/logout': require __DIR__.'/logout.php'; break;
        case '/gc': session_gc(); break;
        case '/my':
        case '/profile':
        case '/trades':
        case '/chat':
        case '/listings/offers':
            require_auth();
            echo '<script defer src="/app.js"></script><main id="account">Private fixture</main>
              <form method="post" action="/auth/logout"><input type="hidden" name="_csrf" value="'.csrf_token().'"><button id="leave">Leave</button></form>';
            break;
        default: http_response_code(404);
    }
    """, encoding='utf8')


def serve(site, origin):
    process = subprocess.Popen([os.environ.get('PHP_BIN', 'php'), '-n', '-S', origin.split('//')[1],
                                'router.php'], cwd=site, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(100):
        if process.poll() is not None:
            raise RuntimeError('Local PHP server exited')
        try:
            with socket.create_connection(('127.0.0.1', int(origin.rsplit(':', 1)[1])), .1):
                return process
        except OSError:
            time.sleep(.04)
    process.terminate()
    raise RuntimeError('PHP did not start')


def exercise(browser, worker):
    with tempfile.TemporaryDirectory() as tmp:
        site = Path(tmp)
        build_site(site)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            origin = f'http://127.0.0.1:{sock.getsockname()[1]}'
        process = serve(site, origin)
        context = browser.new_context(base_url=origin, viewport={'width':390, 'height':740}, has_touch=True)
        try:
            page = context.new_page()
            page.set_default_timeout(5000)
            page.goto('/')
            if worker:
                page.evaluate("""async () => {
                    const old = await caches.open('swaapin-cache-android-v2');
                    await old.put('/my', new Response('old account'));
                    await old.put('/listings/offers', new Response('old offers'));
                    await old.put('/old', new Response('private', {headers:{'Cache-Control':'private, no-store'}}));
                    await old.put('/public.js', new Response('public'));
                    await navigator.serviceWorker.register('/sw-android.js');
                    await navigator.serviceWorker.ready;
                }""")
                page.wait_for_function('!!navigator.serviceWorker.controller')
                assert page.evaluate("""async () => !!await caches.match('/public.js') &&
                    !await caches.match('/old') && !await caches.match('/my')""")
            before = context.cookies()[0]['value']
            page.get_by_text('Sign in').click()
            page.wait_for_url('**/my')
            assert context.cookies()[0]['value'] != before
            for path in ('/profile', '/chat', '/listings/offers', '/trades', '/my'):
                page.goto(path)
                page.locator('#account').wait_for()
            if worker:
                assert not page.evaluate("""async () => {
                    for (const k of await caches.keys()) {
                        const cache = await caches.open(k);
                        if (await cache.match('/my') || await cache.match('/listings/offers')) return true;
                    }
                    return false;
                }"""), 'Protected HTML was cached'
            other = context.new_page()
            other.goto('/profile')
            other.locator('#account').wait_for()
            dev = context.new_cdp_session(page)
            dev.send('Page.setWebLifecycleState', {'state':'frozen'})
            context.set_offline(True)
            context.set_offline(False)
            dev.send('Page.setWebLifecycleState', {'state':'active'})
            page.bring_to_front()
            page.reload()
            page.locator('#account').wait_for()
            page.close()
            process.terminate()
            process.wait(timeout=5)
            process = serve(site, origin)
            page = context.new_page()
            page.goto('/my')
            page.locator('#account').wait_for()
            posts = []
            page.on('request', lambda r: posts.append(1) if r.method == 'POST' else None)
            dialog = page.locator('.logout-confirm')
            for action in ('cancel', 'escape', 'outside', 'confirm'):
                page.locator('#leave').tap()
                dialog.wait_for(state='visible')
                assert page.locator('.logout-confirm__cancel').evaluate('e=>e===document.activeElement')
                if action == 'confirm':
                    page.locator('.logout-confirm__submit').tap()
                    page.wait_for_url(origin + '/')
                    assert len(posts) == 1
                    break
                if action == 'cancel':
                    page.locator('.logout-confirm__cancel').tap()
                elif action == 'escape':
                    page.keyboard.press('Escape')
                else:
                    page.touchscreen.tap(3, 3)
                dialog.wait_for(state='hidden')
                assert not posts
                other.reload()
                other.locator('#account').wait_for()
            page.go_back()
            page.wait_for_url('**/auth/login?redirect=%2Fmy')
            assert not page.locator('#account').count()
            other.reload()
            other.wait_for_url('**/auth/login?redirect=%2Fprofile')
            page.get_by_text('Sign in').click()
            page.wait_for_url('**/my')
            time.sleep(2.2)
            with browser.new_context(base_url=origin) as cleaner:
                cleaner.new_page().goto('/gc')
            page.reload()
            page.wait_for_url('**/auth/login?redirect=%2Fmy')
            print('PASS session lifecycle, logout, Back and expiry, worker:', worker)
        finally:
            context.close()
            process.terminate()
            process.wait(timeout=5)


with sync_playwright() as pw:
    with pw.chromium.launch(channel=os.getenv('VISUAL_BROWSER_CHANNEL'), headless=True) as browser:
        exercise(browser, False)
        exercise(browser, True)
