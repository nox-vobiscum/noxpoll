"""Upload one candidate to the dedicated NoxPoll staging account.

One-time operation for NP-109 (live updates) and NP-230 (2,000 stored polls), see docs/DEPLOYMENT.md "Standard release path".
"""

import ftplib
import hashlib
import io
import json
import os
from pathlib import Path
import re
import socket
import ssl
import subprocess
import sys
import time
import urllib.error
import urllib.request


HOST = "np.rbsnet.at"
ORIGIN = "https://" + HOST
RUNTIME_FILES = {
    "public/.htaccess", "public/index.php", "public/router.php", "public/assets/app.js",
    "public/assets/apple-touch-icon.png", "public/assets/favicon-32.png", "public/assets/favicon.svg",
    "public/assets/icon-192.png", "public/assets/icon-512.png", "public/assets/logo.svg",
    "public/assets/styles.css", "src/store.php", "public/assets/poll.js", "public/assets/rank.js",
}
RUNTIME_FILES |= {"public/assets/toolbox-easytimer.ico", "public/assets/toolbox-planning-poker.png", "src/info.php", "public/assets/share.png", "public/robots.txt", "public/sitemap.xml", "src/database.php"}
NEW_FILES = set()
CHANGED_FILES = NEW_FILES | {
    "public/index.php", "public/assets/app.js", "public/assets/poll.js", "public/assets/styles.css",
    "src/database.php", "src/info.php", "src/store.php",
}
BASELINE = "2802fe9f7aedf354de436f78f9ad6796de807308"


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def root_entries(ftp, path):
    return {name: facts.get("type") for name, facts in ftp.mlsd(path)
            if name not in {".", ".."} and facts.get("type") not in {"cdir", "pdir"}}


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def get(path, limit=0, data=None):
    request = urllib.request.Request(ORIGIN + path, data=data, headers={"Cache-Control": "no-cache"})
    opener = urllib.request.build_opener(NoRedirect())
    try:
        with opener.open(request, timeout=20) as response:
            return response.status, response.headers, response.read(limit)
    except urllib.error.HTTPError as error:
        return error.code, error.headers, b""


