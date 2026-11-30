"""Synchronise the shared header in the static cPanel pages."""
import argparse
import re
from pathlib import Path
from string import Template

ROOT = Path(__file__).resolve().parent.parent
START = "  <!-- shared-header:start -->"
END = "  <!-- shared-header:end -->"
BLOCK = re.compile(re.escape(START) + r".*?" + re.escape(END), re.DOTALL)
PAGES = {
    "home": "index.html",
    "events": "events/index.html",
    "missions": "missions/index.html",
    "tickets": "tickets/index.html",
    "portal": "portal/index.html",
    "plan": "plan/index.html",
}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--check", action="store_true", help="verify the committed headers")
    args = parser.parse_args()
    template = Template((ROOT / "templates/site-header.html").read_text())

    for current, relative_path in PAGES.items():
        path = ROOT / "dist" / relative_path
        previous = path.read_text()
        active = {f"{page}_active": ' aria-current="page"' if page == current else "" for page in PAGES}
        markup = template.substitute(base="./" if current == "home" else "../", **active)
        updated, count = BLOCK.subn(lambda _: f"{START}\n{markup}{END}", previous)
        if count != 1:
            raise SystemExit(f"Expected one shared-header block in {relative_path}")
        if args.check and updated != previous:
            raise SystemExit(f"{relative_path} differs from the header template. Run python3 tools/render_header.py.")
        if not args.check and updated != previous:
            path.write_text(updated)


if __name__ == "__main__":
    main()
