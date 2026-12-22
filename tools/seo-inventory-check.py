"""Compare generated inventory with production before swapping the release."""
from concurrent.futures import ThreadPoolExecutor
import re
import subprocess
import sys
import xml.etree.ElementTree as ET
from pathlib import Path
from urllib.parse import unquote

BASE = "https://swaapin.ir"
ROOT = Path(__file__).resolve().parents[1]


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
    if not urls or len(set(urls)) != len(urls):
        raise ValueError("Empty or duplicate sitemap inventory")
    for url in urls:
        if not url.startswith(BASE+"/") or any(c in url for c in "?#\\\r\n") or ".." in url:
            raise ValueError("Invalid sitemap location")
        if url[len(BASE):].count("/") != (2 if kind == "categories" else 1):
            raise ValueError("Invalid inventory path")
    return set(urls)


def validate_removal(url, html):
    robots = re.search(r'<meta\b[^>]*name=["\x27]robots["\x27][^>]*>', html, re.I)
    canonical = re.search(r'<link\b[^>]*rel=["\x27]canonical["\x27][^>]*href=["\x27]([^"\x27]+)', html, re.I)
    if not (canonical and unquote(canonical[1]) == unquote(url) and robots and "noindex" in robots[0].lower()
            and 'class="empty-state"' in html
            and re.search(r'class="badge badge-primary">[۰0] آگهی</span>', html)):
        raise ValueError(f"Refusing to remove a page without confirmed empty inventory: {url}")


def check_empty(url):
    validate_removal(url, fetch(url))


def main(out):
    for kind in ("categories", "locations"):
        current = locations(fetch(f"{BASE}/sitemap-{kind}.xml"), kind)
        xml = subprocess.check_output(["php", "-r",
            f"define('SWAAPIN_PREVIEW',true); require 'sitemap-{kind}.php';"],
            cwd=ROOT, timeout=120).decode("utf8")
        candidate = locations(xml, kind)
        removed = current - candidate
        with ThreadPoolExecutor(max_workers=2) as pool:
            for _ in pool.map(check_empty, sorted(removed)):
                pass
        print(f"{kind}: {len(current)} live, {len(candidate)} candidate, {len(removed)} verified empty")
        (out / f"{kind}.xml").write_text(xml, encoding="utf8")


if __name__ == "__main__":
    main(Path(sys.argv[1]))