def main():
    package = Path(sys.argv[1]).resolve(strict=True)
    paths = {path.relative_to(package).as_posix() for path in package.rglob("*") if path.is_file() or path.is_symlink()}
    require(paths == RUNTIME_FILES, "Unexpected runtime package inventory.")
    require(all((package / path).is_file() and not (package / path).is_symlink() for path in paths), "Unsafe runtime file.")
    files = {path: (package / path).read_bytes() for path in paths}
    server = os.environ.get("FTPS_HOST", "").strip().lower()
    user = os.environ.get("FTPS_USER", "")
    password = os.environ.get("FTPS_PASSWORD", "")
    require(all((server, user, password)), "Staging FTPS settings are incomplete.")
    require(server == HOST or re.fullmatch(r"(?:[a-z0-9-]+\.)+(?:kasserver\.com|all-inkl\.com)", server), "Unexpected FTPS domain.")
    require(hashlib.sha256(user.encode()).hexdigest() == "f5942c1a536a6b4919c402a5f25c26a691afebcd93bc4fb3a321492889a29f4c",
            "The FTPS user does not match the staging account confirmed in KAS.")

    def ipv4(name):
        return {answer[4][0] for answer in socket.getaddrinfo(name, None, family=socket.AF_INET)}

    require(bool(ipv4(server) & ipv4(HOST)), "FTPS and staging host addresses no longer match.")
    with ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=20) as ftp:
        ftp.connect(server, 21)
        ftp.auth()
        ftp.login(user, password)
        ftp.prot_p()
        ftp.cwd("/")
        changed = set(NEW_FILES)
        for path in sorted(NEW_FILES):
            folder, _, name = path.rpartition("/")
            require(name not in root_entries(ftp, "/" + folder), "File already exists on staging: " + path)
        for path in sorted(RUNTIME_FILES - NEW_FILES):
            data = files[path]
            old_bytes = subprocess.check_output(["git", "-C", "candidate", "show", BASELINE + ":" + path])
            remote = io.BytesIO()
            ftp.retrbinary("RETR /" + path, remote.write)
            require(remote.getvalue() == old_bytes, "Unexpected staging baseline: " + path)
            if old_bytes != data:
                changed.add(path)
        require(changed == CHANGED_FILES, "Unexpected changes")
        require("database.conf" in root_entries(ftp, "/var/staging"), "Staging has no database settings")
        status, headers, _ = get("/de/", 16000)
        require(status == 200 and headers.get("X-Robots-Tag") == "noindex, nofollow", "Target is not live staging")
        for path in sorted(changed, key=lambda path: (path == "public/index.php", path)):
            ftp.storbinary("STOR /" + path, io.BytesIO(files[path]))
            remote = io.BytesIO()
            ftp.retrbinary("RETR /" + path, remote.write)
            require(remote.getvalue() == files[path], "Uploaded bytes differ: " + path)
            print("Verified:", path)

    # PHP may serve the previous version from its cache for a short while after the upload.
    for language in ("de", "en"):
        for attempt in range(10):
            _, _, body = get(f"/{language}/", 200000)
            if b'"newAnswers"' in body:
                break
            time.sleep(6)
        else:
            raise RuntimeError("The new version is not served yet: " + language)
    status, headers, body = get("/de/", 16000)
    require(status == 200 and b"<title>[STAGING] " in body and headers.get("X-Robots-Tag") == "noindex, nofollow",
            "The live staging page did not return the expected 200, title and robots header.")
    # Only files below public/ are reachable over HTTPS; src/ must stay private and is checked further down.
    for path in sorted(path for path in CHANGED_FILES if path.startswith("public/assets/")):
        status, _, body = get("/" + path.removeprefix("public/"), len(files[path]) + 1)
        require(status == 200 and body == files[path], "Live asset differs: " + path)
    for page, title in (("about", "Über"), ("faq", "FAQ"), ("imprint", "Impressum"), ("privacy", "Datenschutz")):
        status, _, body = get(f"/de/{page}/", 200000)
        require(status == 200 and b'class="info-article"' in body and title.encode() in body, "Information page failed: " + page)
    for path, expected, target in (("/", 302, "/de/"), ("/de", 301, "/de/"), ("/?lang=en", 301, "/en/"),
                                   ("/?page=faq&lang=en", 301, "/en/faq/")):
        status, headers, _ = get(path)
        require(status == expected and headers.get("Location", "").removeprefix(ORIGIN) == target, "Unexpected redirect: " + path)
    # A request without a session token is always rejected and stores nothing.
    for language, text in (("de", "Deine Sitzung ist abgelaufen."), ("en", "Session expired; reload the page.")):
        _, _, body = get(f"/{language}/", 200000, b"action=create")
        require(text.encode() in body, "Localized error message missing: " + language)
    for path in ("/robots.txt", "/sitemap.xml"):
        status, headers, body = get(path, 4000)
        require(status == 200 and body == files["public" + path], "Live file differs: " + path)
        # The web server in front may answer static files itself; then the header is missing, which is only informative.
        print(path, "X-Robots-Tag:", headers.get("X-Robots-Tag"))
    # PHP may combine old and new files from its cache for a short while. 404 means: storage readable, poll unknown.
    for attempt in range(10):
        if get("/p/Unknown1?manage=x")[0] == 404:
            break
        time.sleep(6)
    else:
        raise RuntimeError("Poll pages do not work after the upload.")
    # The live question of an open poll page: answered as JSON, without a session cookie.
    for attempt in range(10):
        status, headers, _ = get("/p/Unknown1?live=x")
        if status == 404 and headers.get("Content-Type", "").startswith("application/json"):
            break
        time.sleep(6)
    else:
        raise RuntimeError("The live question is not answered as expected; is the file live-off present on staging?")
    require(headers.get("Set-Cookie") is None, "The live question must not start a session.")
    for language, text in (("de", "Stand: Jänner 2027"), ("en", "Last updated: January 2027")):
        require(text.encode() in get(f"/{language}/privacy/", 200000)[2], "The new privacy text is missing: " + language)
    # The application's own 404 carries the staging header; an error page of the host would not.
    for path in ("/p/Unknown1", "/?page=internal", "/de/unknown/"):
        status, headers, _ = get(path)
        require(status == 404 and headers.get("X-Robots-Tag") == "noindex, nofollow", "Not the application's 404: " + path)
    for path in ("/var/environment", "/var/staging/polls.json", "/src/store.php", "/src/info.php", "/src/database.php"):
        require(get(path)[0] in {403, 404}, "A private path is reachable over HTTPS: " + path)
    print("Staging returned HTTP 200; staging identification and private-path HTTP isolation passed.")


if __name__ == "__main__":
    try:
        main()
    except (RuntimeError, ValueError) as error:
        if isinstance(error, RuntimeError):
            raise SystemExit(str(error)) from None
        raise SystemExit("Invalid response during the staging operation.") from None
    except (OSError, EOFError, ftplib.Error) as error:
        status = str(error)[:3]
        detail = status if status.isascii() and status.isdigit() else type(error).__name__
        raise SystemExit("Staging operation stopped after a transport or server failure: " + detail) from None
