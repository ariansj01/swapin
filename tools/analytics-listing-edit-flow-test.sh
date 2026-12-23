#!/usr/bin/env bash
# HTTP acceptance on a disposable schema-only QA database bound to loopback.
set -Eeuo pipefail
umask 077

test "$SWAPIN_DB_HOST" = '127.0.0.1;port=3307'
test "$SWAPIN_DB_NAME" = 'swapin_release_qa'
test "$SWAPIN_ENV" = 'testing'
test ! -e /tmp/swaapin-analytics-qa3/edit-fixture.tsv
! ss -lnt | grep -q '127.0.0.1:8089 '

php tools/analytics-listing-edit-qa-fixture.php prepare
IFS=$'\t' read -r listing category user sid csrf neighborhood < /tmp/swaapin-analytics-qa3/edit-fixture.tsv
php -S 127.0.0.1:8089 -t . > /tmp/swaapin-analytics-qa3/http.log 2>&1 &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null || true' EXIT
for _ in $(seq 1 30); do
  if curl -sS -o /dev/null "http://127.0.0.1:8089/listings/edit.php?id=$listing"; then break; fi
  sleep 1
done

url="http://127.0.0.1:8089/listings/edit.php?id=$listing"
get_status=$(curl --silent --show-error --output /dev/null --cookie "PHPSESSID=$sid" --write-out '%{http_code}' "$url")
test "$get_status" = 200
echo 'PASS authenticated edit form loads'

invalid_status=$(curl --silent --show-error --output /dev/null --cookie "PHPSESSID=$sid" --write-out '%{http_code}' --request POST \
  --data-urlencode "_csrf=$csrf" --data-urlencode 'title=No' "$url")
test "$invalid_status" = 200
echo 'PASS invalid edit is rejected without redirect'

valid_status=$(curl --silent --show-error --output /tmp/swaapin-analytics-qa3/valid-edit.html --cookie "PHPSESSID=$sid" --write-out '%{http_code}' --request POST \
  --data-urlencode "_csrf=$csrf" \
  --data-urlencode 'title=Edited QA listing' \
  --data-urlencode "category_id=$category" \
  --data-urlencode "want_category_id=$category" \
  --data-urlencode 'description=This synthetic listing was edited in isolated QA only.' \
  --data-urlencode 'condition=good' \
  --data-urlencode 'want_in_return=Another synthetic item' \
  --data-urlencode 'want_type=item' \
  --data-urlencode 'deal_type=swap' \
  --data-urlencode 'listing_mode=swap' \
  --data-urlencode 'estimated_value=100000' \
  --data-urlencode 'city=تهران' \
  --data-urlencode 'latitude=35.6892' \
  --data-urlencode 'longitude=51.3890' \
  --data-urlencode "neighborhood=$neighborhood" "$url")
if [ "$valid_status" != 302 ]; then
  printf 'FAIL successful edit returned HTTP %s\n' "$valid_status"
  python3 - <<'PY'
import html
import re
text = open('/tmp/swaapin-analytics-qa3/valid-edit.html', encoding='utf-8').read()
for issue in re.findall(r'<div class="invalid-feedback"[^>]*>(.*?)</div>', text, re.S):
    print('VALIDATION=' + html.unescape(re.sub(r'<[^>]+>', '', issue)).strip())
PY
  exit 1
fi
echo 'PASS successful edit redirects'

php tools/analytics-listing-edit-qa-fixture.php assert
