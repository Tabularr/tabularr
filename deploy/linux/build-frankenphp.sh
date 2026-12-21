#!/usr/bin/env bash
#
# Builds the Linux FrankenPHP for this machine's architecture, x86_64 or aarch64, with only
# the extensions composer.json declares. Every Linux package and the amd64 image bundle the
# x86_64 runtime, and the arm64 image the aarch64 one.
#
# The recipe is deploy/linux/frankenphp-build.json. It pins FrankenPHP's source by commit,
# static-php-cli by commit, the builder image by digest, PHP, Caddy and its modules by version,
# and every library source by URL and SHA-256. deploy/linux/frankenphp-build.php runs inside
# the builder image, fetches each input by its pin, refuses one that differs, runs FrankenPHP's
# own static build offline and checks the binary. docs/PACKAGING.md "The runtime" describes it.
#
# Usage:
#   deploy/linux/build-frankenphp.sh [--output DIR] [--work DIR]
#   deploy/linux/build-frankenphp.sh --test [--output DIR] [--work DIR]
#   deploy/linux/build-frankenphp.sh --lock [--output DIR] [--work DIR]
#
# It writes DIR/frankenphp-linux-<arch>, by default deploy/linux/dist/, with a .build.json
# record and a .inputs file naming what it was built from, and
# DIR/frankenphp-linux-<arch>-sources.tar, every source the binary is built from, which a
# release publishes beside it because the runtime links LGPL libraries statically. <arch> is
# `uname -m`. A later run with the same recipe and composer.json keeps both files. --lock lets
# static-php-cli resolve the library sources, builds with them and writes DIR/sources.lock.json,
# the recipe's `sources` block for a reviewed change. It reuses what WORK/build/downloads
# already holds, so empty that folder to resolve every source anew. --test adds the recipe's
# test_extensions, which PHPUnit needs, and writes DIR/frankenphp-linux-<arch>-test for running
# the test suite on the runtime. No package takes it.
#
# The work folder holds the sources and the build tree, about 6 GB, and is kept between runs.
# It needs Podman and root, as deploy/linux/build-desktop.sh does. A build takes about 20
# minutes on 32 cores.

set -euo pipefail

OUTPUT_DIR=""
WORK_DIR="/var/tmp/tabularr-frankenphp-build"
MODE="build"

while [ $# -gt 0 ]; do
    case "$1" in
    --output)
        OUTPUT_DIR="$2"
        shift 2
        ;;
    --work)
        WORK_DIR="$2"
        shift 2
        ;;
    --lock)
        MODE="lock"
        shift
        ;;
    --test)
        MODE="test"
        shift
        ;;
    *)
        echo "unknown argument: $1" >&2
        exit 2
        ;;
    esac
done

LINUX_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_ROOT="$(cd "$LINUX_DIR/../.." && pwd)"
OUTPUT_DIR="${OUTPUT_DIR:-$LINUX_DIR/dist}"
RECIPE="$LINUX_DIR/frankenphp-build.json"

log() { echo "[build-frankenphp] $*" >&2; }
die() {
    echo "[build-frankenphp] error: $*" >&2
    exit 1
}

command -v podman >/dev/null || die "podman not found (apt-get install podman)"
[ "$(id -u)" -eq 0 ] || die "run this as root, for rootful Podman"

# The builder image is an index with both architectures, and Podman pulls this machine's.
ARCH="$(uname -m)"
case "$ARCH" in
x86_64) LOADER="ld-linux-x86-64.so.2" ;;
aarch64) LOADER="ld-linux-aarch64.so.1" ;;
*) die "the recipe builds an x86_64 or an aarch64 runtime, and this machine is $ARCH" ;;
esac

IMAGE="$(sed -n 's/^ *"builder_image": "\(.*\)",$/\1/p' "$RECIPE")"
case "$IMAGE" in
*@sha256:*) ;;
*) die "$RECIPE names no builder image by digest" ;;
esac

