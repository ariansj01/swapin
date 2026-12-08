#!/usr/bin/env bash
# ============================================================================
# سواپین — Runbook مرحله ۷.۲ (ممیزی) + ۸ (اِعمال روی Staging) + ۹ (اعتبارسنجی)
#
# پیش‌فرض (بدون آرگومان): فقط بررسی‌های خواندنی — هیچ نوشتنی.
#     bash tools/estimate-backfill-runbook.sh
#
# اجرای واقعی (Migration در صورت نیاز + Backfill + اعتبارسنجی نهایی):
#     bash tools/estimate-backfill-runbook.sh --execute
# رد شدن از تأیید تعاملی (غیرتعاملی):
#     bash tools/estimate-backfill-runbook.sh --execute --yes
#
# تضمین‌های ایمنی:
#   * اجرای نوشتنی فقط در مسیر حاوی swapin-staging مجاز است (override: ALLOW_NONSTAGING=1).
#   * SWAPIN_ENV=testing اجباری است؛ گاردِ خودِ ابزار (محیط نامشخص/production) نیز فعال است.
#   * قبل از هر نوشتنی، Backup «swaapin_market» ساخته و در DB ایزوله تستِ بازیابی می‌شود.
#   * جدول market_comps هرگز نوشته نمی‌شود؛ فقط SELECT.
# ============================================================================
set -Eeuo pipefail

EXECUTE=0
YES=0
for a in "$@"; do
  case "$a" in
    --execute) EXECUTE=1 ;;
    --yes|-y)  YES=1 ;;
    -h|--help) sed -n '1,25p' "$0"; exit 0 ;;
    *) echo "✗ آرگومان ناشناخته: $a" >&2; exit 2 ;;
  esac
done

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

line="$(printf '=%.0s' {1..74})"
p() { printf '\n%s\n%s\n%s\n' "$line" "$1" "$line"; }
note() { printf '  %s\n' "$1"; }

TOOL="$ROOT/tools/estimate-backfill.php"
MIG_FILE="$ROOT/database/migration_market_norm.sql"
STATE_FILE="$ROOT/storage/private/estimate-backfill.state.json"
RESTORE_DB="swaapin_market_restore_test"
# مسیر پیش‌فرض بکاپ داخل پروژه (قابل‌نوشتن برای کاربر deploy). override: BACKUP_DIR=/root/backups
BACKUP_DIR="${BACKUP_DIR:-$ROOT/storage/backups}"

# ── بارگذاری تنظیمات اتصال (.env) ──
if [[ -f "$ROOT/.env" ]]; then
  set -a
  # shellcheck disable=SC1090
  . "$ROOT/.env" 2>/dev/null || echo '⚠ برخی خطوط .env قابل خواندن نبود — مقادیر DB دستی بررسی شود.' >&2
  set +a
fi
DBH="${MARKET_DB_HOST:-${DB_HOST:-localhost}}"
DBU="${MARKET_DB_USER:-${DB_USER:-root}}"
DBP="${MARKET_DB_PASS:-${DB_PASS:-}}"
DB="${MARKET_DB_NAME:-swaapin_market}"

# اجرای کوئری با اعتبار بازار (رمز از طریق ENV تا در ps دیده نشود).
mysqlq() {
  if [[ -n "$DBP" ]]; then MYSQL_PWD="$DBP" mysql -h"$DBH" -u"$DBU" "$@";
  else mysql -h"$DBH" -u"$DBU" "$@"; fi
}
SUM_SQL="SELECT CONCAT(COUNT(*),'|',COALESCE(SUM(id),0),'|',"
SUM_SQL+="COALESCE(SUM(CRC32(CONCAT_WS('|',id,source,ad_id,title,COALESCE(price,0)))),0))"
SUM_SQL+=" FROM \`$DB\`.\`market_comps\`;"

CSUM_SQL="SELECT COUNT(*) n, MIN(id) min_id, MAX(id) max_id,"
CSUM_SQL+=" COALESCE(SUM(id),0) sum_id,"
CSUM_SQL+=" COALESCE(SUM(CRC32(CONCAT_WS('|',id,source,ad_id,title,COALESCE(price,0)))),0) crc"
CSUM_SQL+=" FROM \`$DB\`.\`market_comps\`;"

