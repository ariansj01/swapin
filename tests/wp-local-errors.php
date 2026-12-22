<?php
define('ABSPATH', __DIR__);
function add_filter($hook, $callback, ...$args) { $GLOBALS['hooks'][$hook] = $callback; }
function __return_false() { return false; }
require dirname(__DIR__) . '/ops/wordpress/swaapin-local-errors.php';
class WP_Recovery_Mode_Email_Service {
    public function blocked() { return $GLOBALS['hooks']['pre_wp_mail'](null, []) === false; }
}
if (!(new WP_Recovery_Mode_Email_Service)->blocked() || $hooks['pre_wp_mail'](null, []) !== null ||
    $hooks['automatic_updates_send_debug_email']() !== false) exit(1);
foreach (['fail','critical','mixed','success'] as $type) {
    $ok = $type === 'success';
    if ($hooks['auto_core_update_send_email'](true, $type) !== $ok ||
        $hooks['auto_core_update_send_email'](false, $type) ||
        ($hooks['pre_wp_mail'](null, $hooks['auto_plugin_theme_update_email'](['to'=>'fixture'], $type)) === null) !== $ok) exit(2);
}
echo "PASS WordPress local error policy\n";
