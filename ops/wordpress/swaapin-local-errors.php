<?php
/** Plugin Name: Swaapin Local Errors */
defined('ABSPATH') || exit;

// Identify core error notifications by their caller, never by recipient or translated subject.
add_filter('pre_wp_mail', static function ($pre, $args) {
    if (in_array('X-Swaapin-Local-Error: 1', (array) ($args['headers'] ?? []), true)) {
        return false;
    }
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 16) as $frame) {
        if (($frame['class'] ?? '') === 'WP_Recovery_Mode_Email_Service') {
            return false;
        }
    }
    return $pre;
}, PHP_INT_MAX, 2);
add_filter('automatic_updates_send_debug_email', '__return_false', PHP_INT_MAX);
add_filter('auto_core_update_send_email', static function ($send, $type) {
    return $type === 'success' && $send;
}, PHP_INT_MAX, 2);
add_filter('auto_plugin_theme_update_email', static function ($email, $type) {
    if ($type !== 'success') {
        $email['headers'] = ['X-Swaapin-Local-Error: 1'];
    }
    return $email;
}, PHP_INT_MAX, 2);