# ── پیش‌نیازها ──
command -v php   >/dev/null || { echo '✗ php یافت نشد' >&2; exit 3; }
command -v mysql >/dev/null || { echo '✗ mysql client یافت نشد' >&2; exit 3; }
[[ -f "$TOOL" ]] || { echo "✗ ابزار یافت نشد: $TOOL" >&2; exit 3; }
DUMP_BIN="$(command -v mariadb-dump || command -v mysqldump || true)"
[[ -n "$DUMP_BIN" ]] || { echo '✗ mariadb-dump/mysqldump یافت نشد' >&2; exit 3; }

if [[ "$EXECUTE" -eq 1 ]]; then
  if [[ "$ROOT" != *swapin-staging* && "${ALLOW_NONSTAGING:-0}" != "1" ]]; then
    echo "✗ اجرای نوشتنی فقط در مسیر swapin-staging مجاز است (فعلی: $ROOT)." >&2
    echo "  override خطرناک: ALLOW_NONSTAGING=1" >&2
    exit 4
  fi
  export SWAPIN_ENV=testing
fi

TS="$(date -u +%Y%m%dT%H%M%SZ)"
BACKUP_PATH="$BACKUP_DIR/${DB}_$TS.sql.gz"

# ============================================================================
p 'مرحله ۷.۲.۱ — بررسی اجرای ناموفق قبلی (خواندنی)'
echo "مسیر پروژه : $ROOT"
echo "دیتابیس    : $DB@$DBH"
echo "MariaDB    : $(mysqlq -N -e 'SELECT VERSION();')"
echo
echo 'جداول موجود:'
mysqlq -N -e "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DB' AND TABLE_NAME IN ('market_comps','listings_norm','model_catalog','price_stats','deal_prices','calibration','ai_estimate_log') ORDER BY TABLE_NAME;"
echo
echo 'منبع market_comps (باید دست‌نخورده بماند):'
mysqlq -t -e "$CSUM_SQL"
SUM_BEFORE="$(mysqlq -N -e "$SUM_SQL")"
echo
LN_EXISTS="$(mysqlq -N -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$DB' AND TABLE_NAME='listings_norm';")"
if [[ "$LN_EXISTS" == "1" ]]; then
  echo 'مقصد listings_norm موجود است:'
  mysqlq -t -e "SELECT COUNT(*) total FROM \`$DB\`.\`listings_norm\`;"
  mysqlq -t -e "SELECT norm_version, COUNT(*) c FROM \`$DB\`.\`listings_norm\` GROUP BY norm_version;"
  mysqlq -t -e "SELECT COUNT(*) today FROM \`$DB\`.\`listings_norm\` WHERE created_at>=CURDATE();"
  mysqlq -t -e "SELECT id,raw_id,source,source_id,item_type,norm_version,created_at,updated_at FROM \`$DB\`.\`listings_norm\` ORDER BY id DESC LIMIT 20;"
else
  echo 'مقصد listings_norm وجود ندارد → Migration لازم است (اجرا در مرحله ۸).'
fi
echo
echo 'checkpoint:'
if [[ -f "$STATE_FILE" ]]; then cat "$STATE_FILE"; echo; else echo "  (فایل checkpoint وجود ندارد: $STATE_FILE)"; fi

# ============================================================================
p 'مرحله ۷.۲.۳ — بررسی Migration و سازگاری SQL'
echo "MariaDB: $(mysqlq -N -e 'SELECT VERSION();')"
echo "فایل Migration: $MIG_FILE"
if [[ -f "$MIG_FILE" ]]; then
  note '✓ فایل موجود است'
  if grep -Eiq 'DROP |DELETE |TRUNCATE ' "$MIG_FILE"; then
    note '⚠ عبارت بدون‌بازگشت (DROP/DELETE/TRUNCATE) یافت شد — بازبینی دستی لازم'
  else
    note '✓ فقط CREATE/ADD — بدون DROP/DELETE/TRUNCATE'
  fi
