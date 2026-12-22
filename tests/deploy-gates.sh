#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp"/{tools,includes,listings,ops/nginx,scripts,api,src/js}
cp --parents sitemap-*.php includes/{layout,seo,support}.php tests/error-report-local.php ops/systemd/swaapin-monitor-* listings/all.php ops/nginx/swaapin.ir.conf \
  tools/*.sh tools/monitor-health.py scripts/check-seo-analytics.sh api/monitor_client_error.php src/js/app.js "$tmp"
cd "$tmp"
seo() { APP_DIR="$PWD" bash tools/seo-static-deploy-gate.sh; }
monitor() { bash tools/monitoring-deploy-gate.sh pre; }
reject() {
    cp "$2" saved
    sed -i "$3" "$2"
    if "$1" >result 2>&1; then echo "unexpected pass: $2 $3"; exit 1; fi
    mv saved "$2"
}
seo
monitor
reject seo sitemap-pages.php '2ihttp_response_code(410);'
reject seo sitemap-index.php '/sitemap-pages.xml/d'
reject seo sitemap-staging.php '2i// sitemap-pages.php'
reject seo ops/nginx/swaapin.ir.conf '/rewrite .*sitemap-pages.php/d'
reject seo sitemap-pages.php '/swaapin_sitemap_url/d'
reject monitor includes/support.php 's/^    notify_admins_in_app($/    notify_admins(/'
reject monitor tools/monitor-health.py '1iimport smtplib'
reject monitor src/js/app.js '/SWAAPIN_ERROR_MONITOR_V3/d'
reject monitor src/js/app.js '/monitor_client_error.php/d'
reject monitor includes/layout.php '/src\/js\/app.js/d'
reject monitor api/monitor_client_error.php '/SWAAPIN_CLIENT_ERROR/d'
echo "PASS regression gates"

# Exercise the real post-deploy shell with isolated network and service doubles.
mkdir bin
cat >bin/curl <<'SH'
#!/usr/bin/env bash
case "$*" in
  *monitor_client_error.php*) echo "${HTTP_TEST:-405}" ;;
  *app.js*) cp src/js/app.js "${!#}"; if [[ -n ${STALE:-} ]]; then echo stale >> "${!#}"; fi ;;
  *) echo '<script src="/src/js/app.js"></script>' ;;
esac
SH
printf '%s\n' '#!/bin/sh' 'exit "${SERVICE_FAILURE:-0}"' >bin/systemctl
printf '%s\n' '#!/bin/sh' 'exit "${DB_FAILURE:-0}"' >bin/python3
chmod +x bin/*
export PATH="$PWD/bin:$PATH"
post() { bash tools/monitoring-deploy-gate.sh post; }
post
for failure in HTTP_TEST=404 STALE=1 SERVICE_FAILURE=1 DB_FAILURE=1; do
    if env "$failure" bash tools/monitoring-deploy-gate.sh post >result 2>&1; then
        echo "accepted unhealthy post-deploy state: $failure"
        exit 1
    fi
done
echo "PASS isolated post-deploy failures"
