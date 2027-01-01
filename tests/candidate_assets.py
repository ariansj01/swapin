"""Use candidate assets across viewports. Public documents still require a live response."""
from pathlib import Path
from urllib.parse import unquote, urlsplit

ROOT = Path("src").resolve()
STATIC = {".css", ".js", ".woff", ".woff2", ".ttf", ".svg", ".png", ".webp", ".jpg", ".jpeg", ".ico"}


def serve_candidate_asset(route):
    req = route.request
    url = urlsplit(req.url)
    if req.method != "GET":
        return route.abort()
    if url.netloc == "swaapin.ir" and url.path.startswith("/src/"):
        path = (ROOT / unquote(url.path[5:])).resolve()
        if path.is_relative_to(ROOT) and path.suffix.lower() in STATIC and path.is_file():
            return route.fulfill(path=path)
    return route.continue_()
