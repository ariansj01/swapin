#!/usr/bin/env bash
# Run from the live checkout under the existing deployment lock.
set -Eeuo pipefail

check_directory() {
    local dir=$1 mode=$2
    [[ -d "$dir" && ! -L "$dir" && "$(stat -c '%U:%G:%a' "$dir")" = "www-data:www-data:$mode" ]] ||
        { echo "Invalid directory metadata: $dir" >&2; return 1; }
    sudo -n -u www-data test -x "$dir"
    sudo -n -u www-data test -w "$dir"
}

check_file() {
    local path=$1
    sudo -n -u www-data test ! -L "$path"
    sudo -n -u www-data test -f "$path"
    sudo -n -u www-data test -r "$path"
    [[ "$(sudo -n -u www-data stat -c '%U:%G:%a' "$path")" = 'www-data:www-data:600' ]] ||
        { echo "Invalid file metadata: $path" >&2; return 1; }
}

[[ -d storage && ! -L storage && -x storage ]]
# Only a genuinely absent directory can take the existing first-install path.
if [[ -e storage/auth || -L storage/auth ]]; then
    check_directory storage/auth 700
    check_file storage/auth/remember.key
fi
if [[ -e storage/page_cache || -L storage/page_cache ]]; then
    check_directory storage/page_cache 755
    if [[ -e storage/page_cache/.release || -L storage/page_cache/.release ]]; then
        check_file storage/page_cache/.release
    fi
fi
echo 'Storage metadata preflight passed'
