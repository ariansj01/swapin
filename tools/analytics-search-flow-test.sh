#!/usr/bin/env bash
# HTTP acceptance on the disposable schema-only QA database. Never Production.
set -Eeuo pipefail
umask 077

test "$SWAPIN_DB_HOST" = '127.0.0.1;port=3307'
test "$SWAPIN_DB_NAME" = 'swapin_release_qa'
test "$SWAPIN_ENV" = 'testing'
test -s /tmp/swaapin-analytics-qa3/edit-fixture.tsv
! ss -lnt | grep -q '127.0.0.1:8089 '

php tools/analytics-listing-edit-qa-fixture.php prepare-search
IFS=$'\t' read -r edited_listing category user sid csrf neighborhood < /tmp/swaapin-analytics-qa3/edit-fixture.tsv
IFS=$'\t' read -r sid csrf < /tmp/swaapin-analytics-qa3/search-session.tsv
IFS=$'\t' read -r guest_anon guest_event < /tmp/swaapin-analytics-qa3/guest-identity.tsv
listing=$(cat /tmp/swaapin-analytics-qa3/search-fixture-id)
php -S 127.0.0.1:8089 -t . tools/analytics-qa-router.php > /tmp/swaapin-analytics-qa3/search-http.log 2>&1 &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null || true' EXIT
for _ in $(seq 1 30); do
  if curl --silent -o /dev/null "http://127.0.0.1:8089/iran?q=Search%20QA"; then break; fi
  sleep 1
done

search_url='http://127.0.0.1:8089/iran?q=Search%20QA'
status=$(curl --silent --show-error --output /tmp/swaapin-analytics-qa3/search-page.html \
  --cookie "PHPSESSID=$sid; swapin_anon=$guest_anon" --user-agent 'Mozilla/5.0 (Swaapin QA)' \
  --header 'Referer: https://www.google.com/search?q=private' \
  --write-out '%{http_code}' "$search_url")
test "$status" = 200
grep -q "data-listing-id=\"$listing\"" /tmp/swaapin-analytics-qa3/search-page.html
echo 'PASS isolated search response contains the real synthetic listing card'
python3 - <<'PY'
import json, re
from pathlib import Path
base = Path('/tmp/swaapin-analytics-qa3')
html = (base / 'search-page.html').read_text()
match = re.search(r'<script type="application/json" id="swaapin-behavior-context">(.*?)</script>', html, re.S)
assert match, 'server search context missing'
ctx = json.loads(match.group(1))
assert re.fullmatch('[a-f0-9]{32}', ctx['search_request_id']) and ctx['search_recorded'] is True
(base / 'search-request-id').write_text(ctx['search_request_id'])
print('PASS server search recorded and shared an opaque request ID')
PY
request_id=$(cat /tmp/swaapin-analytics-qa3/search-request-id)

QA_LISTING="$listing" QA_CSRF="$csrf" QA_REQUEST_ID="$request_id" python3 - <<'PY' > /tmp/swaapin-analytics-qa3/search-events.json
import json, os
listing = int(os.environ['QA_LISTING'])
rid = os.environ['QA_REQUEST_ID']
meta = {'search_request_id': rid}
events = [
    {'event_type': 'search', 'meta': {**meta, 'result_count': 0}, 'keywords': 'private-phone'},
    {'event_type': 'search_result_impression', 'object_type': 'listing', 'object_id': listing, 'meta': meta},
    {'event_type': 'search_result_impression', 'object_type': 'listing', 'object_id': listing, 'meta': meta},
    {'event_type': 'search_result_click', 'object_type': 'listing', 'object_id': listing, 'meta': meta},
    {'event_type': 'search_result_click', 'object_type': 'listing', 'object_id': listing, 'meta': meta},
    {'event_type': 'offer_create', 'object_type': 'offer', 'object_id': 1, 'meta': meta},
]
json.dump({'_csrf': os.environ['QA_CSRF'], 'events': events}, __import__('sys').stdout)
PY

for attempt in 1 2; do
  curl --silent --show-error --output "/tmp/swaapin-analytics-qa3/search-response-$attempt.json" \
    --cookie "PHPSESSID=$sid; swapin_anon=$guest_anon" --user-agent 'Mozilla/5.0 (Swaapin QA)' \
    --header 'Content-Type: application/json' --request POST \
    --data-binary @/tmp/swaapin-analytics-qa3/search-events.json \
    'http://127.0.0.1:8089/api/track.php'
done

python3 - <<'PY'
import json
from pathlib import Path
base = Path('/tmp/swaapin-analytics-qa3')
first = json.loads((base / 'search-response-1.json').read_text())
second = json.loads((base / 'search-response-2.json').read_text())
assert first.get('ok') is True and first.get('tracked') == 2, 'first write count mismatch'
assert second.get('ok') is True and second.get('tracked') == 0, 'duplicate was counted as persisted'
print('PASS API counts only persisted observations and rejects a forged business event')
PY

zero_status=$(curl --silent --show-error --output /tmp/swaapin-analytics-qa3/search-zero-page.html \
  --cookie "PHPSESSID=$sid; swapin_anon=$guest_anon" --user-agent 'Mozilla/5.0 (Swaapin QA)' \
  --write-out '%{http_code}' 'http://127.0.0.1:8089/iran?q=zzzz-swaapin-no-results-qa')
test "$zero_status" = 200
python3 - <<'PY'
import json, re
from pathlib import Path
base = Path('/tmp/swaapin-analytics-qa3')
html = (base / 'search-zero-page.html').read_text()
match = re.search(r'<script type="application/json" id="swaapin-behavior-context">(.*?)</script>', html, re.S)
assert match
ctx = json.loads(match.group(1))
assert ctx['search_recorded'] is True
(base / 'search-zero-request-id').write_text(ctx['search_request_id'])
print('PASS isolated empty search response has a server-recorded request')
PY

php tools/analytics-listing-edit-qa-fixture.php assert-search
