#!/usr/bin/env bash
#
# Build the Tabularr .rpm from a staged payload.
#
# The RPM-family counterpart of deploy/debian/build-deb.sh. Both call
# deploy/linux/stage-payload.sh for the payload and then do only what their own packager
# needs. See docs/PACKAGING.md "The Linux packages".
#
# Usage:
#   deploy/rpm/build-rpm.sh --frankenphp /path/to/frankenphp \
#       --desktop-binary /path/to/tabularr-desktop [--composer PHAR] [--output DIR] \
#       [--without-provider-keys]
#
# The desktop binary is deploy/linux/build-desktop.sh's output. The stager's header says what
# --without-provider-keys builds.
#
# It runs on the Debian build rig. `apt install rpm rpmlint` gives Debian a complete
# rpmbuild, and the payload is architecture-neutral and distro-neutral, being a bundled
# runtime, a PHP application and one systemd unit, so no Fedora machine has to stay alive
# to package. Building off-distro costs the automatic dependency generator, which is why
# tabularr.spec sets AutoReqProv: no and declares a measured floor by hand.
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

RPM_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_ROOT="$(cd "$RPM_DIR/../.." && pwd)"
OUTPUT_DIR="${OUTPUT_DIR:-$RPM_DIR/dist}"
STAGER="$APP_ROOT/deploy/linux/stage-payload.sh"
SPEC="$RPM_DIR/tabularr.spec"

# As in the .deb, the staging directory lives outside the tree being staged, or cp feeds on
# its own output.
STAGE="$(mktemp -d /tmp/tabularr-rpm.XXXXXX)"
TOPDIR="$(mktemp -d /tmp/tabularr-rpmtop.XXXXXX)"
trap 'rm -rf "$STAGE" "$TOPDIR"' EXIT

log() { echo "[build-rpm] $*"; }
die() {
    echo "[build-rpm] error: $*" >&2
    exit 1
}

command -v rpmbuild >/dev/null || die "rpmbuild not found (apt-get install rpm)"
[ -x "$STAGER" ] || die "the shared stager is missing or not executable: $STAGER"
[ -f "$SPEC" ] || die "spec file not found: $SPEC"
# The window ships in the package, so a missing binary stops the build before the stage
# rather than after it.
[ -n "$DESKTOP_BINARY" ] || die "--desktop-binary is required (deploy/linux/build-desktop.sh builds it)"
[ -f "$DESKTOP_BINARY" ] || die "the desktop binary is missing: $DESKTOP_BINARY"

# Stage the payload. eval, because the stager answers in `key=value` lines on stdout while
# its log goes to stderr. It is the same handshake build-deb.sh uses, and the stager's
# header explains it.
STAGE_ARGS=(--frankenphp "$FRANKENPHP" --stage "$STAGE")
[ -n "$COMPOSER_PHAR" ] && STAGE_ARGS+=(--composer "$COMPOSER_PHAR")
[ -n "$BUILD_NUMBER" ] && STAGE_ARGS+=(--build-number "$BUILD_NUMBER")
[ -n "$COMMIT_HASH" ] && STAGE_ARGS+=(--commit "$COMMIT_HASH")
[ "$SKIP_COMPOSER" -eq 1 ] && STAGE_ARGS+=(--skip-composer)
[ "$WITHOUT_PROVIDER_KEYS" -eq 1 ] && STAGE_ARGS+=(--without-provider-keys)

STAGE_OUTPUT="$("$STAGER" "${STAGE_ARGS[@]}")" || die "staging failed - see above"
eval "$STAGE_OUTPUT"

[ -n "${VERSION:-}" ] || die "the stager did not report a VERSION"
[ -n "${RPM_ARCH:-}" ] || die "the stager did not report an RPM_ARCH"

log "building tabularr $VERSION ($RPM_ARCH)"

# The pieces rpm wants that the payload does not carry. The unit file is the one the .deb
# installs, from deploy/linux/, so there is one service, one set of paths and one file. The
# license and changelog go where rpm's %license and %doc expect them.
install -D -m 0644 "$APP_ROOT/deploy/linux/tabularr.service" \
    "$STAGE/usr/lib/systemd/system/tabularr.service"
# The unit's OOMPolicy= drop-in is a ghost file of the spec, which %post writes only where
# systemd is 243 or newer, because Rocky 8's systemd 239 warns about it. rpmbuild wants
# every ghost path in the build root, so an empty file stands in for it here.
install -D -m 0644 /dev/null "$STAGE/usr/lib/systemd/system/tabularr.service.d/oom-policy.conf"
# The root updater's two units, which the .deb installs from the same files.
for unit in tabularr-update.path tabularr-update.service; do
    install -D -m 0644 "$APP_ROOT/deploy/linux/$unit" "$STAGE/usr/lib/systemd/system/$unit"
done
install -D -m 0644 "$APP_ROOT/deploy/debian/copyright" \
    "$STAGE/usr/share/licenses/tabularr/copyright"
install -D -m 0644 "$APP_ROOT/LICENSE" \
    "$STAGE/usr/share/licenses/tabularr/LICENSE"
install -D -m 0644 "$APP_ROOT/NOTICE" \
    "$STAGE/usr/share/licenses/tabularr/NOTICE"
install -D -m 0644 "$APP_ROOT/THIRD-PARTY-NOTICES.txt" \
    "$STAGE/usr/share/licenses/tabularr/THIRD-PARTY-NOTICES.txt"
install -D -m 0644 "$APP_ROOT/CHANGELOG.md" \
    "$STAGE/usr/share/doc/tabularr/CHANGELOG.md"

