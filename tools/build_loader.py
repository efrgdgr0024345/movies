"""Bundle the booking modules into the single-file cPanel installer."""
import argparse
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
LOADER = ROOT / "loader.php"
START = "// BEGIN GENERATED BOOKING MODULES"
END = "// END GENERATED BOOKING MODULES"
MODULES = ("booking.php", "booking-checkout.php", "booking-admin.php")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--check", action="store_true")
    args = parser.parse_args()
    previous = LOADER.read_text()
    parts = []
    for name in MODULES:
        source = (ROOT / "src" / name).read_text()
        if not source.startswith("<?php\n"):
            raise SystemExit(f"Expected a PHP source file at src/{name}")
        parts.append(source[len("<?php\n"):].strip())
    pattern = re.compile(re.escape(START) + r".*?" + re.escape(END), re.DOTALL)
    generated = START + "\n\n" + "\n\n".join(parts) + "\n\n" + END
    updated, count = pattern.subn(lambda _: generated, previous)
    if count != 1:
        raise SystemExit("Expected one booking module block in loader.php")
    if args.check:
        if updated != previous:
            raise SystemExit("Run python3 tools/build_loader.py to refresh loader.php.")
    else:
        LOADER.write_text(updated)


if __name__ == "__main__":
    main()
