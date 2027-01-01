#!/usr/bin/env bash
set -Eeuo pipefail
gate="$(pwd)/tools/storage-preflight.sh"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
cd "$tmp"
# Simulate only the account mapping. Modes, links and existence are real.
sudo() { [[ "$1 $2 $3" = "-n -u www-data" ]] || return 2; shift 3; "$@"; }
stat() { printf '%s:%s\n' "${TEST_OWNER:-www-data:www-data}" "$(command stat -c '%a' "$3")"; }
export -f sudo stat
reject() { if bash "$gate" 2>/dev/null; then echo 'Storage guard accepted unsafe metadata'; exit 1; fi; }
mkdir storage
bash "$gate"
mkdir -m 700 storage/auth
mkdir -m 755 storage/page_cache
reject
touch storage/auth/remember.key storage/page_cache/.release
chmod 600 storage/auth/remember.key storage/page_cache/.release
bash "$gate"
export TEST_OWNER=deploy:www-data
reject
unset TEST_OWNER
chmod 644 storage/auth/remember.key
reject
chmod 600 storage/auth/remember.key
chmod 777 storage/page_cache
reject
chmod 755 storage/page_cache
mv storage/auth/remember.key storage/auth/fixture
ln -s fixture storage/auth/remember.key
reject
echo 'PASS: wrong owner, missing key, unsafe modes and symlink rejected'
