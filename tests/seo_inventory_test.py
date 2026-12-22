"""Inventory safeguards, no external requests."""
import runpy

checks = runpy.run_path("tools/seo-inventory-check.py")
url = "https://swaapin.ir/iran/item"
xml = f'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>{url}</loc></url></urlset>'
empty = (f'<link rel="canonical" href="{url}"><meta name="robots" content="noindex, follow">'
         '<span class="badge badge-primary">۰ آگهی</span><div class="empty-state"></div>')


def reject(fn, *args):
    try:
        fn(*args)
    except ValueError:
        return
    raise AssertionError("Unsafe removal or invalid XML accepted")


parse = checks['locations']
assert parse(xml, 'categories') == {url}
reject(parse, xml.replace('swaapin.ir', 'example.com'), 'categories')
reject(parse, xml.replace('/iran/item', '/iran'), 'categories')
reject(parse, xml.replace(url, ''), 'categories')
check = checks['validate_removal']
check(url, empty)
for page in (empty.replace("۰", "۱"), empty.replace("noindex", "index"),
             empty.replace("empty-state", "active"), empty.replace(url, url+"/"), ""):
    reject(check, url, page)
print("PASS sitemap removal checks")
