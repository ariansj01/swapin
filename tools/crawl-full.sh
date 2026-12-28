#!/usr/bin/env bash
#
# سواپین — کرال کامل آگهی‌های «داده‌ی مرجع قیمت» (دیوار + شیپور) + ایمپورت به دیتابیس سرور
#
# طرح (فقط تهران):
#   • ۳ دسته اصلی (دیجیتال/املاک/خودرو): هرکدام ۶۰ آگهی = ۳۰ دیوار + ۳۰ شیپور
#   • ۶ دسته دیگر                        : هرکدام ۲۰ آگهی = ۱۰ دیوار + ۱۰ شیپور
#   مجموع ≈ ۳۰۰ آگهی
#
# اجرا روی سرور (از ریشه‌ی پروژه):
#   bash tools/crawl-full.sh
#
# نکته‌ها:
#   • قیمت، مشخصات و تصاویر آگهی‌ها همه استخراج می‌شوند (‏--images فعال است).
#   • پروکسی تعیین نمی‌شود (حالت auto)؛ تعیین صریح proxy باعث خطای proxy_not_allowed می‌شود.
#   • کلید برچین از includes/barchin_secrets.php خوانده می‌شود (باید روی سرور موجود باشد).
#   • دیتابیس: پیش‌فرض swaapin_market (دیتابیس تخمین قیمت/هوش مصنوعی) — از .env خوانده می‌شود.
#
set -uo pipefail

cd "$(dirname "$0")/.." || { echo "ریشه‌ی پروژه پیدا نشد." >&2; exit 1; }

PHP_BIN="${PHP_BIN:-php}"
CITY="tehran"

MAIN_CATS="mobile-phones,cars,real-estate"
OTHER_CATS="electronics,home-kitchen,personal-items,leisure-hobbies,tools-equipment,jobs-services"

MAIN_PER_SOURCE=30    # هر منبع، برای هر دسته اصلی → ۳۰+۳۰ = ۶۰
OTHER_PER_SOURCE=10   # هر منبع، برای هر دسته دیگر → ۱۰+۱۰ = ۲۰

COMMON_OPTS="--city=${CITY} --images --retry=3 --retry-delay=90 --category-delay=30 --continue-on-error --run"

collect () {  # $1=actor  $2=source  $3=categories  $4=items
  echo
  echo "────────────────────────────────────────────────────────────"
  echo "▶ کرال ${2} | دسته‌ها: ${3} | هر دسته: ${4}"
  echo "────────────────────────────────────────────────────────────"
  "${PHP_BIN}" tools/market-collect.php \
    --actor="$1" --source="$2" --category="$3" --items="$4" ${COMMON_OPTS}
}

echo "════════════ مرحله ۱ از ۲: کرال آگهی‌ها ════════════"

# ۳ دسته اصلی — ۶۰ آگهی هرکدام (۳۰ دیوار + ۳۰ شیپور)
collect divar-scraper    divar    "${MAIN_CATS}"  "${MAIN_PER_SOURCE}"
collect sheypoor-scraper sheypoor "${MAIN_CATS}"  "${MAIN_PER_SOURCE}"

# ۶ دسته دیگر — ۲۰ آگهی هرکدام (۱۰ دیوار + ۱۰ شیپور)
collect divar-scraper    divar    "${OTHER_CATS}" "${OTHER_PER_SOURCE}"
collect sheypoor-scraper sheypoor "${OTHER_CATS}" "${OTHER_PER_SOURCE}"

echo
echo "════════════ مرحله ۲ از ۲: ایمپورت به دیتابیس سرور ════════════"
"${PHP_BIN}" tools/market-import.php --apply --source=divar
"${PHP_BIN}" tools/market-import.php --apply --source=sheypoor

echo
echo "✓ پایان. داده‌ها در جدول market_comps دیتابیس سرور درج/به‌روزرسانی شد."
