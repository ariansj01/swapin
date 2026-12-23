#!/usr/bin/env bash
set -Eeuo pipefail

base=https://swaapin.ir/meta/base
expected_image=${EXPECTED_METABASE_IMAGE:-metabase/metabase:v0.64.13}

assert_code() {
    local expected=$1 method=$2 path=$3 code
    code=$(curl -sS -o /dev/null -w '%{http_code}' --max-time 15 -X "$method" "$base$path")
    [[ "$code" == "$expected" ]] || { printf 'FAIL %s %s status=%s\n' "$method" "$path" "$code" >&2; exit 1; }
}

[[ $(docker inspect --format '{{.Config.Image}}' swaapin-metabase-metabase-1) == "$expected_image" ]]
[[ $(curl -fsS --max-time 15 http://127.0.0.1:3000/api/health) == *'"ok"'* ]]
assert_code 200 GET /
assert_code 401 GET /api/dashboard/2
assert_code 401 GET /api/card/40
assert_code 401 GET /api/card/40/query/csv
assert_code 401 GET /api/user/current
assert_code 401 POST /api/card/40/query

headers=$(mktemp)
trap 'rm -f -- "$headers"' EXIT
curl -sS -D "$headers" -o /dev/null --max-time 15 "$base/"
grep -qi '^strict-transport-security:' "$headers"
grep -qi '^x-robots-tag:.*noindex' "$headers"
if grep -qi '^set-cookie:' "$headers"; then
    while IFS= read -r line; do
        [[ "$line" =~ [Ss]ecure ]] && [[ "$line" =~ [Hh]ttp[Oo]nly ]] && [[ "$line" =~ [Ss]ame[Ss]ite ]] || {
            echo 'FAIL cookie attributes' >&2; exit 1;
        }
    done < <(grep -i '^set-cookie:' "$headers")
fi

redirect=$(curl -sS -o /dev/null -w '%{redirect_url}' --max-time 15 https://swaapin.ir/meta/base)
[[ "$redirect" == "$base/" ]]
curl -fsS --max-time 15 https://swaapin.ir/robots.txt | grep -q 'Disallow: /meta/base/'
! curl -fsS --max-time 15 https://swaapin.ir/sitemap.xml | grep -q '/meta/base/'

while IFS= read -r address; do
    [[ "$address" =~ ^(127\.0\.0\.1|\[::ffff:127\.0\.0\.1\]|\[::1\]):(3000|3306|5432)$ ]] || {
        printf 'FAIL public database/Metabase listener: %s\n' "$address" >&2; exit 1;
    }
done < <(ss -lntH | awk '$4 ~ /:(3000|3306|5432)$/ {print $4}')

echo 'METABASE_SECURITY_ACCEPTANCE=PASS'
