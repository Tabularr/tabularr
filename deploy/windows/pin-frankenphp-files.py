#!/usr/bin/env python3
"""Writes the list of every file in the pinned FrankenPHP Windows bundle.

  python deploy/windows/pin-frankenphp-files.py frankenphp-windows-x86_64.zip

It reads the zip whose SHA-256 deploy/frankenphp.json pins and no other, and writes
frankenphp-files.json beside this file with the PHP version, the newest Microsoft toolset that linked
one of its programs or libraries, which the C++ runtime the installer ships must be no older than, and
each file's path and SHA-256. The installer build copies those files and no others. A new pin runs this again, and FrankenPhpPinTest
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


def linker_version(content):
    """The (major, minor) linker version a PE file's optional header names, or None for another file.

    A file another linker wrote, such as the lld that links frankenphp.exe, names another major
    version, and the caller keeps only Microsoft's 14.
    """
    if len(content) < 0x40 or content[:2] != b"MZ":
        return None
    pe = int.from_bytes(content[0x3C:0x40], "little")
    if pe + 0x1C > len(content) or content[pe:pe + 2] != b"PE":
        return None
    return content[pe + 0x1A], content[pe + 0x1B]


def main(arguments):
    if len(arguments) != 1:
        sys.exit("usage: pin-frankenphp-files.py <the zip>")
    data = Path(arguments[0]).read_bytes()
    expected = json.loads((HERE.parent / "frankenphp.json").read_text(encoding="utf-8"))["windows"]["sha256"]
    actual = hashlib.sha256(data).hexdigest()
    if actual != expected:
        sys.exit("%s is not the pinned zip.\n  expected sha256 %s\n  actual   sha256 %s" % (arguments[0], expected, actual))
    files = {}
    toolset = None
    with zipfile.ZipFile(arguments[0]) as bundle:
        for entry in bundle.infolist():
            if entry.is_dir():
                continue
            if NAME.fullmatch(entry.filename) is None:
                sys.exit("the zip holds a file named %r" % entry.filename)
            content = bundle.read(entry)
            files[entry.filename] = hashlib.sha256(content).hexdigest()
            linker = linker_version(content) if entry.filename.lower().endswith((".exe", ".dll")) else None
            if linker is not None and linker[0] == 14 and (toolset is None or linker > toolset):
                toolset = linker
        php = re.search(rb"^Version: ([0-9.]+)\r?$", bundle.read("snapshot.txt"), re.MULTILINE)
    if php is None:
        sys.exit("the zip's snapshot.txt names no PHP version")
    if toolset is None:
        sys.exit("no program or library of the zip names the Microsoft toolset 14 that linked it")
    listed = {
        "zip_sha256": expected,
        "php": php.group(1).decode(),
        "vc_toolset": "%d.%d" % toolset,
        "files": dict(sorted(files.items())),
    }
    (HERE / "frankenphp-files.json").write_text(json.dumps(listed, indent=4) + "\n", encoding="utf-8", newline="\n")
    print("Wrote %d files of the pinned bundle to deploy/windows/frankenphp-files.json" % len(files))


if __name__ == "__main__":
    main(sys.argv[1:])
