#!/usr/bin/env python3
"""Exercise browser flows against a disposable copy, using only synthetic data."""
import http.cookiejar
import os
import re
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

root = Path(__file__).resolve().parents[1]

def check(condition, message):
    if not condition:
        raise AssertionError(message)
    print('PASS:', message)

def token(body):
    return re.search(r'name="csrf" value="([a-f0-9]+)"', body).group(1)

with tempfile.TemporaryDirectory(prefix='bts-http-') as temp:
    copy = Path(temp) / 'app'
    shutil.copytree(root, copy, ignore=shutil.ignore_patterns('.git', 'storage', 'vendor'))
    (copy / 'storage').mkdir()
    subprocess.run(['php', 'bin/setup.php'], cwd=copy, input='demo-password-long-enough\n', text=True, check=True, capture_output=True)
    sock = socket.socket()
    sock.bind(('127.0.0.1', 0))
    port = sock.getsockname()[1]
    sock.close()
    server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', 'public', 'public/index.php'], cwd=copy, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    browser = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    base = f'http://127.0.0.1:{port}'
    def request(path, data=None):
        encoded = urllib.parse.urlencode(data).encode() if data is not None else None
        try:
            with browser.open(base + path, encoded, timeout=3) as response:
                return response.status, response.read().decode(), response.headers
        except urllib.error.HTTPError as error:
            return error.code, error.read().decode(), error.headers
    try:
        for _ in range(50):
            try:
                status, home, headers = request('/')
                break
            except urllib.error.URLError:
                time.sleep(.05)
        check(status == 200 and 'no-store' in headers['Cache-Control'] and "frame-ancestors 'none'" in headers['Content-Security-Policy'], 'security headers and customer page')
        status, _, _ = request('/', {'csrf': 'bad', 'secret': 'dummy', 'label': '', 'note': ''})
        check(status == 403, 'invalid CSRF token rejected')
        status, body, _ = request('/', {'csrf': token(home), 'secret': ' ', 'label': '', 'note': ''})
        check(status == 200 and 'Enter a credential' in body, 'server rejects empty credential')
        status, body, _ = request('/', {'csrf': token(body), 'secret': 'synthetic-http-secret', 'label': '<test>', 'note': 'sample note'})
        check(status == 200 and 'Safely sent.' in body and 'synthetic-http-secret' not in body, 'submission redirects to secret-free confirmation')
        status, body, _ = request('/dashboard')
        check('Employee sign in' in body, 'dashboard requires login')
        status, body, _ = request('/login', {'csrf': token(body), 'password': 'wrong'})
        check('Unable to sign in' in body, 'incorrect password rejected')
        status, body, _ = request('/login', {'csrf': token(body), 'password': 'demo-password-long-enough'})
        check('Credential inbox' in body and '&lt;test&gt;' in body and 'synthetic-http-secret' not in body, 'login and escaped metadata-only inbox')
        item_id = re.search(r'name="id" value="([a-f0-9]{32})"', body).group(1)
        status, confirm, _ = request('/confirm', {'csrf': token(body), 'id': item_id})
        check('Ready to reveal?' in confirm and 'synthetic-http-secret' not in confirm, 'explicit confirmation does not reveal')
        status, revealed, headers = request('/reveal', {'csrf': token(confirm), 'id': item_id})
        check('synthetic-http-secret' in revealed and 'no-store' in headers['Cache-Control'], 'one-time reveal with no-store')
        status, body, _ = request('/reveal', {'csrf': token(revealed), 'id': item_id})
        check('Credential unavailable' in body and 'synthetic-http-secret' not in body, 'repeated reveal denied')
        status, body, _ = request('/logout', {'csrf': token(body)})
        check('Employee sign in' in body, 'logout completes')
        # One failed attempt was recorded above; four more exhaust the shared limit.
        for _ in range(4):
            status, body, _ = request('/login', {'csrf': token(body), 'password': 'wrong'})
        status, body, _ = request('/login', {'csrf': token(body), 'password': 'demo-password-long-enough'})
        check('Too many attempts' in body and 'Credential inbox' not in body, 'shared login throttle blocks even correct password after failures')
    finally:
        server.terminate()
        server.wait(timeout=5)
