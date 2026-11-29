import base64
from pathlib import Path
import tempfile
import unittest

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    sync_playwright = None


ROOT = Path(__file__).resolve().parents[1]
EXTENSION = ROOT / 'ops/wifi-display/browser-return'
PIXEL = base64.b64decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+p1V8AAAAASUVORK5CYII='
)


@unittest.skipUnless(sync_playwright, 'Playwright is unavailable')
class FrameReturnOverlayTest(unittest.TestCase):
    def test_external_page_and_image_return_to_dashboard(self):
        def route(request):
            url = request.request.url
            if url.endswith('/bird.png'):
                request.fulfill(status=200, content_type='image/png', body=PIXEL)
            else:
                request.fulfill(status=200, content_type='text/html',
                                headers={'Content-Security-Policy': "default-src 'none'; style-src 'none'"},
                                body='<html><body>Bird display test</body></html>')

        with tempfile.TemporaryDirectory() as profile, sync_playwright() as playwright:
            context = playwright.chromium.launch_persistent_context(
                profile, headless=True, executable_path='/usr/bin/chromium',
                args=['--no-sandbox', f'--disable-extensions-except={EXTENSION}',
                      f'--load-extension={EXTENSION}'],
            )
            context.route('**/*', route)
            page = context.new_page()
            try:
                for url in ('https://example.test/wiki', 'https://example.test/bird.png'):
                    page.goto(url)
                    button = page.locator('#avian-display-return')
                    button.wait_for(state='visible')
                    self.assertGreaterEqual(button.bounding_box()['height'], 48)
                    button.click()
                    page.wait_for_url('http://127.0.0.1/?performance=lite')
                    self.assertEqual(page.locator('#avian-display-return').count(), 0)
            finally:
                context.close()


if __name__ == '__main__':
    unittest.main()
