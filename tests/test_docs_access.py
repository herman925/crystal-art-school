#!/usr/bin/env python3
"""Guide audience acceptance against the explicitly enabled, synthetic localhost HTTPS fixture."""
import http.cookiejar
import os
from pathlib import Path
import re
import ssl
import unittest
import urllib.error
import urllib.parse
import urllib.request

BASE = os.environ.get('CAS_DOCS_TEST_URL', '')
BUILD = Path(os.environ.get('CAS_DOCS_TEST_BUILD', '/scratch/app/docs-site/site/.vitepress/dist'))
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs): return None

def client():
    return urllib.request.build_opener(urllib.request.HTTPSHandler(context=ssl._create_unverified_context()),
        urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), NoRedirect())

def fetch(op, path, data=None):
    try:
        with op.open(urllib.request.Request(BASE + path, data=data), timeout=15) as r:
            return r.status, r.read(), r.headers
    except urllib.error.HTTPError as r:
        return r.code, r.read(), r.headers

def extract_csrf(body):
    match = re.search(rb'name="csrf_token"\s+value="([a-f0-9]+)"', body)
    if not match:
        raise AssertionError('Missing CSRF token in form')
    return match.group(1).decode('ascii')

def login(name):
    op = client()
    _, body, _ = fetch(op, '/login.php')
    csrf = extract_csrf(body)
    data = urllib.parse.urlencode({'username':name, 'password':f'Local-{name.title()}-Guide-2026', 'next':'/', 'csrf_token': csrf}).encode()
    status, _, _ = fetch(op, '/login.php', data)
    if status != 302: raise AssertionError('Synthetic guide login failed')
    return op

def logout(op):
    status, body, _ = fetch(op, '/logout.php')
    if status != 200:
        raise AssertionError(f'Expected GET /logout.php confirmation form, got {status}')
    csrf = extract_csrf(body)
    data = urllib.parse.urlencode({'csrf_token': csrf}).encode()
    return fetch(op, '/logout.php', data)

