<?php
/**
 * Admin event notifications — SMS alerts to admin-configured recipients.
 *
 * Settings live in storage/admin_notify_settings.json so the panel stays
 * zero-dependency and consistent with the existing JSON-based state files.
 */

function notify_admin_storage_dir(): string {
    $dir = defined('STORAGE_DIR') ? STORAGE_DIR : __DIR__ . '/../storage';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return rtrim($dir, '/\\');
}

function notify_admin_settings_file(): string {
    return notify_admin_storage_dir() . DIRECTORY_SEPARATOR . 'admin_notify_settings.json';
}

function notify_admin_state_file(): string {
    return notify_admin_storage_dir() . DIRECTORY_SEPARATOR . 'admin_notify_state.json';
}

/**
 * Event catalogue. Add a key here and it shows up in the admin panel.
 *
 * @return array<string,array{label:string,template:string}>
 */
function notify_admin_events(): array {
    return [
        'new_listing' => [
            'label'    => 'ثبت آگهی جدید',
            'template' => 'سواپین: آگهی جدید «{title}» در دسته {category} ثبت شد.',
        ],
        'new_user' => [
            'label'    => 'ثبت‌نام کاربر جدید',
            'template' => 'سواپین: کاربر جدید با شماره {phone} ثبت‌نام کرد.',
        ],
        'ai_error' => [
            'label'    => 'خطای هوش مصنوعی',
            'template' => 'سواپین: خطای هوش مصنوعی در «{feature}» رخ داد. لطفاً بررسی کنید.',
        ],
    ];
}

/** Minimum seconds between two SMS for repeatable events (0 = no throttle). */
function notify_admin_throttle_seconds(string $key): int {
    return match ($key) {
        'ai_error' => 1800,
        default    => 0,
    };
}

/** @return array<string,mixed> */
function notify_admin_default_settings(): array {
    $events = [];
    foreach (notify_admin_events() as $key => $def) {
        $events[$key] = ['enabled' => false, 'template' => $def['template']];
    }
    return [
        'enabled'    => true,
        'recipients' => [],
        'events'     => $events,
    ];
}

/** @return array<string,mixed> */
function notify_admin_settings(): array {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $defaults = notify_admin_default_settings();
    $stored   = [];
    $file     = notify_admin_settings_file();
    if (is_readable($file)) {
        $decoded = json_decode((string) file_get_contents($file), true);
        if (is_array($decoded)) {
            $stored = $decoded;
        }
    }

    $settings = array_merge($defaults, $stored);
    $storedEvents = isset($stored['events']) && is_array($stored['events']) ? $stored['events'] : [];
    $settings['events'] = [];
    foreach ($defaults['events'] as $key => $def) {
        $settings['events'][$key] = array_merge($def, isset($storedEvents[$key]) && is_array($storedEvents[$key]) ? $storedEvents[$key] : []);
    }
    if (!is_array($settings['recipients'])) {
        $settings['recipients'] = [];
    }

    $cache = $settings;
    return $cache;
}

function notify_admin_settings_save(array $settings): bool {
    $file = notify_admin_settings_file();
    $json = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    return $json !== false && file_put_contents($file, $json, LOCK_EX) !== false;
}

/** @return array<string,int> */
function notify_admin_state_load(): array {
    $file = notify_admin_state_file();
    if (!is_readable($file)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($file), true);
    return is_array($decoded) ? $decoded : [];
}

function notify_admin_mark_sent(string $key): void {
    $state = notify_admin_state_load();
    $state[$key] = time();
    file_put_contents(notify_admin_state_file(), json_encode($state), LOCK_EX);
}

function notify_admin_is_throttled(string $key): bool {
    $throttle = notify_admin_throttle_seconds($key);
    if ($throttle <= 0) {
        return false;
    }
    $state = notify_admin_state_load();
    $last  = (int) ($state[$key] ?? 0);
    return (time() - $last) < $throttle;
}

/** Fill {placeholders} from context and drop any that remain unknown. */
function notify_admin_render(string $template, array $context): string {
    $replacements = [];
    foreach ($context as $name => $value) {
        if (is_scalar($value) || $value === null) {
            $replacements['{' . $name . '}'] = trim((string) $value);
        }
    }
    $out = strtr($template, $replacements);
    $out = preg_replace('/\{[a-z0-9_]+\}/i', '', $out) ?? $out;
    $out = preg_replace('/\s{2,}/u', ' ', $out) ?? $out;
    return trim($out);
}

/**
 * Send an SMS alert for a registered event to all configured recipients.
 * Silently no-ops when disabled, unconfigured, or throttled.
 */
function notify_admin_event(string $key, array $context = []): bool {
    $settings = notify_admin_settings();
    if (empty($settings['enabled'])) {
        return false;
    }

    $event = $settings['events'][$key] ?? null;
    if (!is_array($event) || empty($event['enabled'])) {
        return false;
    }

    $recipients = [];
    foreach ((array) $settings['recipients'] as $phone) {
        $phone = trim((string) $phone);
        if ($phone !== '') {
            $recipients[$phone] = $phone;
        }
    }
    $recipients = array_values($recipients);
    if (!$recipients) {
        return false;
    }

    $template = trim((string) ($event['template'] ?? ''));
    if ($template === '') {
        $template = notify_admin_events()[$key]['template'] ?? '';
    }
    $message = notify_admin_render($template, $context);
    if ($message === '') {
        return false;
    }

    if (notify_admin_is_throttled($key)) {
        return false;
    }
    if (!function_exists('send_simple_sms')) {
        return false;
    }

    $ok = send_simple_sms($recipients, $message);
    if ($ok) {
        notify_admin_mark_sent($key);
    }
    return $ok;
}
