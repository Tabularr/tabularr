#!/usr/bin/env python3
"""Pins the macOS runtime this project built, in place of FrankenPHP's release.

    python deploy/macos/pin-runtime.py deploy/macos/dist/frankenphp-mac-arm64

It takes the file deploy/macos/build-frankenphp.sh wrote, with its .inputs and its sources archive
beside it, and refuses one of another recipe or one deploy/macos/check-runtime.php refuses. It changes
the macos entry of deploy/frankenphp.json. From that it runs the notices build, which prints the
section of the runtime the pin names, writes the sources archive of the Windows runtime alone, and puts
the new SHA-256 into MacosPayloadTest, which holds every input of the server bundle's signature.
`git checkout` of the changed files goes back.
"""

import hashlib
import json
import pathlib
import subprocess
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent.parent
PIN = ROOT / "deploy" / "frankenphp.json"
SIGNATURE_TEST = ROOT / "tests" / "Unit" / "Deployment" / "MacosPayloadTest.php"
# The files deploy/macos/build-frankenphp.sh hashes into .inputs, in its order.
INPUTS = (
    "deploy/linux/frankenphp-build.json",
    "deploy/macos/frankenphp-build.json",
    "composer.json",
    "deploy/macos/build-frankenphp.sh",
    "deploy/linux/frankenphp-build.php",
    "deploy/macos/check-runtime.php",
    "deploy/linux/php-pcntl-signal-thread.patch",
)


def refuse(message):
    sys.exit("pin-runtime: " + message)


def sha256(path):
    digest = hashlib.sha256()
    with open(path, "rb") as file:
        while chunk := file.read(1 << 20):
            digest.update(chunk)
    return digest.hexdigest()


def run(*command):
    if subprocess.run(command, cwd=ROOT).returncode != 0:
        refuse("%s failed, see above" % " ".join(command))


def pinned(pin, binary, sources):
    """The macos entry for a built runtime."""
    version = pin["version"]
    return {
        "asset": "frankenphp-mac-arm64",
        "build": "deploy/macos/frankenphp-build.json",
        "published_as": "frankenphp-%s-tabularr-mac-arm64" % version,
        "sha256": sha256(binary),
        "sources": sources.name,
        "sources_sha256": sha256(sources),
        "php": pin["linux-x86_64"]["php"],
    }


def main(arguments):
    if len(arguments) != 1:
        refuse("usage: python deploy/macos/pin-runtime.py <the built frankenphp-mac-arm64>")
    binary = pathlib.Path(arguments[0]).resolve()
    sources = binary.with_name(binary.name + "-sources.tar")
    inputs = binary.with_name(binary.name + ".inputs")
    for file in (binary, sources, inputs):
        if not file.is_file():
            refuse("there is no %s" % file)
    wanted = hashlib.sha256(b"".join((ROOT / name).read_bytes() for name in INPUTS)).hexdigest()
    if inputs.read_text(encoding="utf-8").strip() != wanted:
        refuse("%s was built from another recipe than this checkout's. Build it again, or pin it from the commit it was built from" % binary)
    run("php", "deploy/macos/check-runtime.php", "--binary=%s" % binary)

    pin = json.loads(PIN.read_text(encoding="utf-8"))
    # A pin that waits for a Mac's build holds `pending` in place of a SHA-256, and the signature
    # test holds the word pending for it. The test also names the word where it reads the pin, so
    # the value it expects is found by the arrow before it.
    before = "=> '%s'," % pin["macos"].get("sha256", "pending")
    pin["macos"] = pinned(pin, binary, sources)
    PIN.write_bytes((json.dumps(pin, indent=4) + "\n").encode())
    test = SIGNATURE_TEST.read_bytes().decode()
    if test.count(before) != 1:
        refuse("%s does not hold the SHA-256 the pin had once" % SIGNATURE_TEST)
    SIGNATURE_TEST.write_bytes(test.replace(before, "=> '%s'," % pin["macos"]["sha256"]).encode())
    run(sys.executable, "deploy/notices/build.py", "collect-go")
    run(sys.executable, "deploy/notices/build.py", "build")
    run(sys.executable, "deploy/notices/runtime-sources.py")
    print("deploy/frankenphp.json pins %s, sha256 %s" % (binary, pin["macos"]["sha256"]))


if __name__ == "__main__":
    main(sys.argv[1:])
