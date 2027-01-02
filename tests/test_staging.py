"""Verify the staging profile on loopback with isolated synthetic state."""

import http.client
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
from datetime import datetime, timedelta, timezone
from urllib.parse import urlencode, urlsplit


ROOT = Path(__file__).resolve().parents[1]
STAGING_HOST = "np.rbsnet.at"


class StagingTests(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory(prefix="noxpoll-staging-test-")
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        shutil.copytree(ROOT / "public", self.root / "public")
        shutil.copytree(ROOT / "src", self.root / "src")
        self.private = self.root / "var"
        self.private.mkdir()
        self.staging = self.private / "staging"
        self.sessions = self.staging / "sessions"
        self.polls = self.staging / "polls.json"
        self.default_data = self.private / "polls.json"
        self.default_data.write_text("[]\n")
        self.default_sessions = self.private / "default-sessions"
        self.default_sessions.mkdir()
        self.env = {**os.environ, "NOXPOLL_DATA_PATH": str(self.default_data)}
        self.marker = self.private / "environment"

    def configure_staging(self):
        self.marker.write_text("staging\n")
        self.sessions.mkdir(parents=True)
        self.polls.write_text("[]\n")

    def start_server(self, *, https=True):
        # Model PHP's hosting-provided HTTPS variable without trusting client headers.
        prepend = self.root / "server-context.php"
        prepend.write_text("<?php $_SERVER['HTTPS'] = " + ("'on';" if https else "'off';"))
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            self.port = sock.getsockname()[1]
        server = subprocess.Popen(
            ["php", "-d", f"auto_prepend_file={prepend}", "-d", f"session.save_path={self.default_sessions}",
             "-S", f"127.0.0.1:{self.port}", "-t", "public", "public/router.php"],
            cwd=self.root, env=self.env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        )

        def stop():
            if server.poll() is None:
                server.terminate()
            server.wait(timeout=5)

        self.addCleanup(stop)
        for _ in range(50):
            try:
                with socket.create_connection(("127.0.0.1", self.port), timeout=0.1):
                    return
            except OSError:
                time.sleep(0.05)
        self.fail("PHP test server did not start")

    def request(self, path="/", host=STAGING_HOST, *, fields=None, headers=None):
        headers = {"Host": host, **(headers or {})}
        body = None
        if fields is not None:
            body = urlencode(fields)
            headers["Content-Type"] = "application/x-www-form-urlencoded"
        connection = http.client.HTTPConnection("127.0.0.1", self.port, timeout=5)
        try:
            connection.request("POST" if fields is not None else "GET", path, body=body, headers=headers)
            response = connection.getresponse()
            return response.status, response.headers, response.read().decode("utf-8")
        finally:
            connection.close()

    def submit_poll(self, *, html, cookie):
        token = re.search(r'name="csrf" value="([^"]+)"', html)
        self.assertIsNotNone(token)
        future = (datetime.now(timezone.utc).date() + timedelta(days=3)).isoformat()
        return self.request("/de/", fields={
            "action": "create", "csrf": token.group(1), "title": "Synthetic staging poll",
            "dates": json.dumps([future]),
        }, headers={"Cookie": cookie})

    def test_explicit_staging_uses_canonical_links_and_private_state(self):
        self.configure_staging()
        self.start_server()
        status, headers, body = self.request("/de/")
        self.assertEqual(status, 200)
        self.assertIn("<title>[STAGING] ", body)
        self.assertIn("Testumgebung", body)
        self.assertEqual(headers["X-Robots-Tag"], "noindex, nofollow")
        session = next(cookie for cookie in headers.get_all("Set-Cookie") if cookie.startswith("NOXPOLLSTAGINGSESSID="))
        for attribute in ("secure", "httponly", "samesite=lax", "path=/"):
            self.assertIn(attribute, session.lower())
        self.assertNotIn("domain=", session.lower())
        cookie = session.split(";", 1)[0]
        self.assertTrue((self.sessions / ("sess_" + cookie.split("=", 1)[1])).is_file())
        self.assertEqual(list(self.default_sessions.iterdir()), [])
        self.assertIn("Test environment", self.request("/en/")[2])
        self.assertEqual(self.request("/")[0], 302)
        for path, expected in (("/de/", 200), ("/de/faq/", 200), ("/?page=internal", 404), ("/p/Unknown1", 404), ("/p/Unknown1?manage=x", 404)):
            status, headers, page = self.request(path)
            self.assertEqual(status, expected, path)
            self.assertEqual(headers.get_all("X-Robots-Tag"), ["noindex, nofollow"], path)
            self.assertNotIn('rel="canonical"', page)
            self.assertNotIn("hreflang", page)

        status, headers, _ = self.submit_poll(html=body, cookie=cookie)
        self.assertEqual(status, 303)
        location = urlsplit(headers["Location"])
        self.assertEqual((location.scheme, location.netloc), ("", ""))
        status, _, shared = self.request(headers["Location"], headers={
            "Cookie": cookie, "X-Forwarded-Host": "invalid.example", "X-Forwarded-Proto": "http",
        })
        self.assertEqual(status, 200)
        self.assertIn(f'https://{STAGING_HOST}{location.path}"', shared)
        self.assertIn(f"https://{STAGING_HOST}{location.path}?manage=", shared)
        self.assertNotIn("https://noxpoll.at/p/", shared)
        self.assertEqual(self.default_data.read_text(), "[]\n")
        self.assertEqual(len(json.loads(self.polls.read_text())), 1)
        self.assertTrue(self.polls.with_suffix(".json.ratelimit.json").is_file())

    def test_unconfigured_environment_does_not_accept_staging_host(self):
        self.start_server()
        status, headers, _ = self.request()
        self.assertEqual(status, 400)
        self.assertIsNone(headers["Set-Cookie"])
        status, headers, body = self.request("/en/", host=f"127.0.0.1:{self.port}")
        self.assertEqual(status, 200)
        self.assertIsNone(headers["X-Robots-Tag"])
        self.assertNotIn("[STAGING]", body)
        self.assertNotIn('class="staging-notice"', body)

        production = subprocess.run(
            ["php", "-d", f"session.save_path={self.default_sessions}", "-r",
             "$_SERVER['HTTP_HOST']='noxpoll.at'; $_SERVER['HTTPS']='on'; "
             "$_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REQUEST_URI']='/de/'; require 'public/index.php';"],
            cwd=self.root, env=self.env, capture_output=True, text=True, check=True,
        )
        self.assertIn('id="create-form"', production.stdout)
        self.assertIn('<link rel="canonical" href="https://noxpoll.at/de/">', production.stdout)
        self.assertNotIn("[STAGING]", production.stdout)

    def test_configured_staging_checks_exact_host(self):
        self.configure_staging()
        self.start_server()
        for host in ("noxpoll.at", "localhost", STAGING_HOST + ":443"):
            with self.subTest(host=host):
                status, headers, _ = self.request(host=host, headers={"X-Forwarded-Host": STAGING_HOST})
                self.assertEqual(status, 400)
                self.assertIsNone(headers["Set-Cookie"])
        self.assertEqual(list(self.sessions.iterdir()), [])
        self.assertEqual(self.polls.read_text(), "[]\n")

    def test_staging_requires_server_confirmed_https(self):
        self.configure_staging()
        self.start_server(https=False)
        status, headers, _ = self.request(headers={"X-Forwarded-Proto": "https"})
        self.assertEqual(status, 400)
        self.assertIsNone(headers["Set-Cookie"])

    def test_invalid_marker_or_missing_session_directory_fails_closed(self):
        self.marker.write_text("unexpected\n")
        self.start_server()
        self.assertEqual(self.request()[0], 503)
        self.marker.write_text("staging" + " " * 32 + "invalid\n")
        self.assertEqual(self.request()[0], 503)
        self.marker.write_text("staging\n")
        self.staging.mkdir()
        status, headers, _ = self.request()
        self.assertEqual(status, 503)
        self.assertIsNone(headers["Set-Cookie"])
        self.assertEqual(list(self.default_sessions.iterdir()), [])
        self.assertEqual(self.default_data.read_text(), "[]\n")

    def test_staging_rejects_shared_poll_path_and_does_not_recreate_missing_data(self):
        self.configure_staging()
        self.polls.unlink()
        self.polls.symlink_to(self.default_data)
        self.start_server()
        self.assertEqual(self.request()[0], 503)
        self.polls.unlink()
        status, headers, body = self.request("/de/")
        self.assertEqual(status, 200)
        cookie = headers["Set-Cookie"].split(";", 1)[0]
        self.assertEqual(self.submit_poll(html=body, cookie=cookie)[0], 503)
        self.assertFalse(self.polls.exists())
        self.assertEqual(self.default_data.read_text(), "[]\n")


if __name__ == "__main__":
    unittest.main()