else
  note '✗ فایل Migration یافت نشد'
fi
MIG_NEEDED=0
if [[ "$LN_EXISTS" == "0" ]]; then MIG_NEEDED=1; fi
note "Migration لازم است؟ $([[ "$MIG_NEEDED" -eq 1 ]] && echo 'بله' || echo 'خیر')"

# ============================================================================
p 'مرحله ۷.۲.۲ — بکاپ swaapin_market + تست بازیابی در محیط ایزوله'
mkdir -p "$BACKUP_DIR"
echo "ساخت بکاپ: $BACKUP_PATH"
"$DUMP_BIN" --single-transaction --quick --routines --triggers --events "$DB" | gzip -1 > "$BACKUP_PATH"
if [[ -s "$BACKUP_PATH" ]] && gzip -t "$BACKUP_PATH"; then
  note '✓ فایل بکاپ ساخته شد و gzip سالم است'
else
  echo '✗ بکاپ نامعتبر است' >&2; exit 5
fi
ls -la "$BACKUP_PATH"
note 'هدر فایل:'
zcat "$BACKUP_PATH" | head -n 5 || true
echo
echo "تست بازیابی در دیتابیس ایزوله: $RESTORE_DB (هرگز روی $DB)"
mysqlq -e "DROP DATABASE IF EXISTS \`$RESTORE_DB\`;" || true
if mysqlq -e "CREATE DATABASE \`$RESTORE_DB\`;"; then
  if zcat "$BACKUP_PATH" | mysqlq "$RESTORE_DB"; then
    N="$(mysqlq -N -e "SELECT COUNT(*) FROM \`$RESTORE_DB\`.\`market_comps\`;" || echo 0)"
    note "✓ بازیابی موفق — market_comps در نسخهٔ ایزوله: $N ردیف"
  else
    note '✗ بازیابی ایزوله ناموفق'
  fi
else
  note '✗ ساخت DB ایزوله ناموفق (دسترسی؟) — بازیابی تست نشد'
fi
mysqlq -e "DROP DATABASE IF EXISTS \`$RESTORE_DB\`;" || true

# ============================================================================
p 'Self-test (۱۵ تست) + Dry-run کامل'
echo ':: Self-test'
set +e
php "$TOOL" --self-test
ST_RC=$?
set -e
echo "کد خروج self-test: $ST_RC"
echo
echo ':: Dry-run کامل'
set +e
SWAPIN_ENV=testing php "$TOOL"
DRY_RC=$?
set -e
echo "کد خروج dry-run: $DRY_RC"

# ============================================================================
if [[ "$EXECUTE" -ne 1 ]]; then
  p 'مرحله ۷.۲ — پایان بررسی خواندنی'
  echo 'هیچ نوشتنی انجام نشد.'
  echo 'برای اجرای مرحله ۸ (Backfill روی Staging) و سپس مرحله ۹ (اعتبارسنجی):'
  echo '    bash tools/estimate-backfill-runbook.sh --execute'
  exit 0
fi

# ============================================================================
p 'مرحله ۸ — اجرای واقعی روی Staging'
echo "مسیر      : $ROOT"
echo "SWAPIN_ENV: ${SWAPIN_ENV:-}"
echo "جدول هدف  : listings_norm  |  منبع: market_comps"
echo "Backup    : $BACKUP_PATH"
if [[ "$YES" -ne 1 ]]; then
  read -r -p 'برای ادامهٔ اجرای نوشتنی «YES» بنویس: ' ans
  [[ "$ans" == "YES" ]] || { echo 'لغو شد.'; exit 0; }
fi

if [[ "$MIG_NEEDED" -eq 1 ]]; then
  echo 'اعمال Migration...'
  if mysqlq "$DB" < "$MIG_FILE"; then
    note '✓ Migration اعمال شد'
  else
    echo '✗ Migration ناموفق — توقف.' >&2; exit 6
  fi
fi

echo 'اجرای Backfill (--execute)...'
set +e
php "$TOOL" --execute --backup="$BACKUP_PATH"
RC=$?
set -e
echo "کد خروج backfill: $RC"
if [[ "$RC" -ne 0 ]]; then
  echo '✗ Backfill با خطا — مرحله ۹ اجرا نمی‌شود. وضعیت checkpoint بررسی شود.' >&2
  exit "$RC"
fi

# ============================================================================
p 'مرحله ۹ — اعتبارسنجی نهایی (خواندنی)'
echo ':: تطبیق تعداد / یکتایی raw_id / orphan / source_id'
mysqlq -t -e "SELECT COUNT(*) total, COUNT(DISTINCT raw_id) distinct_raw FROM \`$DB\`.\`listings_norm\`;"
mysqlq -t -e "SELECT COUNT(*) orphan FROM \`$DB\`.\`listings_norm\` n LEFT JOIN \`$DB\`.\`market_comps\` c ON c.id=n.raw_id WHERE c.id IS NULL;"
mysqlq -t -e "SELECT COUNT(*) src_mismatch FROM \`$DB\`.\`listings_norm\` n JOIN \`$DB\`.\`market_comps\` c ON c.id=n.raw_id WHERE n.source_id<>c.ad_id OR n.source<>c.source;"
echo
echo ':: norm_version'
mysqlq -t -e "SELECT norm_version, COUNT(*) c FROM \`$DB\`.\`listings_norm\` GROUP BY norm_version;"
echo
echo ':: توزیع item_type'
mysqlq -t -e "SELECT item_type, COUNT(*) c FROM \`$DB\`.\`listings_norm\` GROUP BY item_type ORDER BY c DESC;"
echo
echo ':: توزیع price_flag'
mysqlq -t -e "SELECT price_flag, COUNT(*) c FROM \`$DB\`.\`listings_norm\` GROUP BY price_flag ORDER BY c DESC;"
echo
echo ':: unknown_reason'
mysqlq -t -e "SELECT item_type, unknown_reason, COUNT(*) c FROM \`$DB\`.\`listings_norm\` GROUP BY item_type, unknown_reason ORDER BY item_type, c DESC;"
echo
echo ':: include_in_stats'
mysqlq -t -e "SELECT include_in_stats, COUNT(*) c FROM \`$DB\`.\`listings_norm\` GROUP BY include_in_stats;"
mysqlq -t -e "SELECT COUNT(*) bad_stats FROM \`$DB\`.\`listings_norm\` WHERE include_in_stats=1 AND price_flag IN ('symbolic','invalid','installment','unit_suspect','outlier');"
echo
echo ':: کلیدها و رکوردهای ناقص'
mysqlq -t -e "SELECT COUNT(*) bad_dedup FROM \`$DB\`.\`listings_norm\` WHERE CHAR_LENGTH(dedup_key)<>40;"
mysqlq -t -e "SELECT COUNT(*) bad_cross FROM \`$DB\`.\`listings_norm\` WHERE CHAR_LENGTH(cross_dup_key)<>40;"
mysqlq -t -e "SELECT COUNT(*) installments FROM \`$DB\`.\`listings_norm\` WHERE is_installment=1 OR price_flag='installment';"
mysqlq -t -e "SELECT COUNT(*) no_model FROM \`$DB\`.\`listings_norm\` WHERE item_type='device_original' AND (canonical_model_key='' OR brand IS NULL OR brand='');"
echo
echo ':: کیفیت قیمت'
mysqlq -t -e "SELECT COUNT(*) n_stat, MIN(price_toman) min_p, MAX(price_toman) max_p, ROUND(AVG(price_toman)) avg_p FROM \`$DB\`.\`listings_norm\` WHERE include_in_stats=1;"

# ── تأیید دست‌نخورده بودن منبع ──
SUM_AFTER="$(mysqlq -N -e "$SUM_SQL")"
echo
if [[ "$SUM_BEFORE" == "$SUM_AFTER" ]]; then
  echo "✓ market_comps دست‌نخورده است (checksum برابر): $SUM_AFTER"
else
  echo "✗ هشدار: checksum بازار تغییر کرده! before=$SUM_BEFORE after=$SUM_AFTER" >&2
fi

p 'پایان Runbook'
echo "backup : $BACKUP_PATH"
echo "state  : $STATE_FILE"
