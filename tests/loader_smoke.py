"""Exercise the standalone installer in a temporary cPanel-style subfolder."""
import argparse
import hashlib
from http.cookiejar import CookieJar
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode
from urllib.request import HTTPCookieProcessor, Request, build_opener
from zipfile import ZIP_DEFLATED, ZipFile

from booking_smoke import PROVIDERS, exercise_bookings

ROOT = Path(__file__).resolve().parent.parent
MANIFEST = ROOT / "release-manifest.json"
FILES = json.loads(MANIFEST.read_text())["files"]
PIN = "836195"
FIRST = "1" * 40
SECOND = "2" * 40
ROUTES = {
    "": "index.html",
    "events/": "events/index.html",
    "missions/": "missions/index.html",
    "tickets/?screening=indian-cinema": "tickets/index.html",
    "portal/": "portal/index.html",
    "plan/": "plan/index.html",
}


def fixture_loader(sha):
    loader = (ROOT / "loader.php").read_bytes()
    if sha == SECOND:
        loader = loader.replace(b"'plan/index.html'];", b"'plan/index.html', 'extra/index.html'];", 1)
    return loader


def fixture_archive(workspace, sha, *, corrupt=False, corrupt_loader=False):
    path = workspace / (sha + ("-bad" if corrupt else "") + ".zip")
    with ZipFile(path, "w", ZIP_DEFLATED) as archive:
        loader = fixture_loader(sha)
        manifest = json.loads(MANIFEST.read_text())
        manifest["loader_sha256"] = hashlib.sha256(loader).hexdigest()
        if sha == SECOND:
            extra = b"<h1>New page</h1>"
            manifest["files"]["extra/index.html"] = hashlib.sha256(extra).hexdigest()
            archive.writestr(f"movies-{sha}/dist/extra/index.html", extra)
        archive.writestr(f"movies-{sha}/release-manifest.json", json.dumps(manifest))
        archive.writestr(f"movies-{sha}/loader.php", loader + (b"tampered" if corrupt_loader else b""))
        for name in FILES:
            data = (ROOT / "dist" / name).read_bytes()
            if corrupt and name == "index.html":
                data += b"changed after manifest generation"
            archive.writestr(f"movies-{sha}/dist/{name}", data)


def github_fixture(workspace, sha, conclusion="success", corrupt=False):
    payload = {"sha": sha, "conclusion": conclusion, "corrupt": corrupt}
    (workspace / "github.json").write_text(json.dumps(payload))


class Browser:
    def __init__(self, origin):
        self.origin = f"{origin}/movies/"
        self.cookies = CookieJar()
        self.client = build_opener(HTTPCookieProcessor(self.cookies))
        self.loader = "loader.php"

    def request(self, path, data=None):
        body = None if data is None else urlencode(data).encode()
        with self.client.open(self.origin + path, data=body, timeout=50) as response:
            return response.read()

    def page(self):
        return self.request(self.loader).decode()

    def form(self, page, action, **fields):
        csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', page).group(1)
        return self.request(self.loader, {"csrf": csrf, "action": action, **fields}).decode()

    def stories(self, fields=None):
        return self.json_request("loader.php?stories=1", fields)

    def json_request(self, path, fields=None, headers=None, raw=None):
        request = Request(
            self.origin + path,
            data=raw if raw is not None else (None if fields is None else json.dumps(fields).encode()),
            headers={"Content-Type": "application/json", **(headers or {})},
        )
        try:
            with self.client.open(request, timeout=10) as response:
                return response.status, json.load(response)
        except HTTPError as error:
            return error.code, json.load(error)


def confirm_site(browser, sha):
    for route, name in ROUTES.items():
        expected = (ROOT / "dist" / name).read_bytes().replace(
            b"./assets/", f"./assets/{sha}/".encode()
        )
        assert browser.request(route) == expected, route
    assets = (
        "home-wide.webp", "home-phone-splash.webp", "home-tablet-splash.webp", "site.css", "navigation.js", "tickets.js",
        "movies-by-kindness-logo.webp", "film-lebanon.webp", "stories.js",
        "perth-food-cart.webp", "perth-park-food-trucks.webp", "bookings.css", "booking-client.js", "portal.js", "plan.css",
    )
    for asset in assets:
        expected = (ROOT / "dist/assets" / asset).read_bytes()
        assert browser.request(f"assets/{sha}/{asset}") == expected, asset


def exercise_stories(host):
    guest = Browser(host.origin.removesuffix("/movies/"))
    assert guest.stories() == (200, {"stories": []})
    assert guest.stories({"text": "   "})[0] == 422
    story = {"name": "Guest <Perth>", "text": "We shared a meal and talked about our favourite films."}
    assert guest.stories(story) == (201, {"submitted": True})
    assert guest.stories() == (200, {"stories": []})

    review = host.page()
    assert "Review community stories" in review and "Guest &lt;Perth&gt;" in review
    assert story["text"] in review
    assert story["text"] not in guest.page()
    story_id = re.search(r'name="story_id" value="([a-f0-9]{32})"', review).group(1)
    rejected = guest.form(guest.page(), "publish-story", story_id=story_id)
    assert "Sign in with your PIN" in rejected
    assert guest.stories() == (200, {"stories": []})

    published = host.form(review, "publish-story", story_id=story_id)
    assert "Story published." in published
    assert guest.stories() == (200, {"stories": [story]})
    returned = host.form(published, "unpublish-story", story_id=story_id)
    assert "Story returned to review." in returned
    assert guest.stories() == (200, {"stories": []})

    discarded = host.form(returned, "discard-story", story_id=story_id)
    assert "Story discarded." in discarded and story["text"] not in host.page()
    assert guest.stories() == (200, {"stories": []})
    print("Story submissions, host-only review, publication and removal passed")


