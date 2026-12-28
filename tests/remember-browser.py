"""Real OTP handler, Chrome and disposable MariaDB. Never load app .env or send SMS."""
import os, secrets, shutil, socket, subprocess, tempfile, time
from pathlib import Path
from contextlib import contextmanager, ExitStack
from playwright.sync_api import sync_playwright

php = os.getenv('PHP_BIN','php')
docker = os.getenv('DOCKER_BIN','docker')
root = Path.cwd()
device = '__Host-swaapin-device'
name = 'swaapin-remember-test-' + secrets.token_hex(5)
image = 'mariadb:11.4'
env = dict(os.environ, MARIADB_DATABASE='swaapin_remember_fixture', MARIADB_USER='fixture',
           MARIADB_PASSWORD=secrets.token_hex(24), MARIADB_RANDOM_ROOT_PASSWORD='1',
           FIXTURE_CODE=str(secrets.randbelow(900000)+100000))
php_args = [php]
if os.name == 'nt':
    php_args += ['-n','-d','extension_dir='+str(Path(php).parent/'ext'),'-d','extension=pdo_mysql']
php_args += ['-d','display_errors=0','-d','log_errors=0']

def docker_output(*args):
    return subprocess.check_output([docker,*args],env=env,stderr=subprocess.DEVNULL,text=True).strip()

def run_sql(sql):
    sql_code = """$p=new PDO('mysql:host=127.0.0.1;port='.getenv('TEST_PORT').';dbname=swaapin_remember_fixture',
        'fixture',getenv('MARIADB_PASSWORD'));
        if ($p->query('SELECT @@hostname')->fetchColumn()!==getenv('TEST_HOST')) exit(9);
        $p->exec(stream_get_contents(STDIN));"""
    return subprocess.run(php_args+['-r',sql_code],env=env,input=sql,text=True,
                         stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,check=True)

def setup(site):
    (site/'includes').mkdir()
    (site/'auth').mkdir()
    (site/'storage/auth').mkdir(parents=True)
    (site/'storage/auth/remember.key').write_bytes(secrets.token_bytes(32))
    for f in ('includes/remember_device.php','includes/security.php','auth/login.php',
              'auth/google-login.php','auth/logout.php','my.php','src/js/app.js','sw-android.js','sw-core.js'):
        path = site/f
        path.parent.mkdir(parents=True,exist_ok=True)
        shutil.copyfile(f,path)
    (site/'includes/behavior.php').write_text('<?php function behavior_record_business_event(...$args) {}')
    (site/'includes/layout.php').write_text("""<?php
    function render_head(...$a){echo '<!doctype html><meta charset="utf-8"><html dir="rtl"><body>'; }
    function render_footer(){echo '<script src="/src/js/app.js"></script></body></html>';}
    function render_navbar($user) {}
    function render_panel_styles() {}
    function is_store_seller($user){return false;}
    function user_provider_type($user){return '';}
    function panel_nav_items($user){return [];}
    function persian_digits($s){return $s;}
    """)
    src = Path('includes/config.php').read_text(encoding='utf8')
    config = """<?php
    if (PHP_SAPI!=='cli-server'||$_SERVER['REMOTE_ADDR']!=='127.0.0.1') exit;
    define('STORAGE_DIR',dirname(__DIR__).'/storage');
    define('APP_ENV','testing');
    define('APP_URL','http://127.0.0.1:'.$_SERVER['SERVER_PORT']);
    define('DB_HOST','127.0.0.1;port='.getenv('TEST_PORT'));
    define('DB_NAME','swaapin_remember_fixture');
    define('DB_USER','fixture');
    define('DB_PASS',getenv('MARIADB_PASSWORD'));
    define('DB_CHAR','utf8mb4');
    define('SWAAPIN_READ_ONLY_PREVIEW',false);
    define('APP_NAME','Swaapin');
    define('OTP_EXPIRE',120);
    define('LOGO_URL','/logo');
    require __DIR__.'/security.php';
    require __DIR__.'/remember_device.php';
    function h($s){return htmlspecialchars($s);}
    function google_client_id(){return '';}
    function google_login_enabled(){return true;}
    function google_verify_id_token($v){return $v==='fixture' ? ['verified'=>true] : null;}
    function google_find_or_create_user($c){return ['user_id'=>1,'is_new'=>false];}
    function sms_mask_phone($s){return '';}
    function swapin_debug_log(...$a){}
    function user_profile_is_complete($u){return true;}
    function send_otp_sms($p,$c){
      DB::query('UPDATE otp_codes SET code=? WHERE phone=?',[password_hash(getenv('FIXTURE_CODE'),PASSWORD_BCRYPT),$p]);
      return true;
    }
    """
    for start,end in [("if (!defined('SKIP_SESSION')","// First observed touch"),
                      ('class DB {','function db_table_columns('),
                      ('function auth_user()', 'function user_profile_is_complete('),
                      ('function clean(mixed','\n}'),('function normalize_digits(', '\n}')]:
        at = src.index(start)
        config += src[at:src.index(end,at)+(2 if end=='\n}' else 0)]+'\n'
    (site/'includes/config.php').write_text(config,encoding='utf8')
    (site/'index.php').write_text("<?php require __DIR__.'/includes/config.php';echo 'home';")
    (site/'wallet.php').write_text("<?php require __DIR__.'/includes/config.php';require_auth();echo 'sensitive';")
    (site/'router.php').write_text("""<?php
    $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
    if(in_array($path,['/sw-android.js','/sw-core.js','/src/js/app.js'],true))return false;
    if(in_array($path,['/auth/login','/auth/google-login','/auth/logout','/my','/wallet','/'],true)){
      $_SERVER['SCRIPT_FILENAME']=__DIR__.($path==='/'?'/index':$path).'.php';
      require $_SERVER['SCRIPT_FILENAME'];exit;
    }
    echo 'static';
    """)
    (site/'launch.html').write_text('<title>Swaapin</title>')

