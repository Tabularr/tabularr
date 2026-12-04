#!/usr/bin/env python3
"""Compare the package repository on the web host with the folder that was uploaded.

    python3 deploy/repository/check_live.py --output ~/tabularr-repository

It reads every index from the host as apt, dnf, and zypper would ask for it and compares the bytes
with `public/`. A package is compared by its size, or by every byte with `--full`. It names a
cache that answered, because an index a cache kept may be older than the packages beside it.

Exit codes: 0 the host serves what was uploaded, 1 something differs.
"""
import argparse
import hashlib
import json
import pathlib
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

BASE_URL = "https://packages.tabularr.com"
CLIENTS = {
    "apt": "Debian APT-HTTP/1.3 (2.6.1)",
    "dnf": "libdnf (Rocky Linux 8.10; generic; Linux.x86_64)",
    "zypper": "ZYpp 17.38.5 (curl 8.14.1)",
}
# Hostinger answers 429 to an address that reads about 60 of these in a minute, for up to half an
# hour and more. No client asks for one, and the check reads each of them once.
LIMITED_NAMES = (".gz", ".xz")
LIMITED_GAP_SECONDS = 1.5
LIMITED_WAIT_SECONDS = 60
LIMITED_WAITS = 10
CACHE_HEADERS = ("x-hcdn-cache-status", "cf-cache-status", "x-cache")


def client_for(path):
    """The client that asks for a file. The setup files are asked for by wget and curl as well."""
    if path.startswith("apt/"):
        return ("apt",)
    if path.startswith("rpm/"):
        return ("dnf", "zypper")
    return tuple(CLIENTS)


def fetch(url, agent, method="GET"):
    request = urllib.request.Request(url, headers={"User-Agent": agent, "Accept-Encoding": "identity"}, method=method)
    if url.endswith(LIMITED_NAMES):
        time.sleep(LIMITED_GAP_SECONDS)
    for waits in range(LIMITED_WAITS + 1):
        try:
            with urllib.request.urlopen(request, timeout=120) as response:
                return dict((name.lower(), value) for name, value in response.headers.items()), response.read()
        except urllib.error.HTTPError as error:
            if error.code != 429 or waits == LIMITED_WAITS:
                raise
            print(f"[repository] the host limits this address, so the check waits {LIMITED_WAIT_SECONDS} s", flush=True)
            time.sleep(LIMITED_WAIT_SECONDS)
    raise AssertionError("the last wait raises")


def served_by_cache(headers):
    for name in CACHE_HEADERS:
        if headers.get(name, "").upper().startswith(("HIT", "STALE", "UPDATING")):
            return f"{name}: {headers[name]}"
    return ""


def withdrawn(public):
    """The packages a withdrawal took out, which the host must not serve any more."""
    versions = json.loads((public / "published.json").read_text("utf-8"))["versions"].values()
    return sorted(file["path"] for entry in versions if entry.get("withdrawn") for file in entry["files"].values())


def check(base_url, public, full):
    """The problems found, as one line each, and how many files were compared."""
    problems, compared, cached = [], 0, set()
    never_named = {".htaccess"}
    for file in sorted(path for path in public.rglob("*") if path.is_file()):
        path = file.relative_to(public).as_posix()
        if path in never_named:
            continue
        package = path.endswith((".deb", ".rpm"))
        url = f"{base_url}/{urllib.parse.quote(path)}"
        for client in client_for(path):
            try:
                headers, body = fetch(url, CLIENTS[client], "HEAD" if package and not full else "GET")
            except urllib.error.HTTPError as error:
                problems.append(f"{path} answers {error.code} to {client}")
                continue
            except OSError as error:
                problems.append(f"{path} cannot be read as {client}: {error}")
                continue
            compared += 1
            if package and not full:
                if headers.get("content-length") != str(file.stat().st_size):
                    problems.append(f"{path} is {headers.get('content-length')} bytes on the host and {file.stat().st_size} here")
            elif hashlib.sha256(body).digest() != hashlib.sha256(file.read_bytes()).digest():
                problems.append(f"{path} has other bytes on the host, read as {client}")
            if not package and "no-store" in headers.get("cache-control", "") and served_by_cache(headers):
                problems.append(f"{path} came from a cache although its header forbids one ({served_by_cache(headers)})")
            if any(name in headers for name in CACHE_HEADERS):
                cached.add(headers.get("server", "a cache"))
    for path in withdrawn(public):
        try:
            fetch(f"{base_url}/{urllib.parse.quote(path)}", CLIENTS["apt"], "HEAD")
            problems.append(f"{path} was withdrawn and is still on the host. Delete it there")
        except urllib.error.HTTPError as error:
            compared += 1
            if error.code not in (404, 410):
                problems.append(f"{path} was withdrawn, and the host answers {error.code}")
        except OSError as error:
            problems.append(f"{path} cannot be read: {error}")
    return problems, compared, sorted(cached)


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--output", required=True, help="the folder that holds public/")
    parser.add_argument("--base-url", default=BASE_URL)
    parser.add_argument("--full", action="store_true", help="download every package and compare every byte")
    arguments = parser.parse_args()
    public = pathlib.Path(arguments.output).expanduser().resolve() / "public"
    if not (public / "published.json").is_file():
        sys.exit(f"[repository] {public} holds no repository")
    problems, compared, caches = check(arguments.base_url, public, arguments.full)
    for problem in problems:
        print(f"[repository] {problem}")
    for cache in caches:
        print(f"[repository] note: {cache} stands in front of the host. See docs/PACKAGING.md \"A cache in front of the host\"")
    if problems:
        sys.exit(f"[repository] {len(problems)} of {compared} reads differ from what was uploaded")
    versions = json.loads((public / "published.json").read_text("utf-8"))["versions"]
    print(f"[repository] the host serves what was uploaded, {compared} reads, {len(versions)} versions on record")


if __name__ == "__main__":
    main()
