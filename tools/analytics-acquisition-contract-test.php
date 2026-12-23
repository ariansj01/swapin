<?php
/** Pure first-touch attribution contract; no database or network access. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/acquisition.php';

$passed = 0;
function verify(bool $condition, string $label): void {
    global $passed;
    if (!$condition) {
        fwrite(STDERR, "FAIL $label\n");
        exit(1);
    }
    $passed++;
}

$session = [];
swaapin_capture_acquisition($session, [
    'utm_source' => 'Instagram', 'utm_medium' => 'Paid',
    'utm_campaign' => 'Winter_26', 'private_phone' => 'secret',
], 'https://www.google.com/search?q=private', 'swaapin.ir');
verify(($session['acquisition_source'] ?? '') === 'instagram'
    && ($session['acquisition_medium'] ?? '') === 'paid'
    && ($session['acquisition_campaign'] ?? '') === 'winter_26', 'UTM has precedence');
verify(!str_contains(json_encode($session), 'private'), 'no free text or URL stored');
swaapin_capture_acquisition($session, ['utm_source' => 'later'], '', 'swaapin.ir');
verify($session['acquisition_source'] === 'instagram', 'later campaign cannot overwrite first touch');

$session = [];
swaapin_capture_acquisition($session, [], 'https://www.google.com/search?q=private', 'swaapin.ir');
verify(($session['acquisition_source'] ?? '') === 'google'
    && ($session['acquisition_medium'] ?? '') === 'organic', 'observed search referrer');
verify(!str_contains(json_encode($session), 'private'), 'search query not stored');

$session = [];
swaapin_capture_acquisition($session, [], 'https://partner.example/path?email=private', 'swaapin.ir');
verify(($session['acquisition_source'] ?? '') === 'referral'
    && !str_contains(json_encode($session), 'partner.example'), 'external host reduced to referral');

$session = [];
swaapin_capture_acquisition($session, [], 'https://www.swaapin.ir/iran', 'swaapin.ir');
verify(!isset($session['acquisition_source']), 'internal referrer is unattributed');

$session = [];
swaapin_capture_acquisition($session, [], '', 'swaapin.ir');
verify(!isset($session['acquisition_source']), 'no referrer is not inferred direct');
swaapin_capture_acquisition($session, ['utm_source' => 'later'], '', 'swaapin.ir');
verify(!isset($session['acquisition_source']), 'unknown first touch stays unknown');

$session = [];
swaapin_capture_acquisition($session, ['utm_source' => 'not valid!'], '', 'swaapin.ir');
verify(!isset($session['acquisition_source']), 'invalid campaign label rejected');

$session = ['acquisition_source' => 'legacy_campaign'];
swaapin_capture_acquisition($session, ['utm_source' => 'new_campaign'], '', 'swaapin.ir');
verify($session['acquisition_source'] === 'legacy_campaign', 'existing sessions preserved');

verify(swaapin_acquisition_referrer('https://google.bad.com/search', 'swaapin.ir')['source'] === 'referral',
    'lookalike search host is not organic');
verify(swaapin_acquisition_referrer('javascript:alert(1)', 'swaapin.ir') === null,
    'non-HTTP referrer rejected');

echo "ACQUISITION_CONTRACT_PASS=$passed\n";
