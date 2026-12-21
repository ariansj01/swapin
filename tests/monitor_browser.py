"""Run from repository root with Playwright and local Chrome. All requests intercepted."""
from pathlib import Path
from playwright.sync_api import sync_playwright

script = Path("src/js/app.js").read_text(encoding="utf8")
script = script[script.index("/* SWAAPIN_ERROR_MONITOR_V3"):]
with sync_playwright() as pw:
    browser = pw.chromium.launch(channel="chrome", headless=True)
    page = browser.new_page(service_workers="block")
    page.route("**/*", lambda route: route.fulfill(status=200, content_type="text/html", body="<html></html>")
               if route.request.is_navigation_request() else route.fulfill(status=404 if "client-error" in route.request.url else 503, body=""))
    page.goto("https://test.invalid/listings/view/private?secret")
    page.evaluate("() => {window.events=[]; navigator.sendBeacon=(_,b)=>{b.text().then(x=>events.push(JSON.parse(x)));return true}}")
    page.add_script_tag(content=script)
    page.evaluate("""() => {
        setTimeout(() => { throw Error('private'); }, 0);
        Promise.reject(Error('private'));
        const s = document.createElement('script');
        s.src='/src/js/app.js?secret'; document.head.append(s);
        const c = document.createElement('link');
        c.href='/src/css/main.css?secret'; c.rel='stylesheet'; document.head.append(c);
        fetch('/api/ai_chat.php?secret');
        fetch('/api/ai_chat.php?client-error');
        const bad = new XMLHttpRequest();
        bad.open('GET','/api/save_listing.php?client-error'); bad.send();
        const x = new XMLHttpRequest();
        x.open('GET','/api/save_listing.php?secret'); x.send();
    }""")
    page.wait_for_function("events.length >= 8", timeout=8000)
    events = page.evaluate("events")
    assert all(e["route"] == "/listings/view" for e in events)
    assert "client-error" not in str(events) and "private" not in str(events) and "secret" not in str(events)
    assert {e["code"] for e in events} == {"JS_RUNTIME_ERROR", "JS_PROMISE_REJECTION",
            "RESOURCE_LOAD_FAILED", "API_HTTP_503", "XHR_HTTP_503", "API_HTTP_404", "XHR_HTTP_404"}, events
    assert {(e["kind"], e["file"]) for e in events if e["code"] == "RESOURCE_LOAD_FAILED"} == {
        ("js", "/src/js/app.js"), ("css", "/src/css/main.css")}
    print("PASS", len(events), "isolated browser reports")
    browser.close()
