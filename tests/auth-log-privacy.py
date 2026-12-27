"""Keep OTP values and raw phone rows out of authentication debug logs."""
from pathlib import Path

source = Path('auth/login.php').read_text(encoding='utf-8')
for prohibited in ('code_entered', 'otp-verify-all-rows', "\u0024otpLogContext['code']"):
    assert prohibited not in source, f'Authentication log privacy regression: {prohibited}'
assert "swapin_debug_log('otp-verify-failed'" in source
assert "'phone' => sms_mask_phone($phoneIntl)" in source
print('PASS OTP log privacy')
