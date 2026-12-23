<?php
/** Isolated contract checks; no Production database connection or writes. */
declare(strict_types=1);

session_start();
$_SESSION['user_id'] = 7;

function db_has_table(string $table): bool { return true; }
function check_recommendation(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}

class RecommendationTestStatement {
    public function rowCount(): int { return 1; }
}
class DB {
    public static array $sql = [];
    private static int $nextId = 100;
    public static function insert(string $table, array $row): int {
        if ($table !== 'recommendation_log') throw new RuntimeException('Unexpected table');
        return ++self::$nextId;
    }
    public static function query(string $sql, array $params = []): RecommendationTestStatement {
        self::$sql[] = $sql;
        return new RecommendationTestStatement();
    }
}

require_once __DIR__ . '/../includes/recommend.php';
require_once __DIR__ . '/../includes/learning.php';

$ids = [];
$logged = recommend_log_impressions(7, [
    ['id' => 42, 'recommend_score' => 2.5],
    ['id' => 43, 'recommend_score' => 1.5],
], 'dashboard', $ids);
check_recommendation($logged === 2 && count($ids) === 2 && $ids[42] !== $ids[43], 'render rows receive distinct IDs');

$event = static fn(string $type, int $user = 7, int $listing = 42, ?int $log = null): ?array =>
    behavior_normalize_event([
        'event_type' => $type,
        'object_type' => 'listing',
        'object_id' => $listing,
        'meta' => ['recommendation_log_id' => $log ?? $ids[$listing] ?? 0],
    ], $user, '', false);

$impression = $event('recommendation_impression');
$click = $event('recommendation_click');
check_recommendation($impression !== null && $click !== null, 'same-session observation accepted');
check_recommendation($impression['dedupe_key'] !== $click['dedupe_key']
    && $click['dedupe_key'] === $event('recommendation_click')['dedupe_key'], 'per-action dedupe is stable');
check_recommendation($event('recommendation_click', 8) === null, 'cross-user observation rejected');
check_recommendation($event('recommendation_click', 7, 43, $ids[42]) === null, 'cross-listing observation rejected');
check_recommendation($event('recommendation_click', 7, 42, 999) === null, 'unissued log ID rejected');
$_SESSION['recommendation_exposures'][$ids[42]]['at'] = time() - 3601;
check_recommendation($event('recommendation_click') === null, 'expired observation rejected');

learning_mark_recommendation_clicks();
$sql = end(DB::$sql);
check_recommendation(str_contains($sql, 'e.event_type = "recommendation_click"')
    && str_contains($sql, 'recommendation_log_id')
    && !str_contains($sql, 'click_listing'), 'learning requires exact recommendation click');
