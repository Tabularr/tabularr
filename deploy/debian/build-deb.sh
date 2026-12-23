#!/usr/bin/env bash
#
# Builds the Tabularr .deb from a staged payload.
#
# It produces one package holding the app, a production vendor/ and a FrankenPHP runtime, so
# the person installing it installs nothing else and needs no PHP.
#
# The payload is staged by deploy/linux/stage-payload.sh, which this shares with
# deploy/rpm/build-rpm.sh. Everything below is Debian's own: the control file,
# dpkg-shlibdeps, the maintainer scripts, the trigger, policy's documentation requirements,
# dpkg-deb and lintian. The allowlist, the version stamp and the deploy/ trim list are in
# the stager.
#
# This is the POSIX counterpart of deploy/windows/installer/build-installer.ps1. The two
# share their reasoning, so read that file's comments before changing this one.
#
# Usage:
#   deploy/debian/build-deb.sh --frankenphp /path/to/frankenphp \
#       --desktop-binary /path/to/tabularr-desktop [--composer PHAR] [--output DIR] \
#       [--without-provider-keys]
#
# The desktop binary is deploy/linux/build-desktop.sh's output. The stager's header says what
# --without-provider-keys builds.
#
# It runs on Linux and not from Windows. The stager's header says why.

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

DEBIAN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_ROOT="$(cd "$DEBIAN_DIR/../.." && pwd)"
OUTPUT_DIR="${OUTPUT_DIR:-$DEBIAN_DIR/dist}"
STAGER="$APP_ROOT/deploy/linux/stage-payload.sh"

# The staging directory lives outside the tree being staged. Under deploy/ it would sit
# inside a directory it copies, and cp would feed on its own output, which on Windows
# reached 1.7 GB and was still climbing.
STAGE="$(mktemp -d /tmp/tabularr-deb.XXXXXX)"
trap 'rm -rf "$STAGE"' EXIT

log() { echo "[build-deb] $*"; }
die() {
    echo "[build-deb] error: $*" >&2
    exit 1
}

command -v dpkg-deb >/dev/null || die "dpkg-deb not found (apt-get install dpkg-dev)"
[ -x "$STAGER" ] || die "the shared stager is missing or not executable: $STAGER"
# The window ships in the package, so a missing binary stops the build before the stage
# rather than after it.
[ -n "$DESKTOP_BINARY" ] || die "--desktop-binary is required (deploy/linux/build-desktop.sh builds it)"
[ -f "$DESKTOP_BINARY" ] || die "the desktop binary is missing: $DESKTOP_BINARY"

# Stage the payload. eval, because the stager answers in `key=value` lines on stdout while
# its log goes to stderr. See its header for that split.
STAGE_ARGS=(--frankenphp "$FRANKENPHP" --stage "$STAGE")
[ -n "$COMPOSER_PHAR" ] && STAGE_ARGS+=(--composer "$COMPOSER_PHAR")
[ -n "$BUILD_NUMBER" ] && STAGE_ARGS+=(--build-number "$BUILD_NUMBER")
[ -n "$COMMIT_HASH" ] && STAGE_ARGS+=(--commit "$COMMIT_HASH")
[ "$SKIP_COMPOSER" -eq 1 ] && STAGE_ARGS+=(--skip-composer)
[ "$WITHOUT_PROVIDER_KEYS" -eq 1 ] && STAGE_ARGS+=(--without-provider-keys)

STAGE_OUTPUT="$("$STAGER" "${STAGE_ARGS[@]}")" || die "staging failed - see above"
eval "$STAGE_OUTPUT"

[ -n "${VERSION:-}" ] || die "the stager did not report a VERSION"
[ -n "${DEB_ARCH:-}" ] || die "the stager did not report a DEB_ARCH (is dpkg installed?)"
ARCH="$DEB_ARCH"
APP_STAGE="$STAGE/opt/tabularr"

log "building tabularr $VERSION ($ARCH)"

# The systemd unit goes to /usr/lib/systemd/system rather than /lib. Debian has been
# merged-usr since bookworm, and that is where a package's units belong on a merged system.
# It is also where the RPM family puts them, which is why one unit file serves both.
#
# The unit lives in deploy/linux/ rather than here, because the .rpm installs the same file
# to the same path for the same service. The paths it names, /opt/tabularr and
# /var/lib/tabularr, and the account it runs as are decided by the payload rather than
# by the packager, and two copies would drift the moment one was tuned.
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

# The desktop entry, AppStream metainfo, icon, launcher and window make the package an
# application rather than a set of files. Without them a software center has only the
# package name to show, which is how KDE Discover came to call this "media-browser_0". They
# are shared with the .rpm because the paths are freedesktop.org's and identical on both.
# See the script's header.
"$APP_ROOT/deploy/linux/install-desktop-metadata.sh" --stage "$STAGE" --version "$VERSION"     --desktop-binary "$DESKTOP_BINARY"

# The public keys of the package repository, for the postinst to refresh a copy the user already
# holds in /etc/apt/keyrings. The files give apt no trust where they lie. A build before the
# repository's key exists has none to ship.
KEYRING_SRC="${TABULARR_REPOSITORY_KEYS:-$APP_ROOT/deploy/repository/keys}"
if [ -f "$KEYRING_SRC/tabularr.gpg" ]; then
    [ -f "$KEYRING_SRC/superseded.txt" ] || die "$KEYRING_SRC has tabularr.gpg and no superseded.txt. Copy every file make-key.sh wrote"
    install -D -m 0644 "$KEYRING_SRC/tabularr.gpg" "$STAGE/usr/share/tabularr/archive-keyring/tabularr.gpg"
    install -D -m 0644 "$KEYRING_SRC/superseded.txt" "$STAGE/usr/share/tabularr/archive-keyring/superseded.txt"
