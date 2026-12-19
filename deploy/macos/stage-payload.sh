#!/usr/bin/env bash
#
# Builds the macOS server tarball, tabularr-<version>-macos-arm64.tar.gz, which the Homebrew
# formula installs and the app bundle carries.
#
# It runs on the Linux build rig, because nothing in it compiles. The Linux stager does the
# shared work with the pinned Linux runtime, which runs the same PHP release as the macOS one:
# the allowlist, the version stamp, the deploy/ trim, composer, help/ and the runtime gates.
# vendor/ is pure PHP, so the tree it resolves serves both. This script then swaps in the
# pinned macOS runtime, adds the agent files, and packs the tree under one `tabularr/` folder.
#
# Usage:
#   deploy/macos/stage-payload.sh --frankenphp deploy/linux/dist/frankenphp-linux-x86_64 \
#       --composer /opt/build/composer.phar [--macos-frankenphp PATH] \
#       [--build-number N --commit HASH] [--skip-composer] [--without-provider-keys] [--out DIR]
#
# Without --macos-frankenphp, deploy/macos/fetch-runtime.sh downloads the macOS runtime
# deploy/frankenphp.json pins into deploy/macos/build-cache.
#
# The Linux stager's header says what --without-provider-keys builds. The app and the disk image
# build-app.sh makes carry what their tarball does.
#
# The tarball lands in deploy/macos/dist unless --out names another folder. The last line on
# stdout is `TARBALL=<path>`, and the line before it `SHA256=<hash>`, for the formula.

set -euo pipefail

LINUX_FRANKENPHP=""
MACOS_FRANKENPHP=""
PASS=()
OUT=""

while [ $# -gt 0 ]; do
    case "$1" in
    --frankenphp)
        LINUX_FRANKENPHP="$2"
        shift 2
        ;;
    --macos-frankenphp)
        MACOS_FRANKENPHP="$2"
        shift 2
        ;;
    --composer | --build-number | --commit)
        PASS+=("$1" "$2")
        shift 2
        ;;
    --skip-composer | --without-provider-keys)
        PASS+=("$1")
        shift
        ;;
    --out)
        OUT="$2"
        shift 2
        ;;
    *)
        echo "unknown argument: $1" >&2
        exit 2
        ;;
    esac
done

MACOS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_ROOT="$(cd "$MACOS_DIR/../.." && pwd)"
OUT="${OUT:-$MACOS_DIR/dist}"

log() { echo "[stage-macos] $*" >&2; }
die() {
    echo "[stage-macos] error: $*" >&2
    exit 1
}

[ -n "$LINUX_FRANKENPHP" ] || die "--frankenphp is required (the pinned Linux runtime that runs the build)"
if [ -z "$MACOS_FRANKENPHP" ]; then
    MACOS_FRANKENPHP="$(bash "$MACOS_DIR/fetch-runtime.sh")" || die "there is no macOS runtime to pack, see above"
fi
[ -f "$MACOS_FRANKENPHP" ] || die "not a file: $MACOS_FRANKENPHP"

# The macOS runtime has to be the pinned one. It cannot run here, so its hash is the gate.
"$LINUX_FRANKENPHP" php-cli "$APP_ROOT/deploy/check-frankenphp-pin.php" --platform=macos "--binary=$MACOS_FRANKENPHP" >&2 \
    || die "the macOS runtime is not the pinned FrankenPHP - see above"
# A runtime this project built is also held to its recipe. FrankenPHP's own release would not pass.
if sed -n '/"macos": {/,/}/p' "$APP_ROOT/deploy/frankenphp.json" | grep -q '"build":'; then
    "$LINUX_FRANKENPHP" php-cli "$MACOS_DIR/check-runtime.php" "--binary=$MACOS_FRANKENPHP" >&2 \
        || die "the macOS runtime is not the one the recipe builds - see above"
fi

STAGE="$(mktemp -d /tmp/tabularr-macos.XXXXXX)"
trap 'rm -rf "$STAGE"' EXIT

STAGE_OUTPUT="$("$APP_ROOT/deploy/linux/stage-payload.sh" --frankenphp "$LINUX_FRANKENPHP" --stage "$STAGE" "${PASS[@]}")" \
    || die "staging failed - see above"
eval "$STAGE_OUTPUT"
[ -n "${FULL_VERSION:-}" ] || die "the stager did not report a FULL_VERSION"

APP_STAGE="$STAGE/opt/tabularr"

# The Linux runtime the stager bundled leaves, and the macOS one takes its place.
install -m 0755 "$MACOS_FRANKENPHP" "$APP_STAGE/runtime/frankenphp/frankenphp"

# The agent template, its installer, and the script Install Update replaces the app with, which
# the Linux trim removed with the rest of deploy/macos. The stager and dist/ stay behind, because
# they build the tarball.
mkdir -p "$APP_STAGE/deploy/macos"
install -m 0644 "$MACOS_DIR/com.tabularr.tabularr.server.plist" "$APP_STAGE/deploy/macos/"
install -m 0755 "$MACOS_DIR/tabularr-agent.sh" "$APP_STAGE/deploy/macos/"
install -m 0755 "$MACOS_DIR/update-app.sh" "$APP_STAGE/deploy/macos/"
install -m 0755 "$MACOS_DIR/Tabularr" "$APP_STAGE/deploy/macos/"

# The bundle deploy/run-app.sh wraps frankenphp in on a Mac, so macOS names the server
# Tabularr with its icon. brand/logo/build.py writes the icon with every other app icon.
mkdir -p "$APP_STAGE/deploy/macos/server-bundle"
install -m 0644 "$MACOS_DIR/server-bundle/Info.plist" "$APP_STAGE/deploy/macos/server-bundle/"
install -m 0644 "$APP_ROOT/desktop/icons/icon.icns" "$APP_STAGE/deploy/macos/server-bundle/Tabularr.icns"

mkdir -p "$OUT"
TARBALL="$OUT/tabularr-$FULL_VERSION-macos-arm64.tar.gz"
mv "$APP_STAGE" "$STAGE/tabularr"
tar -C "$STAGE" --owner=0 --group=0 --numeric-owner -czf "$TARBALL" tabularr
chmod 0644 "$TARBALL"

SHA256="$(sha256sum "$TARBALL" | cut -d' ' -f1)"
log "built $TARBALL ($(du -h "$TARBALL" | cut -f1))"
printf 'VERSION=%s\n' "$FULL_VERSION"
printf 'SHA256=%s\n' "$SHA256"
printf 'TARBALL=%s\n' "$TARBALL"
