#!/usr/bin/env python3
"""Builds the sources archive a release publishes beside the runtimes it takes from FrankenPHP.

The Windows runtime is FrankenPHP's own release file, unchanged, and the macOS one is while
deploy/frankenphp.json pins that. They link libraries under the GPL and the LGPL, and libmbfl's
LGPL 2.1 asks for the sources at the place the binary comes from. The archive holds those libraries'
sources and those of PHP, FrankenPHP, and StaticPHP, which build them. runtime-sources.json pins
each file, and the archive for either macOS runtime. With the macOS runtime this project builds, the
archive is the Windows one's alone, because that build writes its own.

Usage, from the repository root:

    python deploy/notices/runtime-sources.py          # writes the archive runtime-sources.json pins
    python deploy/notices/runtime-sources.py --pin    # pins both archives of a changed list

A download whose SHA-256 differs is refused, and so is an archive other than the pinned one. The
archive lands in deploy/notices/dist, where tools/prepare-release.php finds it under --from=deploy.
Downloads are kept in deploy/notices/dist/cache. docs/PACKAGING.md "The Windows and macOS runtime
files" says when the list changes.
"""

import hashlib
import io
import json
import pathlib
import sys
import tarfile
import urllib.error
import urllib.request

HERE = pathlib.Path(__file__).resolve().parent
LIST = HERE / "runtime-sources.json"
PIN = HERE.parent / "frankenphp.json"
DIST = HERE / "dist"

WINDOWS = """The sources of the runtime Tabularr's Windows build takes from FrankenPHP {frankenphp}.

  Windows  {windows}

It is FrankenPHP's own release file, unchanged. SOURCES.json names the license of each file in
sources/ and the address it came from. THIRD-PARTY-NOTICES.txt, beside this archive on the release
page, holds the license texts.

To build the runtime with a changed library, build PHP by its Windows steps at
https://github.com/php/php-sdk-binary-tools, with the library's archive from here in place of the
one PHP downloads. FrankenPHP's .github/workflows/windows.yaml then links it.
"""

BOTH = """The sources of the runtimes Tabularr's Windows and macOS builds take from FrankenPHP {frankenphp}.

  Windows  {windows}
  macOS    {macos}

Both are FrankenPHP's own release files, unchanged. SOURCES.json names the license of each file in
sources/, the runtime that links it, and the address it came from. THIRD-PARTY-NOTICES.txt, beside
this archive on the release page, holds the license texts.

To build the macOS runtime with a changed library, unpack FrankenPHP's and StaticPHP's archives,
point the library's source in StaticPHP's config/pkg/lib folder at the changed one, and run
FrankenPHP's build-static.sh. StaticPHP downloads the libraries that are not here, which are under
licenses that ask for no sources. THIRD-PARTY-NOTICES.txt lists each one with its version.

To build the Windows runtime with a changed library, build PHP by its Windows steps at
https://github.com/php/php-sdk-binary-tools, with the library's archive from here in place of the
one PHP downloads. FrankenPHP's .github/workflows/windows.yaml then links it.
"""


def refuse(message):
    sys.exit("runtime-sources: " + message)


def sha256(data):
    return hashlib.sha256(data).hexdigest()


def fetch(entry, cache):
    """The pinned bytes of one source, from the cache or the first address that serves them."""
    kept = cache / entry["file"]
    if kept.is_file() and sha256(kept.read_bytes()) == entry["sha256"]:
        return kept.read_bytes()
    said = []
    for url in [entry["url"], *entry.get("mirrors", [])]:
        try:
            with urllib.request.urlopen(url, timeout=120) as answer:
                data = answer.read()
        except (urllib.error.URLError, OSError) as problem:
            said.append("%s: %s" % (url, problem))
            continue
        if sha256(data) == entry["sha256"]:
            cache.mkdir(parents=True, exist_ok=True)
            kept.write_bytes(data)
            return data
        said.append("%s: sha256 %s" % (url, sha256(data)))
    refuse("%s is not the pinned file.\n  expected sha256 %s\n  %s" % (entry["file"], entry["sha256"], "\n  ".join(said)))


def build(listed, pin, cache, runtime):
    """The archive's bytes for one macOS runtime, the same on every machine."""
    stem = listed["archives"][runtime]["name"].removesuffix(".tar")
    sources = [entry for entry in listed["sources"] if runtime == "macos-upstream" or "windows" in entry["linked_by"]]
    if runtime == "macos-built":
        sources = [{**entry, "linked_by": ["windows"]} for entry in sources]
    entries = {
        "README.txt": (BOTH if runtime == "macos-upstream" else WINDOWS).format(
            frankenphp=pin["version"], windows=pin["windows"]["published_as"], macos="frankenphp-%s-mac-arm64" % pin["version"]
        ).encode(),
        "SOURCES.json": (json.dumps({"sources": sources}, indent=4) + "\n").encode(),
    }
    for entry in sources:
        entries["sources/" + entry["file"]] = fetch(entry, cache)
    out = io.BytesIO()
    with tarfile.open(fileobj=out, mode="w", format=tarfile.USTAR_FORMAT) as tar:
        for name in sorted(entries):
            member = tarfile.TarInfo(stem + "/" + name)
            member.size = len(entries[name])
            member.mode = 0o644
            tar.addfile(member, io.BytesIO(entries[name]))
    return out.getvalue()


def main(arguments):
    if arguments not in ([], ["--pin"]):
        refuse("usage: python deploy/notices/runtime-sources.py [--pin]")
    listed = json.loads(LIST.read_text(encoding="utf-8"))
    pin = json.loads(PIN.read_text(encoding="utf-8"))
    if listed["frankenphp"] != pin["version"]:
        refuse("%s lists the sources of FrankenPHP %s, and %s pins %s." % (LIST, listed["frankenphp"], PIN, pin["version"]))
    if arguments == ["--pin"]:
        for runtime, archive in listed["archives"].items():
            archive["sha256"] = sha256(build(listed, pin, DIST / "cache", runtime))
        LIST.write_bytes((json.dumps(listed, indent=4) + "\n").encode())
    runtime = "macos-built" if "build" in pin["macos"] else "macos-upstream"
    data = build(listed, pin, DIST / "cache", runtime)
    wanted = listed["archives"][runtime]
    if sha256(data) != wanted["sha256"]:
        refuse("the archive is not the pinned one.\n  expected sha256 %s\n  actual   sha256 %s" % (wanted["sha256"], sha256(data)))
    archive = DIST / wanted["name"]
    archive.write_bytes(data)
    print("%s, %.1f MB, sha256 %s" % (archive, len(data) / 1e6, sha256(data)))


if __name__ == "__main__":
    main(sys.argv[1:])
