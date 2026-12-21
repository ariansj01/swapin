#!/usr/bin/env bash
set -Eeuo pipefail

APP="${APP_DIR:-/var/www/swapin}"
cd "$APP"

echo "===== SEO STATIC DEPLOY GATE ====="

php -l sitemap-index.php >/dev/null
php -l sitemap-locations.php >/dev/null
php -l sitemap-categories.php >/dev/null
php -l sitemap-brands.php >/dev/null
php -l sitemap-swap.php >/dev/null
php -l sitemap-ads.php >/dev/null
php -l sitemap-shops.php >/dev/null
php -l sitemap-pages.php >/dev/null
php -l sitemap-staging.php >/dev/null
php -l includes/seo.php >/dev/null
php -l listings/all.php >/dev/null

bash -n tools/seo-production-check.sh
bash -n scripts/check-seo-analytics.sh
bash -n tools/seo-critical-guard.sh

grep -q 'Legacy WordPress dated URLs -> current postname URLs' \
    ops/nginx/swaapin.ir.conf

if grep -qE "\['loc'.*/trades" sitemap-*.php; then
    echo "[FAIL] /trades must not exist in public sitemap"
    exit 1
fi

indexes=(sitemap-index.php sitemap-staging.php)
if [[ -f sitemap.xml ]]; then indexes+=(sitemap.xml); fi
if grep -Fq 'sitemap-pages.php' "${indexes[@]}"; then
    echo "[FAIL] Sitemap indexes must link to the public XML route"
    exit 1
fi

if ! grep -Eq "^\\s*[$]children\\[\\] = \\['/sitemap-pages\\.xml'," sitemap-index.php ||
   ! awk '/^[[:space:]]*location = \/sitemap-pages\.xml *\{/ {pages=1}
         pages && /^[[:space:]]*rewrite \^ \/sitemap-pages\.php last;/ {ok=1}
         /}/ {pages=0} END {exit !ok}' ops/nginx/swaapin.ir.conf ||
   grep -Eq 'http_response_code[[:space:]]*\([[:space:]]*410|410 Gone' sitemap-pages.php ||
   ! grep -Eq '^[[:space:]]*swaapin_sitemap_url\(' sitemap-pages.php ||
   ! grep -Fxq 'swaapin_sitemap_close();' sitemap-pages.php; then
    echo "[FAIL] Active page sitemap contract broken"
    exit 1
fi

FUNC_LINE="$(grep -n '^check_legacy_redirect()' tools/seo-production-check.sh | head -1 | cut -d: -f1)"
CALL_LINE="$(grep -n 'check_legacy_redirect "\$BASE/category/electronics"' tools/seo-production-check.sh | head -1 | cut -d: -f1)"

if [ -z "$FUNC_LINE" ] || [ -z "$CALL_LINE" ] || [ "$FUNC_LINE" -ge "$CALL_LINE" ]; then
    echo "[FAIL] SEO redirect helper is declared after first invocation"
    exit 1
fi

echo "[PASS] Static SEO deploy gate"
