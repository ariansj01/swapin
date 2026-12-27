#!/usr/bin/env python3
"""Compare SEO signals returned to a browser and a Googlebot User-Agent.

This detects response branching by User-Agent; it does not impersonate a
verified Googlebot IP or replace Search Console crawl evidence.
"""

import argparse
import re
from html.parser import HTMLParser
from urllib.parse import urljoin, urlsplit
from urllib.request import Request, urlopen
from xml.etree import ElementTree

BROWSER_UA = "Mozilla/5.0 (compatible; SwaapinSEOGuard/1.0)"
BOT_UA = "Googlebot/2.1 (+http://www.google.com/bot.html)"


class SEOParser(HTMLParser):
    def __init__(self):
        super().__init__()
        self.canonical = ""
        self.robots = ""

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "link" and "canonical" in attrs.get("rel", "").lower().split():
            self.canonical = attrs.get("href", "")
        if tag == "meta" and attrs.get("name", "").lower() == "robots":
            self.robots = attrs.get("content", "")


def get(url, agent):
    request = Request(url, headers={"User-Agent": agent})
    with urlopen(request, timeout=20) as response:
        body = response.read(2_000_000)
        parser = SEOParser()
        parser.feed(body.decode("utf-8", errors="replace"))
        return (response.status, response.url,
                parser.canonical.strip(), parser.robots.strip().lower(),
                response.headers.get("X-Robots-Tag", "").strip().lower())


def sitemap_sample(base, name):
    request = Request(urljoin(base, name), headers={"User-Agent": BROWSER_UA})
    with urlopen(request, timeout=20) as response:
        root = ElementTree.fromstring(response.read(2_000_000))
    locations = [node.text for node in root.iter() if node.tag.endswith("}loc") or node.tag == "loc"]
    for location in locations:
        if location and urlsplit(location).netloc == urlsplit(base).netloc:
            return location
    raise ValueError(f"{name} contains no same-host URL")


def check(base, paths):
    failures = []
    for path in paths:
        url = urljoin(base, path)
        browser = get(url, BROWSER_UA)
        bot = get(url, BOT_UA)
        if browser != bot:
            # Only public SEO signals are printed; response bodies are never logged.
            failures.append(f"{path}: browser={browser} bot={bot}")
        elif browser[0] != 200 or not browser[2]:
            failures.append(f"{path}: missing HTTP 200 or canonical")
    return failures


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--base", default="https://swaapin.ir/")
    parser.add_argument("--paths", nargs="*")
    args = parser.parse_args()
    base = args.base.rstrip("/") + "/"
    paths = args.paths
    if paths is None:
        paths = ["/", "/iran", "/blog/",
                 sitemap_sample(base, "sitemap-categories.xml"),
                 sitemap_sample(base, "sitemap-ads.xml")]
    failures = check(base, paths)
    if failures:
        print("\n".join(failures))
        raise SystemExit(1)
    print(f"SEO_BOT_PARITY_PASS={len(paths)}")


if __name__ == "__main__":
    main()