fi

# The documentation Debian policy requires. A copyright file is mandatory for every package,
# and lintian's no-copyright-file is one of the few of its complaints here that names a real
# defect rather than an opinion about /opt. The changelog ships gzipped at maximum
# compression because policy says so.
DOC_DIR="$STAGE/usr/share/doc/tabularr"
install -d -m 0755 "$DOC_DIR"
install -m 0644 "$DEBIAN_DIR/copyright" "$DOC_DIR/copyright"

# changelog.gz is in Debian changelog format rather than the project's CHANGELOG.md.
# Shipping the markdown here produces about 90 lintian parse warnings, because the package
# version carries no Debian revision, so it is treated as native and this file is read as
# the authoritative changelog. The project's own history travels in the payload, where
# CHANGELOG.md is in the stager's allowlist, and is referenced from here.
{
    printf '%s (%s) unstable; urgency=medium\n\n' 'tabularr' "$VERSION"
    printf '  * Packaged release of %s.\n' "$FULL_VERSION"
    printf '  * All changes: /opt/tabularr/CHANGELOG.md\n\n'
    printf ' -- %s  %s\n' 'Christian Malazarte <contact@tabularr.com>' "$(date -R)"
} | gzip -9nc >"$DOC_DIR/changelog.gz"
chmod 0644 "$DOC_DIR/changelog.gz"

# The control file.
mkdir -p "$STAGE/DEBIAN"
INSTALLED_SIZE="$(du -sk "$STAGE" | cut -f1)"

# The bundled runtime's own library dependencies are computed rather than guessed. The -gnu
# FrankenPHP build is dynamically linked against libc6, libstdc++6 and libgcc-s1, and only
# the musl build is fully static. Hand-listing them would be a second copy of a fact that
# changes with the binary, and an undeclared dependency fails at run time with a symbol
# error rather than at install time with a dependency error. dpkg-shlibdeps also produces
# the minimum versions, which a hand-written list cannot. The .rpm has no equivalent tool
# available off-distro and declares a measured floor by hand, in
# deploy/rpm/tabularr.spec.
#
# dpkg-shlibdeps insists on running from a directory with debian/control, which is what the
# scratch tree is for. A statically linked binary yields an empty result.
#
# The desktop binary is not passed to it. Its libraries are WebKitGTK's, which the control
# file Recommends, and dpkg-shlibdeps would turn them into a Depends that a headless server
# has to install. tabularr-ui checks for them before starting the window.
RUNTIME_DEPENDS=""
if command -v dpkg-shlibdeps >/dev/null; then
    SHLIB_DIR="$STAGE.shlibdeps"
    mkdir -p "$SHLIB_DIR/debian"
    printf 'Source: tabularr\n\nPackage: tabularr\nArchitecture: %s\n' "$ARCH" \
        >"$SHLIB_DIR/debian/control"
    SHLIB_OUT="$(cd "$SHLIB_DIR" && dpkg-shlibdeps -O --ignore-missing-info \
        "$APP_STAGE/runtime/frankenphp/frankenphp" 2>/dev/null || true)"
    rm -rf "$SHLIB_DIR"
    # Output looks like: shlibs:Depends=libc6 (>= 2.34), libstdc++6 (>= 13.1)
    SHLIB_DEPS="${SHLIB_OUT#*=}"
    if [ -n "$SHLIB_DEPS" ] && [ "$SHLIB_DEPS" != "$SHLIB_OUT" ]; then
        RUNTIME_DEPENDS=", $SHLIB_DEPS"
        log "runtime library dependencies: $SHLIB_DEPS"
    else
        log "runtime has no dynamic library dependencies (static build)"
    fi
else
    log "warning: dpkg-shlibdeps unavailable - shipping without runtime library dependencies"
fi

sed -e "s/{{VERSION}}/$VERSION/" \
    -e "s/{{ARCH}}/$ARCH/" \
    -e "s|{{RUNTIME_DEPENDS}}|$RUNTIME_DEPENDS|" \
    -e "s/{{INSTALLED_SIZE}}/$INSTALLED_SIZE/" \
    "$DEBIAN_DIR/control" >"$STAGE/DEBIAN/control"

for script in preinst postinst prerm postrm; do
    install -m 0755 "$DEBIAN_DIR/$script" "$STAGE/DEBIAN/$script"
done

# 0644 and not executable, because `triggers` is a control file dpkg reads rather than a
# script it runs, and shipping it 0755 is a lintian error. Without the file dpkg rejects
# postinst's `dpkg-trigger` call as an unregistered trigger name, the closing report falls
# back to printing mid-transaction, and nothing says why.
install -m 0644 "$DEBIAN_DIR/triggers" "$STAGE/DEBIAN/triggers"

# Build. --root-owner-group makes everything in the archive owned by root:root whoever
# built it. Without it the package carries the build user's uid, and files land owned by
# whatever account holds that number on the target.
mkdir -p "$OUTPUT_DIR"
DEB="$OUTPUT_DIR/tabularr_${VERSION}_${ARCH}.deb"
dpkg-deb --root-owner-group --build "$STAGE" "$DEB" >/dev/null
log "built $DEB ($(du -h "$DEB" | cut -f1))"

# Lint when lintian is available, and never fatally. It has opinions about /opt and about
# bundled runtimes that this package answers on purpose, so its output is information rather
# than a gate.
if command -v lintian >/dev/null; then
    # dir-or-file-in-opt is suppressed rather than answered. /opt is where a
    # self-distributed package that is not part of the distribution belongs, and the tag
    # fires once per file, which is about 200 KB of output that buries every finding worth
    # reading. Nothing else is filtered.
    lintian --tag-display-limit 0 --suppress-tags dir-or-file-in-opt "$DEB" || true
fi
