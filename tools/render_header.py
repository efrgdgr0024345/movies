"""Synchronise the shared header and footer in the static cPanel pages."""
import argparse
import re
from pathlib import Path
from string import Template

ROOT = Path(__file__).resolve().parent.parent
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
    parser.add_argument("--check", action="store_true", help="verify the committed headers and footers")
    args = parser.parse_args()
    templates = {}
    for section in ("header", "footer"):
        template = Template((ROOT / "templates" / f"site-{section}.html").read_text())
        start = f"  <!-- shared-{section}:start -->"
        end = f"  <!-- shared-{section}:end -->"
        block = re.compile(re.escape(start) + r".*?" + re.escape(end), re.DOTALL)
        templates[section] = (template, start, end, block)

    for current, relative_path in PAGES.items():
        path = ROOT / "dist" / relative_path
        previous = updated = path.read_text()
        active = {f"{page}_active": ' aria-current="page"' if page == current else "" for page in PAGES}
        for section, (template, start, end, block) in templates.items():
            markup = template.substitute(base="./" if current == "home" else "../", **active)
            updated, count = block.subn(lambda _: f"{start}\n{markup}{end}", updated)
            if count != 1:
                raise SystemExit(f"Expected one shared-{section} block in {relative_path}")
        if args.check and updated != previous:
            raise SystemExit(f"{relative_path} differs from the shared templates. Run python3 tools/render_header.py.")
        if not args.check and updated != previous:
            path.write_text(updated)


if __name__ == "__main__":
    main()
