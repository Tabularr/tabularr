#!/usr/bin/env bash
#
# Builds one part of .github/workflows/runtimes.yml on a GitHub runner and checks it, from the commit
# the run checked out, with the same scripts the maintainer's machines run.
#
# Usage:
#   .github/ci/runtime-build.sh linux-aarch64 OUT    on ubuntu-24.04-arm
#   .github/ci/runtime-build.sh macos-runtime OUT    on an Apple silicon macOS runner
#   .github/ci/runtime-build.sh macos-window OUT     on an Apple silicon macOS runner
#
# linux-aarch64 runs deploy/linux/build-frankenphp.sh, and macos-runtime runs
# deploy/macos/build-frankenphp.sh, which runs deploy/macos/check-runtime.php on the file. Each then
# runs .github/ci/runtime-checks.sh on the runtime, whose log lands in OUT beside it.
#
# macos-window compiles the window as deploy/macos/build-app.sh does, with the Rust version
# desktop/rust-toolchain.toml pins and no warning allowed in Tabularr's own crate, and the server
# agent's launcher from deploy/macos/launcher.c, both for the macOS the app states, and runs the
# window's own tests. It writes OUT/TabularrShell and OUT/launcher/Tabularr, which the build rig puts
# into Tabularr.app before it signs it, and OUT/window-checks.log.
#
# Nothing here signs anything with an identity: the macOS runtime carries the ad hoc signature its
# build gives it, and the rig signs every file with the Developer ID.

set -euo pipefail

PART="${1:-}"
OUT="${2:-}"
[ -n "$PART" ] && [ -n "$OUT" ] || {
    echo "usage: runtime-build.sh linux-aarch64|macos-runtime|macos-window OUT" >&2
    exit 2
}

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
mkdir -p "$OUT"
OUT="$(cd "$OUT" && pwd -P)"

log() { echo "[runtime-build] $*" >&2; }
die() {
    echo "[runtime-build] error: $*" >&2
    exit 1
}

# The oldest macOS the app starts on, read from build-app.sh so the two cannot part.
MINIMUM_MACOS="$(sed -n 's/^MINIMUM_MACOS=\([0-9.]*\)$/\1/p' "$ROOT/deploy/macos/build-app.sh")"

case "$PART" in
linux-aarch64)
    [ "$(uname -s) $(uname -m)" = "Linux aarch64" ] || die "linux-aarch64 builds on an arm64 Linux runner"
    if ! command -v podman >/dev/null; then
        sudo apt-get update -q
        sudo apt-get install -y -q podman
    fi
    df -h / /var/tmp >&2
    sudo "$ROOT/deploy/linux/build-frankenphp.sh" --output "$OUT"
    sudo chown -R "$(id -u):$(id -g)" "$OUT"
    df -h / /var/tmp >&2
    bash "$ROOT/.github/ci/runtime-checks.sh" "$OUT/frankenphp-linux-aarch64" "$OUT/frankenphp-linux-aarch64.checks.log"
    ;;

macos-runtime)
    [ "$(uname -s) $(uname -m)" = "Darwin arm64" ] || die "macos-runtime builds on an Apple silicon runner"
    # The packages deploy/macos/build-frankenphp.sh names, which it checks for and never installs.
    brew_packages="$(sed -n 's/^BREW_PACKAGES="\(.*\)"$/\1/p' "$ROOT/deploy/macos/build-frankenphp.sh")"
    [ -n "$brew_packages" ] || die "deploy/macos/build-frankenphp.sh names no BREW_PACKAGES"
    # shellcheck disable=SC2086 # the list is words
    HOMEBREW_NO_AUTO_UPDATE=1 HOMEBREW_NO_INSTALL_CLEANUP=1 brew install --quiet $brew_packages >&2
    # The build wants 20 GB in its work folder. A runner that has less gives up the Xcode releases it
    # does not use and the Android tools, which the build never reads.
    df -g /private/var/tmp >&2
    free_gb="$(df -g /private/var/tmp | awk 'NR == 2 { print $4 }')"
    if [ "$free_gb" -lt 25 ]; then
        selected="$(cd "$(xcode-select -p)/../.." && pwd -P)"
        for xcode in /Applications/Xcode*.app; do
            [ "$(cd "$xcode" && pwd -P)" = "$selected" ] || sudo rm -rf "$xcode"
        done
        rm -rf "$HOME/Library/Android"
        df -g /private/var/tmp >&2
    fi
    "$ROOT/deploy/macos/build-frankenphp.sh" --output "$OUT"
    bash "$ROOT/.github/ci/runtime-checks.sh" "$OUT/frankenphp-mac-arm64" "$OUT/frankenphp-mac-arm64.checks.log"
    ;;

macos-window)
    [ "$(uname -s) $(uname -m)" = "Darwin arm64" ] || die "macos-window builds on an Apple silicon runner"
    [ -n "$MINIMUM_MACOS" ] || die "deploy/macos/build-app.sh names no MINIMUM_MACOS"
    LOG="$OUT/window-checks.log"
    : > "$LOG"
    {
        sw_vers
        xcode-select -p
        clang --version
    } >> "$LOG" 2>&1
    # Only rustup's cargo reads desktop/rust-toolchain.toml, so the version it answers in desktop/ is
    # compared with the pin before anything compiles, as build-app.sh compares it.
    pinned="$(sed -n 's/^channel *= *"\([0-9][0-9.]*\)"$/\1/p' "$ROOT/desktop/rust-toolchain.toml")"
    [ -n "$pinned" ] || die "desktop/rust-toolchain.toml names no channel of the form 1.2.3"
    answered="$(cd "$ROOT/desktop" && cargo --version)"
    case "$answered" in
    "cargo $pinned "*) ;;
    *) die "cargo answers \"$answered\" in desktop/, and desktop/rust-toolchain.toml pins Rust $pinned" ;;
    esac
    echo "$answered" >> "$LOG"
    log "building the window for macOS $MINIMUM_MACOS and later"
    (cd "$ROOT/desktop" && MACOSX_DEPLOYMENT_TARGET="$MINIMUM_MACOS" cargo rustc --release --locked -- -D warnings) 2>&1 | tee -a "$LOG" >&2
    install -m 0755 "$ROOT/desktop/target/release/TabularrShell" "$OUT/TabularrShell"
    log "compiling the server agent's launcher"
    mkdir -p "$OUT/launcher"
    cc -O2 -Wall -Wextra -Werror -mmacosx-version-min="$MINIMUM_MACOS" \
        -o "$OUT/launcher/Tabularr" "$ROOT/deploy/macos/launcher.c" 2>&1 | tee -a "$LOG" >&2
    for file in "$OUT/TabularrShell" "$OUT/launcher/Tabularr"; do
        minos="$(otool -l "$file" | awk '$1 == "cmd" { b = ($2 == "LC_BUILD_VERSION") } b && $1 == "minos" { print $2; exit }')"
        echo "${file#"$OUT"/}: minos $minos" >> "$LOG"
        [ "$minos" = "$MINIMUM_MACOS" ] || die "${file#"$OUT"/} starts on macOS ${minos:-unknown}, not $MINIMUM_MACOS"
    done
    log "running the window's tests"
    (cd "$ROOT/desktop" && cargo test --locked) 2>&1 | tee -a "$LOG" >&2
    shasum -a 256 "$OUT/TabularrShell" "$OUT/launcher/Tabularr" | sed "s#$OUT/##" >> "$LOG"
    ;;

*)
    die "unknown part: $PART"
    ;;
esac