class GuideAccess(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        if BASE != 'https://localhost:18443':
            raise unittest.SkipTest('enable only the dedicated localhost synthetic guide fixture')
        cls.admin_asset = '/' + next((BUILD/'admin/assets').glob('admin_handover.md.*.js')).relative_to(BUILD/'admin').as_posix()
        cls.reader_asset = '/' + next((BUILD/'crystal/assets').glob('courses.md.*.js')).relative_to(BUILD/'crystal').as_posix()

    def test_signed_out_pages_and_assets_require_login(self):
        for path in ['/', '/courses', '/admin/handover', self.admin_asset, self.reader_asset]:
            with self.subTest(path=path):
                status, _, h = fetch(client(), path)
                self.assertEqual(status, 302)
                self.assertTrue(h.get('Location','').startswith('/login.php?next='))

    def test_crystal_cannot_fetch_admin_pages_or_chunks(self):
        op = login('crystal')
        for path in ['/admin/', '/admin/handover', '/admin/payments-and-access.html']:
            self.assertEqual(fetch(op, path)[0], 403)
        status, body, _ = fetch(op, self.admin_asset)
        self.assertEqual(status, 404)
        self.assertNotIn(b'CAS_AUDIT_EXPECTED_ADMINS', body)
        self.assertNotIn(b'Account handover', body)
        status, body, _ = fetch(op, '/?audience=admin')
        self.assertEqual(status, 200)
        self.assertNotIn(b'/admin/handover', body)

    def test_herman_has_admin_and_reader_content(self):
        op = login('herman')
        for path in ['/courses', '/admin/handover', self.admin_asset]:
            self.assertEqual(fetch(op, path)[0], 200)
        self.assertIn(b'Account handover', fetch(op, '/admin/handover')[1])

    def test_shared_messages_do_not_name_the_developer(self):
        status, body, _ = fetch(client(), '/login.php')
        self.assertEqual(status, 200)
        self.assertNotIn(b'Herman', body)
        status, body, _ = fetch(login('crystal'), '/admin/handover')
        self.assertEqual(status, 403)
        self.assertIn(b'site administrator', body)
        self.assertNotIn(b'Herman', body)

    def test_administrator_screenshot_is_not_in_the_reader_edition(self):
        path = '/guide-screenshots/admin-orders-navigation.png'
        source = BUILD / 'admin' / path.lstrip('/')
        self.assertTrue(source.is_file())
        self.assertFalse((BUILD / 'crystal' / path.lstrip('/')).exists())
        self.assertEqual(fetch(client(), path)[0], 302)
        status, body, _ = fetch(login('crystal'), path)
        self.assertEqual(status, 404)
        self.assertFalse(body.startswith(b'\x89PNG'))
        status, body, _ = fetch(login('herman'), path)
        self.assertEqual(status, 200)
        self.assertEqual(body, source.read_bytes())

    def test_all_resources_are_account_checked_and_not_stored(self):
        op = login('crystal')
        for path in ['/courses', self.reader_asset]:
            status, _, headers = fetch(op, path)
            self.assertEqual(status, 200)
            self.assertIn('no-store', headers.get('Cache-Control',''))
            self.assertIn('Cookie', headers.get('Vary',''))

    def test_logout_revokes_pages_and_assets_and_switching_reader(self):
        op = login('herman')
        self.assertEqual(fetch(op, '/admin/handover')[0], 200)
        # GET /logout.php must not destroy the session (CSRF protection).
        self.assertEqual(fetch(op, '/logout.php')[0], 200)
        self.assertEqual(fetch(op, '/admin/handover')[0], 200)
        # POST /logout.php without CSRF must be refused.
        self.assertEqual(fetch(op, '/logout.php', urllib.parse.urlencode({'csrf_token': 'bad'}).encode())[0], 403)
        self.assertEqual(fetch(op, '/admin/handover')[0], 200)
        status, _, _ = logout(op)
        self.assertEqual(status, 302)
        self.assertEqual(fetch(op, '/admin/handover')[0], 302)
        self.assertEqual(fetch(op, self.admin_asset)[0], 302)
        _, login_body, _ = fetch(op, '/login.php')
        csrf = extract_csrf(login_body)
        data = urllib.parse.urlencode({'username':'crystal','password':'Local-Crystal-Guide-2026','next':'/','csrf_token':csrf}).encode()
        self.assertEqual(fetch(op, '/login.php', data)[0], 302)
        self.assertEqual(fetch(op, '/admin/handover')[0], 403)
        self.assertEqual(fetch(op, self.admin_asset)[0], 404)

    def test_path_escape_never_reaches_other_edition_or_server_files(self):
        op = login('crystal')
        for path in ['/%2e%2e/admin/admin/handover.html','/_private/admin/admin/handover.html','/../users.php','/auth.php','/gate.php?edition=admin','/admin%2fhandover']:
            with self.subTest(path=path):
                status, body, _ = fetch(op, path)
                self.assertIn(status, [403,404])
                self.assertNotIn(b'CAS_AUDIT_EXPECTED_ADMINS', body)
                self.assertNotIn(b'Account handover', body)
                self.assertNotIn(b'<?php', body)

    def test_wrong_account_password_and_external_next_are_refused(self):
        op = client()
        _, body, _ = fetch(op, '/login.php')
        csrf = extract_csrf(body)
        wrong = urllib.parse.urlencode({'username':'herman','password':'Local-Crystal-Guide-2026','next':'/admin/','csrf_token':csrf}).encode()
        self.assertEqual(fetch(op, '/login.php', wrong)[0], 401)
        self.assertEqual(fetch(op, '/admin/')[0], 302)
        correct = urllib.parse.urlencode({'username':'crystal','password':'Local-Crystal-Guide-2026','next':'//example.test','csrf_token':csrf}).encode()
        status, _, headers = fetch(op, '/login.php', correct)
        self.assertEqual(status, 302)
        self.assertEqual(headers.get('Location'), '/')

    def test_reader_build_and_search_exclude_operator_content(self):
        self.assertFalse((BUILD/'crystal/admin').exists())
        for path in (BUILD/'crystal').rglob('*'):
            if path.is_file() and path.suffix in ['.html','.js','.json','.map','.txt']:
                text = path.read_text(errors='replace')
                self.assertNotIn('CAS_AUDIT_EXPECTED_ADMINS', text, str(path))
                self.assertNotIn('Administrator operating notes', text, str(path))
                self.assertNotIn('/admin/handover', text, str(path))
                self.assertNotIn('Herman', text, str(path))

    def test_backend_screenshots_are_private_and_original_bytes(self):
        screenshot = BUILD / 'crystal/guide-screenshots/home-slide.png'
        self.assertTrue(screenshot.is_file())
        self.assertFalse((BUILD / 'crystal/guide-screenshots/manifest.json').exists())
        path = '/guide-screenshots/home-slide.png'
        self.assertEqual(fetch(client(), path)[0], 302)
        op = login('crystal')
        status, content, headers = fetch(op, path)
        self.assertEqual(status, 200)
        self.assertEqual(content, screenshot.read_bytes())
        self.assertIn('image/png', headers.get('Content-Type', ''))
        self.assertIn('no-store', headers.get('Cache-Control', ''))
        logout(op)
        self.assertEqual(fetch(op, path)[0], 302)

if __name__ == '__main__': unittest.main(verbosity=2)
