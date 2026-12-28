#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."

mode=${1:-pre}
if [[ "$mode" == pre ]]; then
    node tools/pwa-cache-contract-test.js
    for file in sw.js sw-android.js sw-ios.js sw-core.js; do
        node --check "$file"
    done
    exit 0
fi
if [[ "$mode" != post ]]; then
    echo "Usage: $0 pre|post" >&2
    exit 2
fi

# Compare the bytes actually served to users with this checked-out release.
# This detects mixed HTML, worker and asset versions after a partial deploy.
temp_dir=$(mktemp -d)
trap 'rm -rf "$temp_dir"' EXIT
for path in sw.js sw-android.js sw-ios.js sw-core.js src/css/main.css src/js/app.js src/js/pwa/pwa-core.js \
    src/css/listing-view-{mobile,desktop-new}.css src/css/listing-{card,nearby}.css src/js/listing-{nearby,view-mobile}.js; do
    response="$temp_dir/response"
    headers="$temp_dir/headers"
    curl --fail --silent --show-error --max-time 25 -D "$headers" -o "$response" "https://swaapin.ir/$path"
    cmp -s "$path" "$response" || { echo "PWA asset differs from release: $path" >&2; exit 1; }
    if [[ "$path" == sw*.js ]]; then
        grep -Eiq '^cache-control:.*(no-cache|no-store)' "$headers" || { echo "Worker cache header missing: $path" >&2; exit 1; }
    else
        grep -Eiq '^cache-control:.*(no-cache|must-revalidate|max-age=0)' "$headers" || { echo "Asset revalidation header missing: $path" >&2; exit 1; }
    fi
done
echo 'PWA_ASSET_DEPLOY_PASS'
