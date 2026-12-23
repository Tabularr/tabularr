#!/usr/bin/env bash
#
# Build the Tabularr pacman package from a staged payload.
#
# The Arch counterpart of deploy/debian/build-deb.sh and deploy/rpm/build-rpm.sh. All three
# call deploy/linux/stage-payload.sh for the payload and then do only what their own packager
# needs. See docs/PACKAGING.md "The Linux packages".
#
# Usage:
#   deploy/arch/build-arch.sh --frankenphp /path/to/frankenphp \
#       --desktop-binary /path/to/tabularr-desktop [--composer PHAR] [--output DIR] \
#       [--without-provider-keys]
#
# The stager's header says what --without-provider-keys builds.
#
# It runs on the Debian build rig as root. makepkg needs an Arch userland, so it runs in the
# pinned image arch-build.Containerfile describes, under the rootful Podman that
# deploy/linux/build-desktop.sh already uses. The stage is mounted read-only and the package
# is copied out.

set -euo pipefail

FRANKENPHP=""
COMPOSER_PHAR=""
OUTPUT_DIR=""
SKIP_COMPOSER=0
WITHOUT_PROVIDER_KEYS=0
BUILD_NUMBER=""
COMMIT_HASH=""
DESKTOP_BINARY=""

while [ $# -gt 0 ]; do
    case "$1" in
    --frankenphp)
        FRANKENPHP="$2"
        shift 2
        ;;
    --composer)
        COMPOSER_PHAR="$2"
        shift 2
        ;;
    --output)
        OUTPUT_DIR="$2"
        shift 2
        ;;
    --desktop-binary)
        DESKTOP_BINARY="$2"
        shift 2
        ;;
    # Passed straight through to the stager. Required when building from a git worktree,
    # whose .git pointer git inside WSL cannot follow. See the stager's header.
    --build-number)
        BUILD_NUMBER="$2"
        shift 2
        ;;
    --commit)
        COMMIT_HASH="$2"
        shift 2
        ;;
    --without-provider-keys)
        WITHOUT_PROVIDER_KEYS=1
        shift
        ;;
    --skip-composer)
        SKIP_COMPOSER=1
        shift
        ;;
    *)
        echo "unknown argument: $1" >&2
        exit 2
        ;;
    esac
done

ARCH_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_ROOT="$(cd "$ARCH_DIR/../.." && pwd)"
OUTPUT_DIR="${OUTPUT_DIR:-$ARCH_DIR/dist}"
STAGER="$APP_ROOT/deploy/linux/stage-payload.sh"
IMAGE="tabularr-arch-build:20261101"

# As in the other two packages, the staging directory lives outside the tree being staged,
# or cp feeds on its own output.
STAGE="$(mktemp -d /tmp/tabularr-arch.XXXXXX)"
OUT="$(mktemp -d /tmp/tabularr-archout.XXXXXX)"
trap 'rm -rf "$STAGE" "$OUT"' EXIT

log() { echo "[build-arch] $*"; }
die() {
    echo "[build-arch] error: $*" >&2
    exit 1
}

[ "$(id -u)" -eq 0 ] || die "run as root, because the build container runs under rootful Podman"
command -v podman >/dev/null || die "podman not found (apt-get install podman)"
[ -x "$STAGER" ] || die "the shared stager is missing or not executable: $STAGER"
[ -f "$ARCH_DIR/PKGBUILD" ] || die "PKGBUILD not found in $ARCH_DIR"
# The window ships in the package, so a missing binary stops the build before the stage
# rather than after it.
[ -n "$DESKTOP_BINARY" ] || die "--desktop-binary is required (deploy/linux/build-desktop.sh builds it)"
[ -f "$DESKTOP_BINARY" ] || die "the desktop binary is missing: $DESKTOP_BINARY"

# Stage the payload, with the same key=value handshake the other two scripts use.
STAGE_ARGS=(--frankenphp "$FRANKENPHP" --stage "$STAGE")
[ -n "$COMPOSER_PHAR" ] && STAGE_ARGS+=(--composer "$COMPOSER_PHAR")
[ -n "$BUILD_NUMBER" ] && STAGE_ARGS+=(--build-number "$BUILD_NUMBER")
[ -n "$COMMIT_HASH" ] && STAGE_ARGS+=(--commit "$COMMIT_HASH")
[ "$SKIP_COMPOSER" -eq 1 ] && STAGE_ARGS+=(--skip-composer)
[ "$WITHOUT_PROVIDER_KEYS" -eq 1 ] && STAGE_ARGS+=(--without-provider-keys)

STAGE_OUTPUT="$("$STAGER" "${STAGE_ARGS[@]}")" || die "staging failed - see above"
eval "$STAGE_OUTPUT"

[ -n "${VERSION:-}" ] || die "the stager did not report a VERSION"
[ -n "${PKG_VERSION:-}" ] || die "the stager did not report a PKG_VERSION"

log "building tabularr $PKG_VERSION"

# The pieces pacman wants that the payload does not carry. The unit file is the one the
# other two packages install, from deploy/linux/. The account and the data root are declared
# as systemd-sysusers and systemd-tmpfiles files, which is how an Arch package creates them.
install -D -m 0644 "$APP_ROOT/deploy/linux/tabularr.service" \
    "$STAGE/usr/lib/systemd/system/tabularr.service"
