#!/usr/bin/env python3
"""Writes the list of every file in the pinned FrankenPHP Windows bundle.

  python deploy/windows/pin-frankenphp-files.py frankenphp-windows-x86_64.zip

It reads the zip whose SHA-256 deploy/frankenphp.json pins and no other, and writes
frankenphp-files.json beside this file with the PHP version and each file's path and SHA-256. The
installer build copies those files and no others. A new pin runs this again, and FrankenPhpPinTest
fails until it has.
"""

import hashlib
import json
import re
import sys
import zipfile
from pathlib import Path

HERE = Path(__file__).resolve().parent
NAME = re.compile(r"[A-Za-z0-9_+-][A-Za-z0-9._ +-]*(/[A-Za-z0-9_+-][A-Za-z0-9._ +-]*)*")


def main(arguments):
    if len(arguments) != 1:
        sys.exit("usage: pin-frankenphp-files.py <the zip>")
    data = Path(arguments[0]).read_bytes()
    expected = json.loads((HERE.parent / "frankenphp.json").read_text(encoding="utf-8"))["windows"]["sha256"]
    actual = hashlib.sha256(data).hexdigest()
    if actual != expected:
        sys.exit("%s is not the pinned zip.\n  expected sha256 %s\n  actual   sha256 %s" % (arguments[0], expected, actual))
    files = {}
    with zipfile.ZipFile(arguments[0]) as bundle:
        for entry in bundle.infolist():
            if entry.is_dir():
                continue
            if NAME.fullmatch(entry.filename) is None:
                sys.exit("the zip holds a file named %r" % entry.filename)
            files[entry.filename] = hashlib.sha256(bundle.read(entry)).hexdigest()
        php = re.search(rb"^Version: ([0-9.]+)\r?$", bundle.read("snapshot.txt"), re.MULTILINE)
    if php is None:
        sys.exit("the zip's snapshot.txt names no PHP version")
    listed = {"zip_sha256": expected, "php": php.group(1).decode(), "files": dict(sorted(files.items()))}
    (HERE / "frankenphp-files.json").write_text(json.dumps(listed, indent=4) + "\n", encoding="utf-8", newline="\n")
    print("Wrote %d files of the pinned bundle to deploy/windows/frankenphp-files.json" % len(files))


if __name__ == "__main__":
    main(sys.argv[1:])
