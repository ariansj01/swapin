"""Compare generated inventory with production before swapping the release."""
from concurrent.futures import ThreadPoolExecutor
import json
import os
import re
import subprocess
import sys
import xml.etree.ElementTree as ET
from pathlib import Path
from urllib.parse import unquote

BASE = "https://swaapin.ir"
ROOT = Path(__file__).resolve().parents[1]
LIVE_ROOT = Path(os.environ.get('SWAAPIN_LIVE_ROOT', '/var/www/swapin'))


def fetch(url):
    data = subprocess.check_output(["curl", "--max-time", "25", "-fsS",
                                    "-w", "\n%{http_code}", url])
    content, status = data.rsplit(b"\n", 1)
    if status != b"200":
        raise ValueError(f"Unexpected response for {url}")
    return content.decode("utf8")


def locations(xml, kind):
    ns = "{http://www.sitemaps.org/schemas/sitemap/0.9}"
    root = ET.fromstring(xml)
    if root.tag != ns+"urlset":
        raise ValueError("Invalid sitemap root")
    urls = [e.findtext(ns+"loc", "") for e in root.findall(ns+"url")]
    if (not urls and kind not in ("brands", "shops")) or len(set(urls)) != len(urls):
        raise ValueError("Empty or duplicate sitemap inventory")
    for url in urls:
        if not url.startswith(BASE+"/") or any(c in url for c in "?#\\\r\n") or ".." in url:
            raise ValueError("Invalid sitemap location")
        patterns = {"locations": r"/[^/]+", "categories": r"/[^/]+/[^/]+",
                    "brands": r"/iran/[^/]+/[^/]+(?:/[^/]+)?", "shops": r"/shop/[^/]+"}
        if not re.fullmatch(patterns[kind], unquote(url[len(BASE):])):
            raise ValueError("Invalid inventory path")
    return set(urls)


def live_real_inventory():
    # Read the current release's database inventory independently of the
    # candidate sitemap and of the rendered listing count in page HTML.
    php = ("define('SWAAPIN_PREVIEW', true); "
           "require 'includes/sitemap_lib.php'; swaapin_sitemap_boot(); "
           "require 'includes/seo_inventory.php'; "
           "echo json_encode(swaapin_inventory_list_paths(), JSON_THROW_ON_ERROR);")
    counts = json.loads(subprocess.check_output(['php', '-r', php], cwd=LIVE_ROOT, timeout=120))
    if not isinstance(counts, dict) or not counts:
        raise ValueError('Production real inventory is unavailable')
    return counts


def validate_removal(url, html, real_count):
    if real_count != 0:
        raise ValueError(f'Refusing to remove a page with positive or unknown real inventory: {url}')
    robots = re.search(r'<meta\b[^>]*name=["\x27]robots["\x27][^>]*>', html, re.I)
    canonical = re.search(r'<link\b[^>]*rel=["\x27]canonical["\x27][^>]*href=["\x27]([^"\x27]+)', html, re.I)
    if not (canonical and unquote(canonical[1]) == unquote(url)
            and robots and 'noindex' in robots[0].lower()):
        raise ValueError(f'Refusing to remove a page without self-canonical noindex: {url}')


def check_empty(url, counts):
    path = url[len(BASE):]
    validate_removal(url, fetch(url), counts.get(unquote(path)))


def main(out):
    counts = None
    for kind in ("categories", "locations", "brands", "shops"):
        current = locations(fetch(f"{BASE}/sitemap-{kind}.xml"), kind)
        xml = subprocess.check_output(["php", "-r",
            f"define('SWAAPIN_PREVIEW',true); require 'sitemap-{kind}.php';"],
            cwd=ROOT, timeout=120).decode("utf8")
        candidate = locations(xml, kind)
        removed = current - candidate
        if removed and counts is None:
            counts = live_real_inventory()
        with ThreadPoolExecutor(max_workers=2) as pool:
            for _ in pool.map(lambda url: check_empty(url, counts), sorted(removed)):
                pass
        print(f"{kind}: {len(current)} live, {len(candidate)} candidate, {len(removed)} verified empty")
        (out / f"{kind}.xml").write_text(xml, encoding="utf8")


if __name__ == "__main__":
    main(Path(sys.argv[1]))