# The unit's OOMPolicy= drop-in, which every system this package installs on knows. The .rpm
# writes it only where systemd is 243 or newer, as the spec's %post says.
install -D -m 0644 "$APP_ROOT/deploy/linux/tabularr.service.d/oom-policy.conf" \
    "$STAGE/usr/lib/systemd/system/tabularr.service.d/oom-policy.conf"

# The root updater's two units: the path unit that watches for the request Install Update writes,
# and the one-shot service that installs the newest signed release as root. deploy/tabularr-update.php
# says what the updater trusts.
for unit in tabularr-update.path tabularr-update.service; do
    install -D -m 0644 "$APP_ROOT/deploy/linux/$unit" "$STAGE/usr/lib/systemd/system/$unit"
done
install -D -m 0644 "$ARCH_DIR/tabularr.sysusers" "$STAGE/usr/lib/sysusers.d/tabularr.conf"
install -D -m 0644 "$ARCH_DIR/tabularr.tmpfiles" "$STAGE/usr/lib/tmpfiles.d/tabularr.conf"
install -D -m 0644 "$APP_ROOT/LICENSE" \
    "$STAGE/usr/share/licenses/tabularr/LICENSE"
install -D -m 0644 "$APP_ROOT/NOTICE" \
    "$STAGE/usr/share/licenses/tabularr/NOTICE"
install -D -m 0644 "$APP_ROOT/THIRD-PARTY-NOTICES.txt" \
    "$STAGE/usr/share/licenses/tabularr/THIRD-PARTY-NOTICES.txt"
install -D -m 0644 "$APP_ROOT/CHANGELOG.md" \
    "$STAGE/usr/share/doc/tabularr/CHANGELOG.md"

# The desktop entry, AppStream metainfo, icon, launcher and window, the same files at the
# same paths the other two packages install.
"$APP_ROOT/deploy/linux/install-desktop-metadata.sh" --stage "$STAGE" --version "$VERSION" \
    --desktop-binary "$DESKTOP_BINARY"

# mktemp makes the stage 0700, and the builder account inside the container has to read it.
chmod 0755 "$STAGE"

log "building the image $IMAGE"
# The context is the empty output folder, because the image copies nothing in, and
# deploy/arch/ grows a dist/ folder of packages that would otherwise be sent on every build.
podman build --quiet --network host --tag "$IMAGE" \
    --file "$ARCH_DIR/arch-build.Containerfile" "$OUT" >/dev/null \
    || die "the build image did not build"

# The package builds with no network, from the read-only stage. --nodeps, because the build
# image need not have the runtime dependencies installed to package a payload that declares
# them. PACKAGER is the Packager line pacman -Qi shows.
log "running makepkg in $IMAGE"
podman run --rm --network none \
    -v "$STAGE:/stage:ro" \
    -v "$ARCH_DIR:/src:ro" \
    -v "$OUT:/out" \
    -e PKG_VERSION="$PKG_VERSION" \
    "$IMAGE" bash -euo pipefail -c '
        install -d -o builder -g builder /home/builder/pkg
        install -m 0644 -o builder -g builder /src/PKGBUILD /src/tabularr.install /home/builder/pkg/
        su builder -c "cd /home/builder/pkg && \
            PACKAGER=\"Christian Malazarte <contact@tabularr.com>\" \
            TABULARR_STAGE=/stage TABULARR_PKGVER=$PKG_VERSION \
            makepkg --nodeps --noconfirm --cleanbuild"
        cp /home/builder/pkg/*.pkg.tar.zst /out/
        # What a caller can check without installing. A Linux install carries run-app.sh,
        # php.posix.ini, check-runtime-extensions.php, and notify-status.php under deploy/ and
        # nothing else, which
        # the stager trim list enforces and DebianPayloadTest gates. This is the end-to-end
        # confirmation on the package that was built.
        pacman -Qlpq /out/*.pkg.tar.zst > /out/files.txt
    '

BUILT="$(find "$OUT" -maxdepth 1 -name '*.pkg.tar.zst' -type f | head -1)"
[ -n "$BUILT" ] || die "makepkg reported success but produced no package"

mkdir -p "$OUTPUT_DIR"
PKG_OUT="$OUTPUT_DIR/$(basename "$BUILT")"
mv "$BUILT" "$PKG_OUT"
log "built $PKG_OUT ($(du -h "$PKG_OUT" | cut -f1))"

LEAKED="$(grep '^/opt/tabularr/deploy/' "$OUT/files.txt" \
    | grep -Ev '/deploy/?$|/deploy/run-app\.sh$|/deploy/php\.posix\.ini$|/deploy/check-runtime-extensions\.php$|/deploy/notify-status\.php$|/deploy/tabularr-update\.php$|/deploy/put-back-settings\.php$|/deploy/restart-after-failed-setup\.sh$|/deploy/delete-data-root\.sh$' || true)"
if [ -n "$LEAKED" ]; then
    echo "[build-arch] warning: unexpected deploy/ entries in the package:" >&2
    echo "$LEAKED" >&2
    echo "[build-arch] warning: add them to the trim list in deploy/linux/stage-payload.sh" >&2
fi
if grep -q '^/var/lib/tabularr' "$OUT/files.txt"; then
    die "the package claims /var/lib/tabularr, and a removal would take the data root with it"
fi
