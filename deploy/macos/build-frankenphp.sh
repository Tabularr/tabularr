#!/usr/bin/env bash
#
# Builds the macOS FrankenPHP for Apple silicon with only the extensions composer.json declares,
# beside the Linux runtimes deploy/linux/build-frankenphp.sh builds.
#
# The recipe is deploy/linux/frankenphp-build.json with what deploy/macos/frankenphp-build.json
# changes: the libraries, Go's toolchain, and the macOS it is built for. deploy/linux/frankenphp-build.php
# fetches every input by its pin, refuses one that differs, and runs FrankenPHP's own static build
# offline. deploy/macos/check-runtime.php then refuses a file the recipe did not mean.
# docs/PACKAGING.md "The macOS build" describes it.
#
# Usage, on a Mac with Apple silicon:
#   deploy/macos/build-frankenphp.sh [--output DIR] [--twice]
#
# It writes DIR/frankenphp-mac-arm64, by default deploy/macos/dist/, with a .build.json record, a
# .toolchain.txt of the Mac and its tools, a .inputs file, and DIR/frankenphp-mac-arm64-sources.tar,
# the sources a release publishes beside it. A later run with the same inputs keeps them. --twice
# builds again from nothing and compares the two files, which the pin rests on.
#
# It needs Apple's command line tools and Homebrew with the packages below. Each build takes about
# 30 to 50 minutes on 8 cores, and the work folder about 15 GB. The folder is always the same one,
# because its path is compiled into the runtime.

set -euo pipefail

WORK_DIR="/private/var/tmp/tabularr-frankenphp-build"
BREW_PACKAGES="autoconf automake bison cmake gnu-tar gperf libtool php pkgconf re2c xz"
FREE_GB=20

OUTPUT_DIR=""
TWICE=0
while [ $# -gt 0 ]; do
    case "$1" in
    --output)
        OUTPUT_DIR="$2"
        shift 2
        ;;
    --twice)
        TWICE=1
        shift
        ;;
    *)
        echo "unknown argument: $1" >&2
        exit 2
        ;;
    esac
done

MACOS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
APP_ROOT="$(cd "$MACOS_DIR/../.." && pwd -P)"
OUTPUT_DIR="${OUTPUT_DIR:-$MACOS_DIR/dist}"
NAME="frankenphp-mac-arm64"

log() { echo "[build-frankenphp] $*" >&2; }
die() {
    echo "[build-frankenphp] error: $*" >&2
    exit 1
}

# The macOS SDK's version, for the toolchain record. xcrun is asked for the macOS SDK by name,
# because on macOS 27.2 a plain `xcrun --show-sdk-version` answered "unable to lookup item
# 'SDKVersion'". When xcrun names no version, it is read from the SDK's SDKSettings.json, at the
# path xcrun names or in the folder of the command line tools, and the record says unknown when
# neither has one.
sdk_version() {
    local version sdk
    version="$(xcrun --sdk macosx --show-sdk-version 2>/dev/null || true)"
    if [ -n "$version" ]; then
        echo "$version"
        return
    fi
    for sdk in "$(xcrun --sdk macosx --show-sdk-path 2>/dev/null || true)" "$(xcode-select -p 2>/dev/null || true)/SDKs/MacOSX.sdk"; do
        if [ -n "$sdk" ] && [ -f "$sdk/SDKSettings.json" ]; then
            version="$(php -r '$s = json_decode((string) file_get_contents($argv[1]), true); echo is_array($s) && is_string($s["Version"] ?? null) ? $s["Version"] : "";' "$sdk/SDKSettings.json" 2>/dev/null || true)"
            if [ -n "$version" ]; then
                echo "$version"
                return
            fi
        fi
    done
    echo "unknown"
}

[ "$(uname -s) $(uname -m)" = "Darwin arm64" ] || die "this script runs on a Mac with Apple silicon"
xcrun --find clang >/dev/null 2>&1 || die "Apple's command line tools are missing (xcode-select --install)"
BREW="/opt/homebrew/bin/brew"
[ -x "$BREW" ] || die "Homebrew is not at /opt/homebrew (https://brew.sh)"
MISSING=""
for package in $BREW_PACKAGES; do
    "$BREW" list --formula "$package" >/dev/null 2>&1 || MISSING="$MISSING $package"
done
[ -z "$MISSING" ] || die "Homebrew lacks:$MISSING. Run: brew install$MISSING"
mkdir -p "$OUTPUT_DIR" "$WORK_DIR"
FREE="$(df -g "$WORK_DIR" | awk 'NR == 2 { print $4 }')"
[ "$FREE" -ge "$FREE_GB" ] || die "$WORK_DIR has $FREE GB free, and a build takes up to $FREE_GB"

