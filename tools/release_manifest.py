"""Build or verify the cPanel release manifest from the static website."""
import argparse
import hashlib
import json
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
DIST = ROOT / "dist"
MANIFEST = ROOT / "release-manifest.json"
PAGES = ("index.html", "events/index.html", "missions/index.html", "tickets/index.html", "portal/index.html", "plan/index.html")
ASSET_NAME = re.compile(r"[a-z0-9][a-z0-9.-]*\.(?:css|js|png|webp|woff2|txt)")


def build():
    files = {}
    for file in sorted(DIST.rglob("*")):
        if file.is_dir() and not file.is_symlink():
            continue

        path = file.relative_to(DIST).as_posix()
        is_asset = file.parent == DIST / "assets" and ASSET_NAME.fullmatch(file.name)
        if file.is_symlink() or not file.is_file() or (path not in PAGES and not is_asset):
            raise SystemExit(f"Unexpected release file {path}")

        files[path] = hashlib.sha256(file.read_bytes()).hexdigest()

    if any(page not in files for page in PAGES):
        raise SystemExit("The release must contain all website pages")

    loader_digest = hashlib.sha256((ROOT / "loader.php").read_bytes()).hexdigest()
    return json.dumps({"schema": 1, "loader_sha256": loader_digest, "files": files}, indent=2) + "\n"


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--check", action="store_true", help="verify the committed manifest")
    args = parser.parse_args()
    release = build()
    if args.check:
        if not MANIFEST.exists() or MANIFEST.read_text() != release:
            raise SystemExit("Release manifest is out of date. Run python3 tools/release_manifest.py.")
    else:
        MANIFEST.write_text(release)


if __name__ == "__main__":
    main()
