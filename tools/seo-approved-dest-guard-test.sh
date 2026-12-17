#!/usr/bin/env bash
# Fast policy regression: the production guard must fail closed for bad robots.
set -euo pipefail
guard="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/seo-production-check.sh"
source <(sed -n '/^check_approved_destination() {/,/^}/p' "$guard")

FAILURES=0
pass() { :; }
fail() { FAILURES=$((FAILURES+1)); }
status_code() { printf 200; }
canonical_of() { printf '%s' "$1"; }
robots_meta_of() { printf '%s' "$MOCK_ROBOTS"; }
approved_destination_count() { printf '%s' "$MOCK_COUNT"; }
url=https://swaapin.ir/iran/shoes

MOCK_COUNT=4 MOCK_ROBOTS='<meta name="robots" content="noindex, follow">'
check_approved_destination "$url" shoes
test "$FAILURES" -eq 1
echo 'PASS positive inventory with erroneous noindex fails guard'

FAILURES=0 MOCK_COUNT=0 MOCK_ROBOTS='<meta name="robots" content="noindex, follow">'
check_approved_destination "$url" shoes
test "$FAILURES" -eq 0
echo 'PASS zero inventory with noindex passes guard'

FAILURES=0 MOCK_COUNT=0 MOCK_ROBOTS='<meta name="robots" content="index, follow">'
check_approved_destination "$url" shoes
test "$FAILURES" -eq 1
echo 'PASS zero inventory with erroneous index fails guard'

FAILURES=0 MOCK_COUNT=4 MOCK_ROBOTS='<meta name="robots" content="index, follow">'
check_approved_destination "$url" shoes
test "$FAILURES" -eq 0
echo 'PASS positive inventory with index passes guard'