mkdir -p "$OUTPUT_DIR" "$WORK_DIR"
OUTPUT="$OUTPUT_DIR/frankenphp-linux-$ARCH"
[ "$MODE" = "test" ] && OUTPUT="$OUTPUT-test"

# The recipe, composer.json, both scripts and the PHP patch are what the file is built from, so
# a change to any of them builds again.
INPUTS="$(cat "$RECIPE" "$APP_ROOT/composer.json" "$LINUX_DIR/build-frankenphp.sh" "$LINUX_DIR/frankenphp-build.php" "$LINUX_DIR/php-proc-open-posix-spawn.patch" "$LINUX_DIR/php-pcntl-signal-thread.patch" | sha256sum | cut -c1-64)"
SOURCES_TAR="$OUTPUT_DIR/frankenphp-linux-$ARCH-sources.tar"
if [ "$MODE" != "lock" ] && [ -x "$OUTPUT" ] && [ "$(cat "$OUTPUT.inputs" 2>/dev/null)" = "$INPUTS" ]     && { [ "$MODE" = "test" ] || [ -s "$SOURCES_TAR" ]; }; then
    log "kept $OUTPUT, built from the same recipe"
    exit 0
fi
rm -f "$OUTPUT.inputs"

log "pulling $IMAGE"
podman pull --quiet "$IMAGE" >/dev/null || die "the builder image did not pull"

# Host networking, for the reason build-desktop.sh gives: WSL's resolver is not reachable from
# Podman's own network namespace. The repository is mounted read-only, so the build writes
# only to the work and output folders.
log "running the $MODE in the builder image, logging to $WORK_DIR/build/log"
podman run --rm --network host --ulimit nofile=8192:8192 \
    --volume "$APP_ROOT:/src:ro" \
    --volume "$WORK_DIR:/work" \
    --volume "$OUTPUT_DIR:/out" \
    "$IMAGE" php /src/deploy/linux/frankenphp-build.php "$MODE" --src=/src --work=/work --out=/out \
    || die "the $MODE failed in the builder image - see above, and $WORK_DIR/build/log"

# The runtime links only glibc and libgcc_s, as upstream's release does, and needs no glibc
# newer than the builder image's 2.28. A library outside this set would have to be installed
# on every machine the packages reach. The builder image has no objdump, so this runs here.
ALLOWED_NEEDED="$LOADER libc.so.6 libdl.so.2 libgcc_s.so.1 libm.so.6 libpthread.so.0 libresolv.so.2 librt.so.1 libutil.so.1"
command -v objdump >/dev/null || die "objdump not found (apt-get install binutils)"
for needed in $(objdump -p "$OUTPUT" | awk '/NEEDED/ {print $2}'); do
    case " $ALLOWED_NEEDED " in
    *" $needed "*) ;;
    *)
        rm -f "$OUTPUT"
        die "the runtime links $needed, which the packages do not install"
        ;;
    esac
done
# glibc for aarch64 begins at 2.17, so the newest version an aarch64 runtime names can be
# older than 2.28. The check refuses only a newer one.
GLIBC_FLOOR="$(objdump -T "$OUTPUT" | grep -o 'GLIBC_[0-9.]*' | sort -uV | tail -1)"
if [ -z "$GLIBC_FLOOR" ] || [ "$(printf '%s\n' "$GLIBC_FLOOR" GLIBC_2.28 | sort -V | tail -1)" != "GLIBC_2.28" ]; then
    rm -f "$OUTPUT"
    die "the runtime needs ${GLIBC_FLOOR:-no versioned glibc}, and the packages promise glibc 2.28"
fi

if [ "$MODE" != "lock" ]; then
    printf '%s\n' "$INPUTS" > "$OUTPUT.inputs"
    log "built $OUTPUT ($(du -h "$OUTPUT" | cut -f1)), sha256 $(sha256sum "$OUTPUT" | cut -c1-64)"
    [ "$MODE" = "test" ] || log "kept its sources in $SOURCES_TAR ($(du -h "$SOURCES_TAR" | cut -f1)), sha256 $(sha256sum "$SOURCES_TAR" | cut -c1-64)"
fi