def exercise(browser, workspace, document_root, live):
    installer = browser.page()
    assert "Set PIN" in installer, installer
    unverified = browser.request(browser.loader, {"csrf": "invalid", "action": "setup", "pin": PIN}).decode()
    assert "This form expired" in unverified
    signin = browser.form(installer, "setup", pin=PIN, confirm=PIN)
    assert "Sign in" in signin and "Check GitHub" not in signin, signin
    bad_pin = browser.form(signin, "signin", pin="000000")
    assert "That PIN did not match" in bad_pin
    index = browser.form(signin, "signin", pin=PIN)
    assert "Check GitHub" in index, index

    if not live:
        github_fixture(workspace, FIRST, conclusion="failure")
        failure = browser.form(index, "check")
        assert "waiting for a passing website check" in failure
        github_fixture(workspace, FIRST, corrupt=True)
        review = browser.form(index, "check")
        failure = browser.form(review, "install", commit=FIRST)
        assert "failed its integrity check" in failure
        assert not (document_root / "movies/index.html").exists()
        github_fixture(workspace, FIRST)

        unexpected = document_root / "movies/tickets/index.html"
        unexpected.parent.mkdir()
        unexpected.write_text("Existing site")
        review = browser.form(index, "check")
        failure = browser.form(review, "install", commit=FIRST)
        assert "belongs to another installation" in failure
        assert unexpected.read_text() == "Existing site"
        assert not (document_root / "movies/index.html").exists()
        unexpected.unlink()

    review = browser.form(index, "check")
    revision = re.search(r'name="commit" value="([a-f0-9]{40})"', review)
    assert revision, review
    sha = revision.group(1)
    assert live or sha == FIRST
    tampered = browser.form(review, "install", commit="0" * 40)
    assert "review the commit again" in tampered
    review = browser.form(index, "check")
    if not live:
        # The branch may advance between review and installation.
        github_fixture(workspace, SECOND)
    installed = browser.form(review, "install", commit=sha)
    assert "The checked release is installed" in installed, installed
    confirm_site(browser, sha)

    if not live:
        loader = document_root / "movies/loader.php"
        fixture_archive(workspace, SECOND, corrupt_loader=True)
        review = browser.form(installed, "check")
        rejected = browser.form(review, "install", commit=SECOND)
        assert "installer update failed its integrity check" in rejected
        assert loader.read_bytes() == fixture_loader(FIRST)
        fixture_archive(workspace, SECOND)
        review = browser.form(installed, "check")
        continued = browser.form(review, "install", commit=SECOND)
        assert "Installer updated" in continued
        assert loader.read_bytes() == fixture_loader(SECOND)
        assert not (document_root / "movies/extra/index.html").exists()
        assert (next(workspace.glob(".outdoor-cultural-movies-*")) / "loader-previous.php").read_bytes() == fixture_loader(FIRST)
        github_fixture(workspace, FIRST)
        updated = browser.form(continued, "install", commit=SECOND)
        assert "The checked release is installed" in updated, updated
        assert browser.request("extra/") == b"<h1>New page</h1>"
        confirm_site(browser, SECOND)
        assert browser.request(f"assets/{FIRST}/site.css") == browser.request(f"assets/{SECOND}/site.css")
        installed = updated

    exercise_stories(browser)
    if not live:
        exercise_bookings(browser, workspace)
    locked = browser.form(installed, "signout")
    assert "Sign in" in locked and "Install this checked commit" not in locked
    storage, = workspace.glob(".outdoor-cultural-movies-*")
    assert (storage.stat().st_mode & 0o777) == 0o700
    auth = json.loads((storage / "auth.json").read_text())
    assert auth["pin"] != PIN
    assert (storage / "auth.json").stat().st_mode & 0o777 == 0o600
    assert list(document_root.rglob("auth.json")) == []
    print(f"Installed and served all {len(ROUTES)} pages under /movies/ at {sha}")


def main():
    arguments = argparse.ArgumentParser()
    arguments.add_argument("--live", action="store_true", help="read the checked public GitHub release")
    args = arguments.parse_args()

    with tempfile.TemporaryDirectory(prefix="movies-cpanel-") as directory:
        workspace = Path(directory)
        document_root = workspace / "public_html"
        movies = document_root / "movies"
        movies.mkdir(parents=True)
        shutil.copyfile(ROOT / "loader.php", movies / "loader.php")

        with socket.socket() as listener:
            listener.bind(("127.0.0.1", 0))
            port = listener.getsockname()[1]

        command = [os.environ.get("PHP_BINARY", "php"), "-S", f"127.0.0.1:{port}", "-t", str(document_root)]
        if not args.live:
            fixture_archive(workspace, FIRST)
            fixture_archive(workspace, FIRST, corrupt=True)
            fixture_archive(workspace, SECOND)
            github_fixture(workspace, FIRST)
            command.append(str(ROOT / "tests/fixture_router.php"))
        environment = dict(os.environ, MOVIES_FIXTURES=str(workspace))
        if not args.live:
            environment.update(PROVIDERS)
        with (workspace / "php.log").open("w+") as log:
            process = subprocess.Popen(command, stdout=log, stderr=log, env=environment)
            try:
                browser = Browser(f"http://127.0.0.1:{port}")
                for _ in range(50):
                    try:
                        browser.page()
                        break
                    except URLError:
                        if process.poll() is not None:
                            raise
                        time.sleep(0.1)
                else:
                    raise RuntimeError("The local PHP server did not start.")
                exercise(browser, workspace, document_root, args.live)
            except (AssertionError, HTTPError, URLError):
                log.seek(0)
                print(log.read())
                raise
            finally:
                process.terminate()
                process.wait(timeout=5)


if __name__ == "__main__":
    main()
