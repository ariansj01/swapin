<?php
declare(strict_types=1);

// No raw device secret is persisted on the server, including in PHP sessions.
const DEVICE_COOKIE = '__Host-swaapin-device';
const DEVICE_ABSOLUTE = 14 * 86400;
const DEVICE_IDLE = 7 * 86400;
const DEVICE_LIMIT = 5;

function device_enabled(): bool {
    return !is_file(STORAGE_DIR.'/auth/remember.disabled')
        && is_readable(STORAGE_DIR.'/auth/remember.key')
        && (session_get_cookie_params()['secure'] ||
            (APP_ENV === 'testing' && PHP_SAPI === 'cli-server' && $_SERVER['REMOTE_ADDR'] === '127.0.0.1'));
}

function device_hash(#[SensitiveParameter] string $secret): string {
    $key = file_get_contents(STORAGE_DIR.'/auth/remember.key');
    if (!is_string($key) || strlen($key) !== 32) throw new RuntimeException('Device key unavailable');
    return hash_hmac('sha256', $secret, $key);
}

function device_cookie(#[SensitiveParameter] string $value, int $expires): void {
    if (!setcookie(DEVICE_COOKIE, $value, [
        'expires'=>$expires, 'path'=>'/', 'httponly'=>true, 'secure'=>true, 'samesite'=>'Strict'
    ])) throw new RuntimeException('Device cookie unavailable');
}

function device_present(): bool {
    return isset($_COOKIE[DEVICE_COOKIE]) && is_string($_COOKIE[DEVICE_COOKIE])
        && preg_match('/\A[a-f0-9]{64}\z/D', $_COOKIE[DEVICE_COOKIE]) === 1;
}

function device_transaction(callable $fn): mixed {
    $db = DB::pdo();
    $db->beginTransaction();
    try {
        $result = $fn();
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw new RuntimeException('Device operation failed');
    }
}

