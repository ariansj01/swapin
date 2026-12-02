# Debug Session: telegram-bot-down

- sessionId: telegram-bot-down
- PROJECT_ROOT: c:\xampp\htdocs\swaapin
- Server: root@srv4721455669 → /var/www/swapin
- DEBUG_EVIDENCE_DIR: (شواهد از سرور توسط کاربر)
- وضعیت: در حال بررسی — فرضیه‌ی ریشه شناسایی شد، در انتظار تست قطعی

## Symptom
ربات تلگرام پاسخ نمی‌دهد. حالت اجرا: Long-Polling (`bots/poll.php --platform=telegram`) تحت systemd.

## Hypotheses
| # | فرضیه | شاهد | وضعیت |
|---|-------|------|-------|
| H1 | پروسه‌ی poll اجرا نمی‌شود | `systemctl`/`ps` | **REJECTED** — `active (running)`؛ PID 2736957 تلگرام + 2736955 بله |
| H2 | مسیر شبکه ناپایدار (متناوب) | journal + تست زنده | **تأیید متناوب** — الان سالم است |
| H2b | Worker نمی‌تواند long-poll را نگه دارد | تست ۳۰s | **REJECTED** — via Worker: 30.5s / 200 / ok |
| H3 | وبهوک مانده → 409 | `getWebhookInfo` | **REJECTED** — `url:""`، `pending_update_count:0` |
| H4 | Fatal در bootstrap | journal | **REJECTED** — Fatal ثبت نشده |
| H5 | دسترسی `bots/storage/` | `ls -la` | **REJECTED** — مالک `www-data`، offset قابل‌نوشتن |
| H6 | پروسه‌ی سرویس wedged (زنده ولی آپدیت نمی‌خواند) | `ps`/`ss` + تست زنده | **INCONCLUSIVE** |
| H7 | خطای هندلر/DB در لاگ مسیر واقعی | `/var/www/swapin/storage/logs/*` | **INCONCLUSIVE** |
| H8 | مسیر لاگ اشتباه خوانده می‌شد | `STORAGE_DIR` | **CONFIRMED** — `bots/storage` ≠ `storage/` ریشه |

## Key Evidence
- `getMe` → `200 OK` (از طریق Worker) ⇒ توکن و مسیرِ **درخواست‌های کوتاه** سالم است.
- `getWebhookInfo` → خالی، هیچ وبهوکی ثبت نیست.
- اجرای دستی `poll.php --once` → بدون خطا ⇒ **ولی** در حالت `--once` مقدار timeout برابر **۱ ثانیه** است.
- سرویس واقعی (تک‌پلتفرم، بدون once) از **timeout=30 (long-poll)** استفاده می‌کند → همان جایی که خطاها رخ می‌دهد:
```
16:04:45  Operation timed out after 45001 ms with 0 bytes received
18:03:38  HTTP 520        (خطای Cloudflare)
18:05:56  Operation timed out after 45002 ms with 0 bytes received
18:24:03  Recv failure: Connection reset by peer
```
- پیکربندی: `telegram_api_base = https://swaapin-telegram.ariansayadi1221.workers.dev/tg`
- `mode => 'webhook'` در secrets، اما `bot_mode()` در هیچ‌کجا استفاده نشده ⇒ **کانفیگ مرده/بی‌اثر** است.

## Root-Cause Status
- فرضیه‌ی «Worker در long-poll شکست می‌خورد» **رد شد**: تست ۳۰ ثانیه‌ای از طریق Worker موفق بود (`30.5s / 200 / ok`).
- یعنی مسیر شبکه در لحظه‌ی تست **سالم** است و خطاهای journal (Dec 01) **متناوب/گذرا** بوده‌اند.
- متغیر بودن نتیجه + نبود لاگ (به‌خاطر مسیر اشتباه) ⇒ باید دو فرضیه‌ی باقی‌مانده بررسی شود: wedged بودن پروسه (H6) و خطاهای هندلر/DB در لاگ مسیر واقعی (H7).

## نکته‌ی مهم درباره‌ی لاگ‌ها
`STORAGE_DIR = /var/www/swapin/storage` (ریشه‌ی سایت)، نه `bots/storage`.
⇒ لاگ‌های واقعی ربات اینجا هستند: `/var/www/swapin/storage/logs/bot.log` و `bot-error.log`
⇒ اگر `debug` در secrets تنظیم نشده و سایت production باشد، `bot_debug()` false می‌شود و **هیچ فایلی نوشته نمی‌شود**.

## Decisive Test — مرحله‌ی بعد (روی سرور)
```bash
P=/var/www/swapin

# 1) لاگ‌های واقعی (مسیر درست)
ls -la "$P/storage/logs/" 2>/dev/null
tail -n 100 "$P/storage/logs/bot.log" 2>/dev/null
tail -n 100 "$P/storage/logs/bot-error.log" 2>/dev/null

# 2) فلگ debug
grep -in "debug" "$P/bots/secrets.php"

# 3) پروسه‌ی فعلی + اتصال شبکه‌اش
pgrep -af 'poll.php'
ss -tnp 2>/dev/null | grep php

# 4) تست سرتاسری: ترمینال را روی ژورنال باز بگذارید، از تلگرام به @swaapin_bot پیام دهید
sudo journalctl -f -u swaapin-bot-telegram.service
```

# 5) تست صحیح اتصال مستقیم (توجه: با کوتیشن، نه بک‌تیک)
sudo -u www-data BOT_TELEGRAM_API_BASE='https://api.telegram.org' php -r 'require "/var/www/swapin/bots/bootstrap.php"; $m=bot_messenger("telegram"); $r=$m->getMe(); echo "status=".$r["status"]." ok=".var_export($r["ok"],true)." err=".$r["error"]."\n";'

## Fix Candidates (بر اساس نتیجه‌ی تست)
- اگر **direct** سالم بود → می‌توان `telegram_api_base` را به `https://api.telegram.org` تغییر داد (حذف Worker).
- اگر خطای هندلر/DB در لاگ بود → همان را رفع کنیم.
- اگر پروسه wedged بود → ری‌استارت سرویس + علت wedged.

## Progress Log
- [init] فرضیه‌ها ثبت شد.
- [1] H1/H3/H4/H5 رد شد؛ H2 تأیید شد.
- [2] H2b (شکست long-poll در Worker) **رد شد** — تست ۳۰s موفق بود.
- [3] H8 تأیید شد (مسیر لاگ اشتباه). در انتظار لاگ‌های واقعی + تست زنده‌ی پیام + وضعیت پروسه.
