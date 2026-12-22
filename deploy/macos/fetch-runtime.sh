#!/usr/bin/env bash
#
# Prints the path of the macOS runtime deploy/frankenphp.json pins, downloading it first when
# deploy/macos/build-cache does not hold it.
#
# FrankenPHP builds its newest release again each night under the same tag, so the file there can
# stop being the pinned one. The website keeps a copy of every pinned runtime under its SHA-256,
# at https://tabularr.com/runtime/<sha256>/<file>, and that address is asked second, so every
# commit can be built whether or not a release was cut. A release of Tabularr publishes the pinned
# file beside its packages, under the tag of the version this checkout is, and that address is
# asked third. When none serves the pinned file, it exits 1 and names what each one answered.
# TABULARR_RUNTIME_URL names another folder of the website's copies, such as a copy on this computer.
#
# A pin that names a `build` is of the runtime deploy/macos/build-frankenphp.sh builds. Then
# deploy/macos/dist is looked in first, and upstream is never asked.
#
# Usage:
#   deploy/macos/fetch-runtime.sh [--root DIR]
#
# --root names another checkout, which the tests use. Log lines go to stderr.

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
if [ "${1:-}" = "--root" ]; then
    ROOT="$2"
    shift 2
fi
if [ $# -gt 0 ]; then
    echo "unknown argument: $1" >&2
    exit 2
fi

log() { echo "[fetch-runtime] $*" >&2; }
die() {
    echo "[fetch-runtime] error: $*" >&2
    exit 1
}

# A field of the macos entry. Every field of the pin has a line of its own.
pin_field() {
    sed -n '/"macos": {/,/}/s/^ *"'"$1"'": "\([^"]*\)",\{0,1\}$/\1/p' "$ROOT/deploy/frankenphp.json"
}

# A string constant of App\Core\AppVersion.
constant() {
    sed -n "s/^ *public const string $1 *= '\([^']*\)';\$/\1/p" "$ROOT/src/Core/AppVersion.php"
}

digest() {
    if command -v sha256sum >/dev/null; then sha256sum < "$1" | cut -d' ' -f1; else shasum -a 256 < "$1" | cut -d' ' -f1; fi
}

ASSET="$(pin_field asset)"
NAME="$(pin_field published_as)"
EXPECTED="$(pin_field sha256)"
BUILD="$(pin_field build)"
UPSTREAM="$(sed -n 's/^ *"release": "\(.*\)\/releases\/tag\/\([^"]*\)",$/\1\/releases\/download\/\2/p' "$ROOT/deploy/frankenphp.json")"
RELEASE="$(constant VERSION)"
CHANNEL="$(constant CHANNEL)"
REPOSITORY="$(constant REPOSITORY_URL)"
WEBSITE="${TABULARR_RUNTIME_URL:-$(constant WEBSITE)/runtime}"
[ -n "$CHANNEL" ] && RELEASE="$RELEASE-$CHANNEL"

# A pin that waits for a Mac's build names no file, and says why, so the fetch asks nobody.
PENDING="$(pin_field pending)"
VERSION="$(sed -n 's/^ *"version": "\([^"]*\)",$/\1/p' "$ROOT/deploy/frankenphp.json" | head -n 1)"
[ -z "$PENDING" ] || die "deploy/frankenphp.json pins no macOS runtime for FrankenPHP $VERSION yet. $PENDING"
[[ "$EXPECTED" =~ ^[0-9a-f]{64}$ && "$NAME" =~ ^[A-Za-z0-9._-]+$ ]] || die "deploy/frankenphp.json pins no macOS runtime"
[ -n "$ASSET" ] && [ -n "$UPSTREAM" ] || die "deploy/frankenphp.json names no FrankenPHP release"
[ -n "$RELEASE" ] && [ -n "$REPOSITORY" ] && [ "$WEBSITE" != /runtime ] || die "src/Core/AppVersion.php names no release or no website"

CACHE="$ROOT/deploy/macos/build-cache"
RUNTIME="$CACHE/$NAME"
if [ -f "$RUNTIME" ] && [ "$(digest "$RUNTIME")" = "$EXPECTED" ]; then
    log "taking $NAME from $CACHE"
    printf '%s\n' "$RUNTIME"
    exit 0
fi

if [ -n "$BUILD" ] && [ -f "$ROOT/deploy/macos/dist/$ASSET" ] && [ "$(digest "$ROOT/deploy/macos/dist/$ASSET")" = "$EXPECTED" ]; then
    log "keeping deploy/macos/dist/$ASSET as $NAME"
    mkdir -p "$CACHE"
    cp "$ROOT/deploy/macos/dist/$ASSET" "$RUNTIME"
    printf '%s\n' "$RUNTIME"
    exit 0
fi

URLS=("${WEBSITE%/}/$EXPECTED/$NAME" "$REPOSITORY/releases/download/v$RELEASE/$NAME")
[ -n "$BUILD" ] || URLS=("$UPSTREAM/$ASSET" "${URLS[@]}")
mkdir -p "$CACHE"
PART="$RUNTIME.part"
trap 'rm -f "$PART"' EXIT
SAID=""
for url in "${URLS[@]}"; do
    log "downloading $url"
    # curl's last line on stderr is its reason, such as a 404 or a name that does not resolve, which the
    # error repeats, because "could not be read" alone does not say which of them to put right.
    if ! reason="$(curl -fsSL --retry 3 -o "$PART" "$url" 2>&1 | tail -n 1)"; then
        answer="$url could not be read: ${reason:-curl gave no reason}"
    else
        actual="$(digest "$PART")"
        if [ "$actual" = "$EXPECTED" ]; then
            mv "$PART" "$RUNTIME"
            log "it is the pinned file (sha256 $actual)"
            printf '%s\n' "$RUNTIME"
            exit 0
        fi
        answer="$url is another file (sha256 $actual)"
    fi
    log "$answer"
    SAID="$SAID
  $answer"
done

die "the macOS runtime deploy/frankenphp.json pins could not be downloaded (expected sha256 $EXPECTED).$SAID
Pass --macos-frankenphp with a copy of it${BUILD:+, build it on a Mac with deploy/macos/build-frankenphp.sh}, or move the pin as docs/PACKAGING.md \"Re-pinning a replaced asset\" describes."
