#!/usr/bin/env bash
# HTTP acceptance on a disposable schema-only QA DB. Never run on Production.
set -Eeuo pipefail
umask 077
test "$SWAPIN_DB_HOST" = '127.0.0.1;port=3307'
test "$SWAPIN_DB_NAME" = 'swapin_release_qa'
test "$SWAPIN_ENV" = 'testing'
test ! -e /tmp/swaapin-analytics-qa3/save-fixture.tsv
! ss -lnt | grep -q '127.0.0.1:8089 '

php tools/analytics-save-flow-fixture.php prepare
IFS=$'\t' read -r listing user sid csrf token < /tmp/swaapin-analytics-qa3/save-fixture.tsv
php -S 127.0.0.1:8089 -t . > /tmp/swaapin-analytics-qa3/save-http.log 2>&1 &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null || true' EXIT
for _ in $(seq 1 30); do
  if curl -s -o /dev/null 'http://127.0.0.1:8089/api/v1/index.php/health'; then break; fi
  sleep 1
done

legacy_url='http://127.0.0.1:8089/api/save_listing.php'
mobile_url="http://127.0.0.1:8089/api/v1/index.php/listings/$listing/save"
web_url="http://127.0.0.1:8089/listings/view.php?id=$listing"
legacy=$(curl -fsS --cookie "PHPSESSID=$sid" --data-urlencode "_csrf=$csrf" --data-urlencode "listing_id=$listing" "$legacy_url")
test "$(printf '%s' "$legacy" | python3 -c 'import json,sys; print(json.load(sys.stdin)["saved"])')" = True
echo 'PASS legacy API persists save'

mobile_unsave=$(curl -fsS --header "Authorization: Bearer $token" --request POST "$mobile_url")
test "$(printf '%s' "$mobile_unsave" | python3 -c 'import json,sys; print(json.load(sys.stdin)["saved"])')" = False
mobile_save=$(curl -fsS --header "Authorization: Bearer $token" --request POST "$mobile_url")
test "$(printf '%s' "$mobile_save" | python3 -c 'import json,sys; print(json.load(sys.stdin)["saved"])')" = True
echo 'PASS mobile API persists unsave and save'

curl -fsS -o /dev/null --cookie "PHPSESSID=$sid" --data-urlencode "_csrf=$csrf" --data-urlencode 'action=save_listing' "$web_url"
curl -fsS -o /dev/null --cookie "PHPSESSID=$sid" --data-urlencode "_csrf=$csrf" --data-urlencode 'action=save_listing' "$web_url"
echo 'PASS web form persists unsave and save'

for _ in 1 2; do
  curl -fsS -o /tmp/swaapin-analytics-qa3/forged-save.json --cookie "PHPSESSID=$sid" \
    --header 'Content-Type: application/json' --request POST \
    --data-binary "{\"_csrf\":\"$csrf\",\"events\":[{\"event_type\":\"save_listing\",\"object_type\":\"listing\",\"object_id\":$listing}]}" \
    'http://127.0.0.1:8089/api/track.php'
done
python3 - <<'PY'
import json
response=json.load(open('/tmp/swaapin-analytics-qa3/forged-save.json'))
assert response.get('ok') is True and response.get('tracked') == 0
print('PASS browser beacon cannot forge saved-listing transition')
PY

php tools/analytics-save-flow-fixture.php assert
