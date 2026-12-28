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
check(url, empty, 0)
reject(check, url, empty, 1)
reject(check, url, empty, None)
for page in (empty.replace("noindex", "index"), empty.replace(url, url+"/"), ""):
    reject(check, url, page, 0)
print("PASS sitemap removal checks")

for kind, path in [('brands', '/iran/mobile/apple'), ('brands', '/iran/car/brand/model'), ('shops', '/shop/demo')]:
    target = checks['BASE'] + path
    assert parse(xml.replace(url, target), kind) == {target}
    reject(parse, xml, kind)
    reject(parse, xml.replace(url, target + '/extra/extra'), kind)
    for count in (None, 1):
        reject(check, target, empty.replace(url, target), count)
    check(target, empty.replace(url, target), 0)
    blank = xml.replace(f'<url><loc>{url}</loc></url>', '')
    assert parse(blank, kind) == set()
    reject(parse, blank, 'categories')