# Nothing of the caller's environment reaches a compiler. Homebrew's own bison and yacc come before
# Apple's old ones, and GNU libtool is there as glibtoolize.
export PATH="/opt/homebrew/opt/bison/bin:/opt/homebrew/bin:/usr/bin:/bin:/usr/sbin:/sbin"
unset CFLAGS CXXFLAGS CPPFLAGS LDFLAGS LIBS CPATH C_INCLUDE_PATH LIBRARY_PATH SDKROOT PKG_CONFIG_PATH MACOSX_DEPLOYMENT_TARGET CC CXX AR LD GOFLAGS GOPATH GOROOT DYLD_LIBRARY_PATH
export HOMEBREW_NO_AUTO_UPDATE=1

OUTPUT="$OUTPUT_DIR/$NAME"
SOURCES_TAR="$OUTPUT-sources.tar"
INPUTS="$(cat "$APP_ROOT/deploy/linux/frankenphp-build.json" "$MACOS_DIR/frankenphp-build.json" "$APP_ROOT/composer.json" "$MACOS_DIR/build-frankenphp.sh" "$APP_ROOT/deploy/linux/frankenphp-build.php" "$MACOS_DIR/check-runtime.php" "$APP_ROOT/deploy/linux/php-pcntl-signal-thread.patch" | shasum -a 256 | cut -c1-64)"

build() {
    rm -f "$OUTPUT.inputs"
    log "building, with the log in $WORK_DIR/build/log"
    php "$APP_ROOT/deploy/linux/frankenphp-build.php" build "--src=$APP_ROOT" "--work=$WORK_DIR" "--out=$OUTPUT_DIR" ||
        die "the build failed, see above and $WORK_DIR/build/log"
    if ! php "$MACOS_DIR/check-runtime.php" "--binary=$OUTPUT" >&2; then
        mv "$OUTPUT" "$OUTPUT.refused"
        die "the runtime is refused, see above. It is kept as $OUTPUT.refused"
    fi
    codesign --verify --strict "$OUTPUT" || die "the runtime's ad hoc signature does not verify"
    printf '%s\n' "$INPUTS" > "$OUTPUT.inputs"
}

if [ -x "$OUTPUT" ] && [ -s "$SOURCES_TAR" ] && [ "$(cat "$OUTPUT.inputs" 2>/dev/null)" = "$INPUTS" ]; then
    log "kept $OUTPUT, built from the same recipe"
else
    build
    {
        sw_vers
        uname -mr
        sysctl -n machdep.cpu.brand_string hw.ncpu
        xcode-select -p
        clang --version
        ld -version_details 2>/dev/null || ld -v 2>&1 || true
        echo "SDK $(sdk_version)"
        "$BREW" list --versions $BREW_PACKAGES
    } > "$OUTPUT.toolchain.txt"
fi

if [ "$TWICE" = 1 ]; then
    FIRST="$OUTPUT.first"
    mv "$OUTPUT" "$FIRST"
    mv "$SOURCES_TAR" "$FIRST-sources.tar"
    # The downloads stay, which every build compares with their pins, and all that was built goes.
    # Go leaves its module cache in the package root read-only, so it is made writable first.
    [ ! -d "$WORK_DIR/build/pkgroot" ] || chmod -R u+w "$WORK_DIR/build/pkgroot"
    rm -rf "$WORK_DIR/build/buildroot" "$WORK_DIR/build/source" "$WORK_DIR/build/pkgroot" "$WORK_DIR/frankenphp" "$WORK_DIR/static-php-cli"
    log "building a second time"
    build
    cmp "$SOURCES_TAR" "$FIRST-sources.tar" >/dev/null && log "the two sources archives are the same bytes" || log "the two sources archives differ"
    SAME=0
    php "$MACOS_DIR/check-runtime.php" "--binary=$FIRST" "--compare=$OUTPUT" >&2 || SAME=$?
    case "$SAME" in
    0) log "two builds of the recipe gave the same bytes" ;;
    3) log "two builds differ in their UUID and signature alone. docs/PACKAGING.md \"The macOS build\" says what the pin then rests on" ;;
    *) die "two builds of the recipe differ, see above. Both are kept, the first as $FIRST" ;;
    esac
fi

log "built $OUTPUT ($(du -h "$OUTPUT" | cut -f1)), sha256 $(shasum -a 256 "$OUTPUT" | cut -c1-64)"
log "kept its sources in $SOURCES_TAR ($(du -h "$SOURCES_TAR" | cut -f1)), sha256 $(shasum -a 256 "$SOURCES_TAR" | cut -c1-64)"
