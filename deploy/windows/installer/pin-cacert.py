#!/usr/bin/env python3
"""Pins the certificate list the Windows package ships.

  python deploy/windows/installer/pin-cacert.py 2026-11-05

The date is the newest of the table at https://curl.se/docs/caextract.html, and the hash beside it
there is the one this prints. It downloads the list of that date and the hash curl.se publishes for
it, refuses a list that differs, and writes the date and the hash to cacert.json beside this file
and the date to the third-party notices. CaListPinTest fails when one of the three moved alone.
"""

import hashlib
import json
import re
import sys
import urllib.error
import urllib.request
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[2]
PIN = HERE / "cacert.json"
NAME = "Mozilla's root certificates, as curl's cacert.pem"


def fetch(url):
    try:
        with urllib.request.urlopen(url, timeout=120) as answer:
            return answer.read()
    except urllib.error.URLError as problem:
        sys.exit("%s could not be read: %s" % (url, problem))


def replace_date(file, pattern, date):
    text = file.read_text(encoding="utf-8")
    changed, count = re.subn(pattern, lambda match: match[1] + date, text)
    if count != 1:
        sys.exit("%s names the certificate list's date %d times" % (file, count))
    return changed


def main(arguments):
    if len(arguments) != 1 or re.fullmatch(r"\d{4}-\d{2}-\d{2}", arguments[0]) is None:
        sys.exit("usage: pin-cacert.py <the newest date of https://curl.se/docs/caextract.html>")
    date = arguments[0]
    url = "https://curl.se/ca/cacert-%s.pem" % date
    data = fetch(url)
    sha256 = hashlib.sha256(data).hexdigest()
    published = fetch(url + ".sha256").decode("ascii").split()[0]
    if sha256 != published:
        sys.exit("%s is not the list curl.se names.\n  published sha256 %s\n  actual    sha256 %s" % (url, published, sha256))
    certificates = data.count(b"-----BEGIN CERTIFICATE-----")
    if certificates < 50:
        sys.exit("%s holds only %d certificates" % (url, certificates))

    written = {
        ROOT / "deploy/notices/components.json": r'("name": "%s", "version": ")\d{4}-\d{2}-\d{2}(?=")' % re.escape(NAME),
        ROOT / "THIRD-PARTY-NOTICES.txt": r"(?m)^(%s )\d{4}-\d{2}-\d{2}$" % re.escape(NAME),
    }
    texts = {file: replace_date(file, pattern, date) for file, pattern in written.items()}
    pin = json.loads(PIN.read_text(encoding="utf-8"))
    pin.update(date=date, sha256=sha256)
    texts[PIN] = json.dumps(pin, indent=4) + "\n"
    for file, text in texts.items():
        file.write_text(text, encoding="utf-8", newline="\n")
    print("Pinned %s, %d certificates, sha256 %s" % (url, certificates, sha256))


if __name__ == "__main__":
    main(sys.argv[1:])
