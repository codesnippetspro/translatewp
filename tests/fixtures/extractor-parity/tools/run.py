import json,sys
from pathlib import Path
from playwright.sync_api import sync_playwright
fx=Path(sys.argv[1])
with sync_playwright() as p:
    b=p.chromium.launch(headless=True,executable_path='/Users/im/Library/Caches/ms-playwright/chromium-1234/chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing')
    page=b.new_page(); errs=[]; page.on('pageerror',lambda e: errs.append(str(e)))
    page.set_content('<html><body></body></html>')
    page.add_script_tag(path='/tmp/parity/parity-harness.js')
    for html in sorted(fx.glob('*.html')):
        items=page.evaluate('(h)=>window.extractFixture(h)', html.read_text())
        out=[{k:i.get(k) for k in ('groupId','markerPayload','contextKey','contextKind')} | {'hash':(i.get('cache') or {}).get('hash')} for i in items]
        (fx/(html.stem+'.browser.json')).write_text(json.dumps(out,ensure_ascii=False,indent=1))
        print(html.name,len(items))
    print(errs)
    b.close()