def cookie(ctx,key=device):
    return next((c for c in ctx.cookies() if c['name']==key),None)

def start():
    proc=subprocess.Popen(php_args+['-S',origin.split('//')[1],'router.php'],cwd=site,env=env,
                          stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    for _ in range(100):
        if proc.poll() is not None: raise RuntimeError('Fixture PHP stopped')
        try:
            with socket.create_connection(('127.0.0.1',port),.1): return proc
        except OSError: time.sleep(.04)
    proc.terminate()
    raise RuntimeError('PHP did not start')

def goto(p,path):
    return p.goto(origin+path,wait_until='load')

def logged(p):
    goto(p,'/my')
    return bool(p.locator('.my-logout').count())

def sign_in(p,opt=True):
    goto(p,'/auth/login')
    assert not p.locator('#rememberDevice').is_checked()
    if opt: p.locator('#rememberDevice').check()
    p.locator('#login-phone').fill('09000000000')
    p.locator('#sendBtn').click()
    if not p.locator('#loginOtpGroup input').count():
        # All fixture profiles share one loopback IP. Assert the real limit before
        # starting a new quota window in the disposable fixture only.
        assert 'تعداد درخواست' in p.locator('.alert-danger').inner_text()
        print('PASS OTP request rate limit')
        (site/'storage/rate_limit').rename(site/'storage/first-rate-window')
        goto(p,'/auth/login')
        if opt: p.locator('#rememberDevice').check()
        p.locator('#login-phone').fill('09000000000')
        p.locator('#sendBtn').click()
    p.locator('#loginOtpGroup input').first.wait_for()
    assert 'phone=' not in p.url
    p.keyboard.insert_text(env['FIXTURE_CODE'])
    p.wait_for_url(origin+'/')
    assert logged(p)
    assert bool(cookie(p.context))==opt

def resume(p):
    goto(p,'/auth/login')
    with p.expect_navigation(wait_until='load'), p.expect_response(
            lambda r:r.request.method=='POST' and r.url==origin+'/auth/login') as resp:
        p.locator('.device-resume button').tap()
    return resp.value.status

@contextmanager
def profile(tag,app):
    args=['--app='+(site/'launch.html').as_uri()] if app else []
    with pw.chromium.launch_persistent_context(str(site.parent/tag),channel=os.getenv('VISUAL_BROWSER_CHANNEL'),
            args=args,ignore_default_args=['--no-startup-window'],headless=True,has_touch=True,
            viewport={'width':390,'height':740}) as ctx:
        p=ctx.pages[0] if app else ctx.new_page()
        p.set_default_timeout(7000)
        if app: p.wait_for_url('**/launch.html')
        goto(p,'/')
        assert p.evaluate("matchMedia('(display-mode: standalone)').matches")==app
        if app:
            p.evaluate("""async()=>{await navigator.serviceWorker.register('/sw-android.js');
                await navigator.serviceWorker.ready}""")
            p.wait_for_function('!!navigator.serviceWorker.controller')
        yield p

def lifecycle(app,opt):
    tag='profile'+str(app)+str(opt)
    with profile(tag,app) as p:
        sign_in(p,opt)
        if opt:
            grant=cookie(p.context)
            assert grant['httpOnly'] and grant['secure'] and grant['sameSite']=='Strict' and grant['path']=='/'
            assert 604680 < grant['expires']-time.time() <=604810
            assert device not in p.evaluate('document.cookie')
            assert grant['value'] not in p.content() and grant['value'] not in p.url
            assert goto(p,'/wallet').status==200 and p.url.endswith('/wallet')
    with profile(tag,app) as p:
        assert not logged(p)
        if not opt:
            assert not cookie(p.context) and not p.locator('.device-resume').count()
            print('PASS ordinary login unchanged, standalone',app)
            return
        assert cookie(p.context)['value']==grant['value']
        old=cookie(p.context,'PHPSESSID')
        assert p.evaluate("""async()=> (await fetch('/auth/login',{method:'POST',
             body:new FormData(document.querySelector('.device-resume'),document.querySelector('.device-resume button'))})).status""")==403
        assert p.context.request.post(origin+'/auth/login',form={'action':'resume_device'}).status==403
        assert resume(p)==303 and logged(p)
        current=cookie(p.context)
        assert current['value']!=grant['value'] and cookie(p.context,'PHPSESSID')['value']!=old['value']
        goto(p,'/wallet')
        assert '/auth/login?reauth=1' in p.url and not p.locator('.device-resume').count()
        assert p.context.request.post(origin+'/wallet').status==403
        assert p.context.request.post(origin+'/auth/logout').status==403 and logged(p)
        p.locator('.my-logout button').tap()
        p.keyboard.press('Escape')
        assert logged(p)
        p.locator('.my-logout button').tap()
        p.locator('.logout-confirm__submit').tap()
        p.wait_for_url(origin+'/')
        p.go_back()
        p.wait_for_url('**/auth/login?redirect=%2Fmy')
        assert not cookie(p.context) and not logged(p)
        p.context.add_cookies([current])
        assert resume(p)!=303 and not logged(p)
        print('PASS opt-in, restart, gesture, rotation, step-up, logout and Back, standalone',app)

def policies(browser):
    with ExitStack() as stack:
        def fresh():
            ctx=stack.enter_context(browser.new_context(has_touch=True))
            page=ctx.new_page()
            page.set_default_timeout(5000)
            return page
        def google():
            p=fresh()
            goto(p,'/auth/login')
            p.evaluate("""()=>{const f=document.querySelector('#phoneForm');
              f.action='/auth/google-login';f.querySelector('#rememberDevice').checked=true;
              const input=document.createElement('input');input.name='credential';input.value='fixture';
              f.append(input);f.submit()}""")
            p.wait_for_url(origin+'/')
            assert logged(p)
            return p
        a,b=google(),google()
        run_sql('UPDATE remembered_devices SET idle_end=UNIX_TIMESTAMP()+600 WHERE revoked_at IS NULL')
        b.evaluate("""()=>{const link=document.createElement('a');link.href='/my';
            link.id='visit';link.textContent='Account';document.body.prepend(link)}""")
        with b.expect_navigation():
            b.locator('#visit').click()
        assert cookie(b.context)['expires']-time.time()>6*86400
        run_sql("""UPDATE remembered_devices SET absolute_end=UNIX_TIMESTAMP()+3600,
            idle_end=UNIX_TIMESTAMP()+600 WHERE revoked_at IS NULL""")
        spent=cookie(a.context)
        a.context.clear_cookies(name='PHPSESSID')
        assert resume(a)==303 and logged(a)
        assert 3300 < cookie(a.context)['expires']-time.time() <=3605
        print('PASS rotation never extends the original absolute deadline')
        r=fresh()
        r.context.add_cookies([spent])
        assert resume(r)!=303 and not logged(r) and not logged(a) and logged(b)
        print('PASS spent token replay revokes only its own family')
        for field in ('idle_end','absolute_end'):
            p=google()
            run_sql('UPDATE remembered_devices SET '+field+'=UNIX_TIMESTAMP() WHERE revoked_at IS NULL')
            p.context.clear_cookies(name='PHPSESSID')
            assert resume(p)!=303 and not logged(p)
            print('PASS expiry',field)
        pages=[google() for _ in range(6)]
        assert sum(logged(p) for p in pages)==5
        p=next(p for p in pages if logged(p))
        p.locator('details summary').click()
        with p.expect_navigation():
            p.locator('button[name=forget_device]').first.click()
        assert sum(logged(q) for q in pages)==4
        p.locator('details summary').click()
        p.once('dialog',lambda dialog:dialog.accept())
        with p.expect_navigation():
            p.locator('button[value=all]').click()
        assert not any(logged(q) for q in pages)
        print('PASS five-device bound, single and all-device revocation')
        p=google()
        run_sql("UPDATE users SET role='admin'")
        assert not logged(p)
        run_sql("UPDATE users SET role='user'")
        p=google()
        (site/'storage/auth/remember.disabled').touch()
        assert not logged(p) and not p.locator('#rememberDevice').count()
        print('PASS role restriction and emergency disable')

with tempfile.TemporaryDirectory() as tmp, sync_playwright() as pw:
    site=Path(tmp)/'http'
    site.mkdir()
    setup(site)
    env['TEST_HOST']=name
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        port=sock.getsockname()[1]
    origin='http://127.0.0.1:'+str(port)
    docker_output('run','--rm','-d','--name',name,'--hostname',name,'--log-driver=none',
        '--tmpfs','/var/lib/mysql','-p','127.0.0.1::3306','-e','MARIADB_DATABASE','-e','MARIADB_USER',
        '-e','MARIADB_PASSWORD','-e','MARIADB_RANDOM_ROOT_PASSWORD',image)
    try:
        env['TEST_PORT']=docker_output('port',name,'3306/tcp').split(':')[-1]
        for _ in range(100):
            try:
                run_sql('SELECT 1')
                break
            except subprocess.CalledProcessError:
                time.sleep(.5)
        else: raise RuntimeError('Isolated MariaDB unavailable')
        run_sql("""CREATE TABLE users (id INT PRIMARY KEY,role VARCHAR(16),is_active INT,
          phone VARCHAR(30),phone_verified_at DATETIME,name VARCHAR(10),city VARCHAR(10),last_seen DATETIME);
          INSERT INTO users VALUES (1,'user',1,'+989000000000',NOW(),'Demo','Test',NOW());
          CREATE TABLE otp_codes(id INT PRIMARY KEY AUTO_INCREMENT,phone VARCHAR(30),code VARCHAR(128),
          used INT DEFAULT 0,expires_at DATETIME,created_at DATETIME);""")
        migration=Path('database/migrations/20261228_remember_device.sql').read_text()
        run_sql(migration)
        run_sql(migration)
        print('PASS additive MariaDB migration twice')
        server=start()
        try:
            for app in (False,True):
                for opt in (False,True):
                    lifecycle(app,opt)
            with pw.chromium.launch(channel=os.getenv('VISUAL_BROWSER_CHANNEL')) as browser:
                policies(browser)
        finally:
            server.terminate()
            server.wait(timeout=5)
    finally:
        docker_output('stop','-t','2',name)