function device_revoke(string $family, int $uid): void {
    DB::query('UPDATE remembered_devices SET revoked_at=UNIX_TIMESTAMP()
               WHERE family=? AND user_id=? AND revoked_at IS NULL', [$family, $uid]);
}

function device_forget(): void {
    if (!empty($_SESSION['device_family'])) {
        device_revoke($_SESSION['device_family'], (int)($_SESSION['user_id'] ?? $_SESSION['remembered_uid'] ?? 0));
    }
    if (device_present() && is_readable(STORAGE_DIR.'/auth/remember.key')) {
        $digest = device_hash($_COOKIE[DEVICE_COOKIE]);
        DB::query('UPDATE remembered_devices SET revoked_at=UNIX_TIMESTAMP()
                   WHERE revoked_at IS NULL AND (verifier=? OR family IN
                    (SELECT family FROM remembered_spent WHERE verifier=?))', [$digest,$digest]);
    }
    if (isset($_COOKIE[DEVICE_COOKIE]) || isset($_SESSION['device_family'])) device_cookie('',1);
    unset($_SESSION['device_family'], $_SESSION['remembered_uid'], $_COOKIE[DEVICE_COOKIE]);
}

function device_enroll(int $uid): bool {
    if (!device_enabled() || (int)($_SESSION['user_id'] ?? 0) !== $uid || $uid < 1) return false;
    $secret = bin2hex(random_bytes(32));
    $digest = device_hash($secret);
    $family = bin2hex(random_bytes(16));
    $end = device_transaction(static function () use ($uid,$digest,$family) {
        // Serialize the per-account limit, including concurrent sign-ins.
        if (!DB::fetch("SELECT id FROM users WHERE id=? AND is_active=1 AND role='user' FOR UPDATE",[$uid])) return 0;
        $live = DB::fetchAll('SELECT family FROM remembered_devices WHERE user_id=? AND revoked_at IS NULL
            AND idle_end>UNIX_TIMESTAMP() AND absolute_end>UNIX_TIMESTAMP() ORDER BY issued_at,family FOR UPDATE',[$uid]);
        while (count($live) >= DEVICE_LIMIT) device_revoke(array_shift($live)['family'],$uid);
        $now = (int)DB::query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
        DB::query('INSERT INTO remembered_devices(family,user_id,verifier,issued_at,idle_end,absolute_end)
            VALUES(?,?,?,?,?,?)',[$family,$uid,$digest,$now,$now+DEVICE_IDLE,$now+DEVICE_ABSOLUTE]);
        return $now+DEVICE_IDLE;
    });
    if (!$end) return false;
    device_cookie($secret,$end);
    $_SESSION['device_family'] = $family;
    // Both tables contain only authentication metadata. Retain spent digests
    // until the original family deadline; bound each cleanup batch.
    DB::query('DELETE FROM remembered_devices WHERE absolute_end<=UNIX_TIMESTAMP() LIMIT 25');
    return true;
}

function device_after_login(int $uid, bool $optIn): void {
    unset($_SESSION['remember_choice']);
    if (!$optIn || !device_enabled()) return;
    try {
        device_enroll($uid);
    } catch (Throwable) {
        // Interactive authentication remains valid even when enrollment fails.
        error_log('remember_device_enrollment_failed');
    }
}

function device_resume(): bool {
    if (!device_enabled() || !device_present() || isset($_SESSION['user_id']) || isset($_SESSION['remembered_uid'])) return false;
    $old = device_hash($_COOKIE[DEVICE_COOKIE]);
    $next = bin2hex(random_bytes(32));
    $digest = device_hash($next);
    $result = device_transaction(static function () use ($old,$digest) {
        $device = DB::fetch('SELECT family,user_id,absolute_end FROM remembered_devices
            WHERE verifier=? AND revoked_at IS NULL AND idle_end>UNIX_TIMESTAMP()
            AND absolute_end>UNIX_TIMESTAMP() FOR UPDATE',[$old]);
        if (!$device) {
            DB::query('UPDATE remembered_devices SET revoked_at=UNIX_TIMESTAMP()
                WHERE revoked_at IS NULL AND family IN (SELECT family FROM remembered_spent WHERE verifier=?)',[$old]);
            return null;
        }
        $uid = (int)$device['user_id'];
        if (!DB::fetch("SELECT id FROM users WHERE id=? AND is_active=1 AND role='user'",[$uid])) {
            device_revoke($device['family'],$uid);
            return null;
        }
        $end = min((int)$device['absolute_end'], time()+DEVICE_IDLE);
        DB::query('INSERT INTO remembered_spent(verifier,family) VALUES(?,?)',[$old,$device['family']]);
        $changed = DB::query('UPDATE remembered_devices SET verifier=?,idle_end=?
            WHERE family=? AND verifier=? AND revoked_at IS NULL AND idle_end>UNIX_TIMESTAMP()
            AND absolute_end>UNIX_TIMESTAMP()',[$digest,$end,$device['family'],$old])->rowCount();
        if ($changed !== 1) throw new RuntimeException('Rotation conflict');
        return [$uid,$device['family'],$end];
    });
    if (!$result) {
        device_cookie('',1);
        return false;
    }
    [$uid,$family,$end] = $result;
    $_SESSION = [];
    if (!session_regenerate_id(true)) return false;
    device_cookie($next,$end);
    // Never persist a full-strength user_id for remembered sessions. Older releases
    // and handlers that require a primary login treat these sessions as anonymous.
    $_SESSION['remembered_uid'] = $uid;
    $_SESSION['device_family'] = $family;
    $_SESSION['acquisition_first_touch_v1'] = 1;
    return true;
}

function device_request_allowed(): bool {
    return $_SERVER['REQUEST_METHOD'] === 'POST'
        && ($_SERVER['HTTP_ORIGIN'] ?? '') === APP_URL
        && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'same-origin'
        && ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '') === 'navigate'
        && ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') === 'document'
        && ($_SERVER['HTTP_SEC_FETCH_USER'] ?? '') === '?1';
}

function device_guard(): void {
    if (!isset($_SESSION['device_family']) && !isset($_SESSION['remembered_uid'])) return;
    header('Cache-Control: private, no-store');
    $uid = (int)($_SESSION['user_id'] ?? $_SESSION['remembered_uid'] ?? 0);
    $family = (string)($_SESSION['device_family'] ?? '');
    try {
        $valid = !device_enabled() ? null : DB::fetch("SELECT d.family,d.absolute_end,d.idle_end FROM remembered_devices d
            JOIN users u ON u.id=d.user_id WHERE d.family=? AND d.user_id=? AND d.revoked_at IS NULL
            AND d.idle_end>UNIX_TIMESTAMP() AND d.absolute_end>UNIX_TIMESTAMP() AND u.is_active=1 AND u.role='user'",
            [$family,$uid]);
    } catch (Throwable) {
        http_response_code(503);
        exit('بررسی نشست در حال حاضر ممکن نیست.');
    }
    if (!$valid) {
        if (device_present()) device_cookie('',1);
        $_SESSION = [];
        if (!session_regenerate_id(true)) {
            http_response_code(503);
            exit;
        }
        return;
    }
    // Keep an actively used device alive. Only a same-origin, user-activated
    // document navigation counts. No refresh on assets, heartbeat or polling.
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && device_present()
        && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'same-origin'
        && ($_SERVER['HTTP_SEC_FETCH_USER'] ?? '') === '?1'
        && ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') === 'document') {
        $digest = device_hash($_COOKIE[DEVICE_COOKIE]);
        $newEnd = min((int)$valid['absolute_end'], time()+DEVICE_IDLE);
        if ($newEnd > (int)$valid['idle_end']) {
            $changed = DB::query('UPDATE remembered_devices SET idle_end=?
                WHERE family=? AND verifier=? AND revoked_at IS NULL AND idle_end>UNIX_TIMESTAMP() AND idle_end<?',
                [$newEnd,$family,$digest,$newEnd])->rowCount();
            if ($changed === 1) device_cookie($_COOKIE[DEVICE_COOKIE],$newEnd);
        }
    }
    if (empty($_SESSION['remembered_uid'])) return;
    // Match the executed PHP file, not a user-controlled request path.
    $script = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
    $base = dirname(__DIR__).'/';
    if ($script && $script === realpath($base.'auth/logout.php')) return;
    if ($script && in_array($script,[realpath($base.'auth/login.php'),realpath($base.'auth/google-login.php')],true)) {
        // A primary sign-in must never inherit restored identity or verification flags.
        return;
    }
    $read = in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true);
    if ($read && $script && in_array($script,array_map('realpath',[
        $base.'index.php',$base.'my.php',$base.'listings/index.php',$base.'listings/all.php',
        $base.'listings/view.php',$base.'listings/saved.php',$base.'category/index.php'
    ]),true)) {
        define('DEVICE_READ_UID', $uid);
        return;
    }
    if (($read || $_SERVER['REQUEST_METHOD'] === 'POST') &&
        ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ($read ? 'document' : '')) === 'document') {
        $dest = safe_redirect_path($_SERVER['REQUEST_URI'] ?? '');
        if (!$read) $dest = '/my';
        header('Location: '.APP_URL.'/auth/login?reauth=1&redirect='.rawurlencode($dest),true,303);
        exit;
    }
    http_response_code(403);
    exit('برای ادامه دوباره وارد شوید.');
}
