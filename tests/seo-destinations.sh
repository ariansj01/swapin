#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
sed -n '/^declare -A empty_destinations/,/^}/p' tools/seo-production-check.sh > "$tmp/check.sh"
source "$tmp/check.sh"
status_code() { echo 200; }
canonical_of() { echo "$1"; }
curl() { echo "$fixture"; }
pass() { result=pass; }
fail() { result=fail; }
check() {
    local expected=$1 fixture=$2 result=unset
    check_indexable_self_canonical 'https://swaapin.ir/iran/shoes'
    [[ $result == "$expected" ]] || { echo "unexpected $result"; exit 1; }
}
empty='<div class="empty-state"></div><span class="badge badge-primary">۰ آگهی</span>'
positive='<span class="badge badge-primary">۴ آگهی</span>'
robots='<meta name="robots" content="noindex, follow">'
check pass "$empty$robots"
check fail "$empty"
check pass "$positive"'<meta name="robots" content="index, follow">'
check fail "$positive$robots"
check fail "$robots"
check fail "$empty$positive"
echo "PASS localized destination checks"
