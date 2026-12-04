#!/usr/bin/env bash
#
# Builds the Linux desktop binary, tabularr-desktop, in a debian:12 container.
#
# The binary links the glibc of the system it is compiled on. The WSL build rig runs Debian 13
# with glibc 2.41, and a binary built there does not start on Debian 12, which has 2.36. The
# container is debian:12, so the binary starts on Debian 12 and every newer distribution.
# docs/DESKTOP.md "Linux" records the choice.
#
# Usage:
#   deploy/linux/build-desktop.sh [--output DIR]
#
# It writes DIR/tabularr-desktop, by default deploy/linux/dist/tabularr-desktop.
# deploy/debian/build-deb.sh and deploy/rpm/build-rpm.sh take that path as --desktop-binary,
# and deploy/build.ps1 runs this script before either of them.
#
# It needs Podman and root. Rootful Podman needs no subordinate id ranges on the build rig.
# The image is deploy/linux/desktop-build.Containerfile. The cargo registry and the target
# directory live in named volumes, so a rebuild compiles this crate and not its dependencies.

set -euo pipefail

OUTPUT_DIR=""

while [ $# -gt 0 ]; do
    case "$1" in
    --output)
        OUTPUT_DIR="$2"
        shift 2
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

IMAGE="tabularr-desktop-build:debian12"
BINARY_NAME="tabularr-desktop"

# The newest glibc symbol version the binary may require. Debian 12 ships 2.36, and a binary
# needing a later one fails to start there with a symbol error rather than an install error.
GLIBC_FLOOR="2.36"

log() { echo "[build-desktop] $*" >&2; }
die() {
    echo "[build-desktop] error: $*" >&2
    exit 1
}

command -v podman >/dev/null || die "podman not found (apt-get install podman)"
[ "$(id -u)" -eq 0 ] || die "run this as root, for rootful Podman"
[ -f "$APP_ROOT/desktop/Cargo.lock" ] || die "no desktop/Cargo.lock under $APP_ROOT"

# The compiler is the one desktop/rust-toolchain.toml pins, which the Windows and macOS builds
# read too. The image installs it, and the build names it in RUSTUP_TOOLCHAIN, which rustup puts
# ahead of the file, so the targets the file lists for the other systems are never downloaded here.
RUST_TOOLCHAIN="$(sed -n 's/^channel *= *"\([0-9][0-9.]*\)"$/\1/p' "$APP_ROOT/desktop/rust-toolchain.toml" 2>/dev/null || true)"
[ -n "$RUST_TOOLCHAIN" ] || die "desktop/rust-toolchain.toml names no channel of the form 1.2.3"

# Host networking, because WSL's resolver address is not reachable from Podman's own network
# namespace, and apt and crates.io then fail to resolve anything.
log "building the image $IMAGE with Rust $RUST_TOOLCHAIN"
podman build --quiet --network host --build-arg RUST_TOOLCHAIN="$RUST_TOOLCHAIN" --tag "$IMAGE" \
    --file "$LINUX_DIR/desktop-build.Containerfile" "$LINUX_DIR" >/dev/null \
    || die "the build image did not build"

mkdir -p "$OUTPUT_DIR"

# The source is copied into the container rather than built in place. tauri-build writes
# gen/schemas into the crate directory, and desktop/target on a Windows checkout holds the
# Windows build, which this must neither read nor overwrite.
#
# A warning in Tabularr's own crate stops the build. Code that only Windows calls warns only
# here, so this is where an unmarked one is caught. `cargo rustc` hands `-D warnings` to the
# crate itself and not to its dependencies, whose lints Cargo caps. The refusal is safe because
# desktop/rust-toolchain.toml pins the compiler, so a new Rust release cannot add a warning between
# two builds.
log "compiling desktop/ in $IMAGE"
podman run --rm --network host \
    --volume "$APP_ROOT/desktop:/src:ro" \
    --volume "$OUTPUT_DIR:/out" \
    --volume tabularr-desktop-registry:/usr/local/cargo/registry \
    --volume tabularr-desktop-target:/build/target \
    --env BINARY_NAME="$BINARY_NAME" \
    --env RUSTUP_TOOLCHAIN="$RUST_TOOLCHAIN" \
    "$IMAGE" bash -euo pipefail -c '
        mkdir -p /build/desktop
        ( cd /src && tar -cf - --exclude=./target . ) | ( cd /build/desktop && tar -xf - )
        cd /build/desktop
        CARGO_TARGET_DIR=/build/target cargo rustc --release --locked -- -D warnings
        install -m 0755 /build/target/release/TabularrShell "/out/$BINARY_NAME"
    ' || die "the crate did not compile in the container, or it warned - see above"

BINARY="$OUTPUT_DIR/$BINARY_NAME"
[ -x "$BINARY" ] || die "the build reported success but $BINARY is not there"

# The glibc floor is read off the binary rather than trusted from the image name, because a
# wrong base image builds without complaint and fails only on the user's machine.
NEEDED_GLIBC="$(objdump -T "$BINARY" | grep -oE 'GLIBC_[0-9.]+' | sed 's/GLIBC_//' | sort -Vu | tail -1)"
[ -n "$NEEDED_GLIBC" ] || die "objdump found no glibc symbol versions in $BINARY"
if [ "$(printf '%s\n%s\n' "$NEEDED_GLIBC" "$GLIBC_FLOOR" | sort -V | tail -1)" != "$GLIBC_FLOOR" ]; then
    die "$BINARY needs glibc $NEEDED_GLIBC, above the $GLIBC_FLOOR floor - it would not start on Debian 12"
fi

log "built $BINARY ($(du -h "$BINARY" | cut -f1), needs glibc $NEEDED_GLIBC)"
log "libraries it loads: $(objdump -p "$BINARY" | awk '/NEEDED/ { printf "%s ", $2 }')"
