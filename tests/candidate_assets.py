"""Use candidate assets across viewports. Public documents still require a live response."""
from pathlib import Path
from time import sleep
from urllib.parse import unquote, urlsplit

from playwright.sync_api import Error

ROOT = Path("src").resolve()
STATIC = {".css", ".js", ".woff", ".woff2", ".ttf", ".svg", ".png", ".webp", ".jpg", ".jpeg", ".ico"}


def live_document(route, *, max_redirects=0):
    """Retry a transient transport failure once. Never accept a cached error or fallback HTML."""
    assert route.request.method == "GET" and route.request.is_navigation_request()
    assert urlsplit(route.request.url).netloc == "swaapin.ir"
    try:
        return route.fetch(timeout=15000, max_redirects=max_redirects)
    except Error as error:
        if not any(reason in str(error) for reason in ("ECONNREFUSED", "ECONNRESET", "ETIMEDOUT", "Timeout")):
            raise
        print("Public GET transport failure, one retry after 2 seconds")
        sleep(2)
        return route.fetch(timeout=12000, max_redirects=max_redirects)


def serve_candidate_asset(route):
    req = route.request
    url = urlsplit(req.url)
    if req.method != "GET":
        return route.abort()
    if url.netloc == "swaapin.ir" and url.path.startswith("/src/"):
        path = (ROOT / unquote(url.path[5:])).resolve()
        if path.is_relative_to(ROOT) and path.suffix.lower() in STATIC and path.is_file():
            return route.fulfill(path=path)
    # These tests cover controls, not user media. Keep production uploads off CI.
    if url.netloc == "swaapin.ir" and url.path.startswith("/uploads/") and req.resource_type == "image":
        return route.fulfill(content_type="image/svg+xml",
                             body='<svg xmlns="http://www.w3.org/2000/svg" width="300" height="200"><rect width="300" height="200" fill="#cad5e6"/></svg>')
    return route.continue_()