# The desktop entry, AppStream metainfo, icon, launcher and window, the same files at the
# same paths the .deb installs. They are shared rather than copied, and the %files list in
# the spec is the only part spelled out per format.
"$APP_ROOT/deploy/linux/install-desktop-metadata.sh" --stage "$STAGE" --version "$VERSION"     --desktop-binary "$DESKTOP_BINARY"

# The public keys of the package repository, for %post to refresh the copy in /etc/pki/rpm-gpg of
# a user who added the repository. rpm trusts nothing where these lie. A build before the
# repository's key exists has none to ship.
KEYRING_SRC="${TABULARR_REPOSITORY_KEYS:-$APP_ROOT/deploy/repository/keys}"
KEYRING_ARGS=()
if [ -f "$KEYRING_SRC/tabularr.asc" ]; then
    [ -f "$KEYRING_SRC/superseded.txt" ] || die "$KEYRING_SRC has tabularr.asc and no superseded.txt. Copy every file make-key.sh wrote"
    install -D -m 0644 "$KEYRING_SRC/tabularr.asc" "$STAGE/usr/share/tabularr/archive-keyring/tabularr.asc"
    install -D -m 0644 "$KEYRING_SRC/superseded.txt" "$STAGE/usr/share/tabularr/archive-keyring/superseded.txt"
    KEYRING_ARGS=(--define "keyring 1")
fi

# Build.
#
# The version reaches the spec as a macro rather than being written into it. A spec with a
# hardcoded Version: is a second place to remember on release day, which is what
# App\Core\AppVersion exists to prevent, and the stager has already derived the string from
# the app's own authority and git.
#
# The tilde in 0.1.0.1850~beta is legal in an rpm Version and sorts before nothing at all,
# which is what makes a beta upgrade to the release rather than block it. rpm has read it
# that way since 4.10, and every distro this targets ships 4.14 or newer.
mkdir -p "$TOPDIR"/{BUILD,BUILDROOT,RPMS,SOURCES,SPECS,SRPMS} "$OUTPUT_DIR"

# The glibc the bundled runtime needs, read off the file as
# dpkg-shlibdeps reads the .deb's. A number written into the spec went stale when the runtime
# moved and kept promising glibc 2.17 to a binary that needs 2.28.
command -v objdump >/dev/null || die "objdump not found (apt-get install binutils)"
GLIBC_FLOOR="$(objdump -T "$STAGE/opt/tabularr/runtime/frankenphp/frankenphp" \
    | grep -oE 'GLIBC_[0-9.]+' | sed 's/GLIBC_//' | sort -Vu | tail -1)"
[ -n "$GLIBC_FLOOR" ] || die "objdump found no glibc symbol versions in the bundled runtime"
log "runtime library dependencies: glibc >= $GLIBC_FLOOR, libgcc"

rpmbuild -bb "$SPEC" \
    --define "_topdir $TOPDIR" \
    --define "stagedir $STAGE" \
    --define "appversion $VERSION" \
    --define "glibcfloor $GLIBC_FLOOR" \
    --define "rpmarch $RPM_ARCH" \
    --define "dist %{nil}" \
    "${KEYRING_ARGS[@]}" \
    --target "$RPM_ARCH"

BUILT="$(find "$TOPDIR/RPMS" -name '*.rpm' -type f | head -1)"
[ -n "$BUILT" ] || die "rpmbuild reported success but produced no .rpm under $TOPDIR/RPMS"

RPM_OUT="$OUTPUT_DIR/$(basename "$BUILT")"
mv "$BUILT" "$RPM_OUT"
log "built $RPM_OUT ($(du -h "$RPM_OUT" | cut -f1))"

# Lint, and never fatally, for the reason lintian is not fatal for the .deb. rpmlint has
# opinions about /opt, about bundled runtimes and about a package whose scriptlets are
# hand-written rather than generated by the systemd rpm macros, and this package answers all
# three on purpose. Its output is information worth reading rather than a gate.
if command -v rpmlint >/dev/null; then
    log "rpmlint (advisory - every filter is answered in writing in deploy/rpm/rpmlintrc)"
    # `-r rpmlintrc` rather than `-o "Filters [...]"`, which is rpmlint 1.x's spelling.
    # rpmlint 2.x rejects it with "unrecognized arguments: -o", which reads as a broken lint
    # step rather than a moved option.
    rpmlint -r "$RPM_DIR/rpmlintrc" "$RPM_OUT" || true
fi

# What a caller can check without unpacking.
#
# The payload contract is asserted here rather than trusted: a Linux install carries
# run-app.sh, php.posix.ini, check-runtime-extensions.php, and notify-status.php under deploy/ and
# nothing else.
# The stager's trim list enforces it and Tests\Unit\Deployment\DebianPayloadTest gates that
# list and this one. This is the end-to-end confirmation on the artifact that was built, which
# is what reading `dpkg -c | grep deploy/` would say.
LEAKED="$(rpm -qlp "$RPM_OUT" 2>/dev/null \
    | grep '^/opt/tabularr/deploy/' \
    | grep -Ev '/deploy/?$|/deploy/run-app\.sh$|/deploy/php\.posix\.ini$|/deploy/check-runtime-extensions\.php$|/deploy/notify-status\.php$|/deploy/tabularr-update\.php$|/deploy/put-back-settings\.php$|/deploy/restart-after-failed-setup\.sh$|/deploy/delete-data-root\.sh$' || true)"
if [ -n "$LEAKED" ]; then
    echo "[build-rpm] warning: unexpected deploy/ entries in the package:" >&2
    echo "$LEAKED" >&2
    echo "[build-rpm] warning: add them to the trim list in deploy/linux/stage-payload.sh" >&2
fi
