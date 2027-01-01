<?php
/** Whole tomans only. Derive precision from the existing signed column, never round. */
function listing_credit_digits(string $sqlType): int
{
    if (!preg_match('/^decimal\((\d+),(\d+)\)$/iD', $sqlType, $m)) {
        return 0;
    }
    return max(0, min(15, (int)$m[1] - (int)$m[2]));
}

function listing_offer_credit(array $input, int $digits): ?int
{
    $direction = $input['credit_direction'] ?? 'none';
    $raw = $input['credit_amount'] ?? '';
    if (!is_string($raw)) return null;
    if ($direction === 'none') return ($raw === '' || $raw === '0') ? 0 : null;
    if (!in_array($direction, ['pay', 'receive'], true) || !$digits) return null;
    $raw = strtr($raw, array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY),
        str_split('01234567890123456789')));
    if (!preg_match('/^[ \x{00a0}]*([0-9]+|[0-9]{1,3}([,٬])[0-9]{3}(?:\2[0-9]{3})*)[ \x{00a0}]*(?:تومان)?[ \x{00a0}]*$/uD', $raw, $m)) return null;
    $amount = ltrim(str_replace([',', '٬'], '', $m[1]), '0');
    if ($amount === '' || strlen($amount) > $digits) return null;
    return $direction === 'pay' ? (int)$amount : -(int)$amount;
}

function listing_offer_fields(array $input, int $digits): ?array
{
    $type = $input['offer_type'] ?? 'message';
    if ($type === 'message') return ['message', null, 0];
    $item = $input['offer_listing_id'] ?? '';
    if ($type !== 'item' || !is_string($item) || !preg_match('/^[1-9][0-9]*$/D', $item)
        || (string)(int)$item !== $item) return null;
    $amount = listing_offer_credit($input, $digits);
    return $amount === null ? null : ['item', (int)$item, $amount];
}
