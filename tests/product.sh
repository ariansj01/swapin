#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
export TMPDIR="$tmp"
for file in api/ai*.php api/estimate_public.php api/category_keywords.php includes/{ai,ai_delivery,config,v2,store_swap_offers}.php listings/create.php index.php; do
    php -l "$file" >/dev/null
done
php tests/expiry.php
php tests/ai-delivery.php
php tests/trade-acceptance.php
for case in catalog details location want_category_id images ok; do
    php tests/listing-submit.php "$case"
done
