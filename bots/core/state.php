<?php
/**
 * core/state.php — مدیریت وضعیت گفتگو (FSM سبک) هر کاربر در جدول bot_states.
 * state: نام گام فعلی، data: داده‌های موقت گام (JSON).
 */

if (!function_exists('bot_state_get')) {
    function bot_state_get(string $platform, int $chatId): array
    {
        $row = DB::fetch(
            'SELECT state, data FROM bot_states WHERE platform = ? AND chat_id = ? LIMIT 1',
            [$platform, $chatId]
        );
        $data = [];
        if ($row && !empty($row['data'])) {
            $decoded = json_decode((string) $row['data'], true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }
        return [
            'state' => $row['state'] ?? 'idle',
            'data'  => $data,
        ];
    }
}

if (!function_exists('bot_state_set')) {
    function bot_state_set(string $platform, int $chatId, string $state, array $data = []): void
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        DB::query(
            'INSERT INTO bot_states (platform, chat_id, state, data)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE state = VALUES(state), data = VALUES(data)',
            [$platform, $chatId, mb_substr($state, 0, 64), $json]
        );
    }
}

if (!function_exists('bot_state_patch')) {
    /** ادغام داده‌های جدید در data گام فعلی بدون تغییر state. */
    function bot_state_patch(string $platform, int $chatId, array $patch, ?string $state = null): array
    {
        $cur = bot_state_get($platform, $chatId);
        $data = array_merge($cur['data'], $patch);
        bot_state_set($platform, $chatId, $state ?? $cur['state'], $data);
        return $data;
    }
}

if (!function_exists('bot_state_clear')) {
    function bot_state_clear(string $platform, int $chatId): void
    {
        DB::query('DELETE FROM bot_states WHERE platform = ? AND chat_id = ?', [$platform, $chatId]);
    }
}
