#!/usr/bin/env bash
#
# Installs the files that make this package an application rather than a set of files: the
# desktop entry, the AppStream metainfo, the icon, the launcher the first two point at, the
# desktop window the launcher starts, and the polkit action and helper behind the window's Start
# Server and Stop Server.
#
# One implementation serves two package formats, for the reason deploy/linux/stage-payload.sh
# and deploy/linux/tabularr.service give. The paths below are freedesktop.org's and are
# identical on Debian and on the RPM family, so a copy in each builder would be a second
# thing to drift. deploy/debian/build-deb.sh and deploy/rpm/build-rpm.sh both call this. The
# .spec still has to list the paths in %files, and
# Tests\Unit\Deployment\LinuxDesktopMetadataTest checks that the list and this script have
# not fallen out of step.
#
# Usage:
#   deploy/linux/install-desktop-metadata.sh --stage /path/to/stageroot --version 0.1.0.1850~beta #       --desktop-binary deploy/linux/dist/tabularr-desktop
#
# The binary is deploy/linux/build-desktop.sh's output. It is required, because the window and
# the server ship in one package. docs/DESKTOP.md "Linux" says why.
#
# Without these files a package has a description from `apt show` and no other identity: no
# menu entry, no icon, and a software center with nothing but a name to show. KDE Discover
# then names the file instead, as "tabularr_0", because QFileInfo::baseName truncates
# tabularr_0.1.0.1850~beta_amd64.deb at its first dot.

set -euo pipefail

STAGE=""
VERSION=""
DESKTOP_BINARY=""

while [ $# -gt 0 ]; do
    case "$1" in
    --stage)
        STAGE="$2"
        shift 2
        ;;
    --version)
        VERSION="$2"
        shift 2
        ;;
    --desktop-binary)
        DESKTOP_BINARY="$2"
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

log() { echo "[desktop-metadata] $*" >&2; }
die() {
    echo "[desktop-metadata] error: $*" >&2
    exit 1
}

[ -n "$STAGE" ] || die "--stage is required"
[ -n "$VERSION" ] || die "--version is required"
[ -n "$DESKTOP_BINARY" ] || die "--desktop-binary is required (deploy/linux/build-desktop.sh builds it)"
[ -f "$DESKTOP_BINARY" ] || die "the desktop binary is missing: $DESKTOP_BINARY"

APPSTREAM_ID="com.tabularr.tabularr"
DESKTOP_SRC="$LINUX_DIR/$APPSTREAM_ID.desktop"
METAINFO_SRC="$LINUX_DIR/$APPSTREAM_ID.metainfo.xml"
LAUNCHER_SRC="$LINUX_DIR/tabularr-ui.sh"
SERVICE_HELPER_SRC="$LINUX_DIR/tabularr-service.sh"
REFRESH_ICONS_SRC="$LINUX_DIR/refresh-icons.sh"
POLICY_ID="$APPSTREAM_ID.manage-service"
POLICY_SRC="$LINUX_DIR/$POLICY_ID.policy"
CLAIM_HELPER_SRC="$LINUX_DIR/tabularr-claim.sh"
CLAIM_POLICY_ID="$APPSTREAM_ID.claim"
CLAIM_POLICY_SRC="$LINUX_DIR/$CLAIM_POLICY_ID.policy"
# The icon theme sizes brand/logo/icons.py writes from the logo kit, laid out as the hicolor
# theme lays them out. They are not part of the payload, because desktop/ is not in the
# stager's allowlist, so they are read from the checkout here.
ICON_SRC="$APP_ROOT/desktop/icons/hicolor"
ICON_SIZES="16x16 22x22 24x24 32x32 48x48 64x64 96x96 128x128 256x256 512x512"

for f in "$DESKTOP_SRC" "$METAINFO_SRC" "$LAUNCHER_SRC" "$SERVICE_HELPER_SRC" "$REFRESH_ICONS_SRC" "$POLICY_SRC" "$CLAIM_HELPER_SRC" "$CLAIM_POLICY_SRC" "$ICON_SRC/scalable/apps/$APPSTREAM_ID.svg"; do
    [ -f "$f" ] || die "missing source file: $f"
done
for size in $ICON_SIZES; do
    [ -f "$ICON_SRC/$size/apps/$APPSTREAM_ID.png" ] || die "missing source file: $ICON_SRC/$size/apps/$APPSTREAM_ID.png"
done

# 0755 and in /usr/bin, because the desktop entry's Exec= names it bare and a menu entry
# that resolves to nothing does nothing when clicked.
install -D -m 0755 "$LAUNCHER_SRC" "$STAGE/usr/bin/tabularr-ui"

# The window the launcher starts. The path is the one tabularr-ui.sh names in
# DESKTOP_BINARY, and LinuxDesktopMetadataTest holds the two together.
install -D -m 0755 "$DESKTOP_BINARY" "$STAGE/opt/tabularr/desktop/tabularr-desktop"

# The window's Start Server and Stop Server run this helper through pkexec, and the action names
# its path, so polkit asks for an administrator's password for these two verbs on this one unit.
# The helper is root's, 0755, because pkexec runs it as root and nobody else may change it. The
# action is a file polkit reads when it is present, so a headless server without polkit installs
# it too and nothing reads it. src/service.rs holds the two paths, and LinuxDesktopMetadataTest
# holds them together.
install -D -m 0755 "$SERVICE_HELPER_SRC" "$STAGE/opt/tabularr/desktop/tabularr-service"
install -D -m 0644 "$POLICY_SRC" "$STAGE/usr/share/polkit-1/actions/$POLICY_ID.policy"

# The claim page's Enter the Claim Code runs this one, under an action of its own. src/claim.rs
# holds its two paths.
install -D -m 0755 "$CLAIM_HELPER_SRC" "$STAGE/opt/tabularr/desktop/tabularr-claim"
install -D -m 0644 "$CLAIM_POLICY_SRC" "$STAGE/usr/share/polkit-1/actions/$CLAIM_POLICY_ID.policy"

install -D -m 0644 "$DESKTOP_SRC" \
    "$STAGE/usr/share/applications/$APPSTREAM_ID.desktop"

# Every size under hicolor, which is where every desktop looks. A panel or a menu takes the
# size it draws at, so a 16 px entry is the small mark the logo guide draws for that size
# rather than the 256 px icon scaled down. The SVG serves any size between. /usr/share/pixmaps
# is the pre-theme location and is not used here.
for size in $ICON_SIZES; do
    install -D -m 0644 "$ICON_SRC/$size/apps/$APPSTREAM_ID.png" \
        "$STAGE/usr/share/icons/hicolor/$size/apps/$APPSTREAM_ID.png"
done
install -D -m 0644 "$ICON_SRC/scalable/apps/$APPSTREAM_ID.svg" \
    "$STAGE/usr/share/icons/hicolor/scalable/apps/$APPSTREAM_ID.svg"

# Each package runs this after an install or an upgrade, so a desktop that is signed in shows a
# changed logo at once rather than at its next sign-in.
install -D -m 0755 "$REFRESH_ICONS_SRC" "$STAGE/opt/tabularr/desktop/refresh-icons"

# The version is substituted rather than committed. The metainfo's <release> is what a
# software center shows as the version, and a literal in the XML would be a second place to
# remember at every release.
METAINFO_DEST="$STAGE/usr/share/metainfo/$APPSTREAM_ID.metainfo.xml"
mkdir -p "$(dirname "$METAINFO_DEST")"
grep -q '{{VERSION}}' "$METAINFO_SRC" \
    || die "no {{VERSION}} placeholder in $METAINFO_SRC - the release would ship a stale version"
sed -e "s/{{VERSION}}/$VERSION/" \
    -e "s/{{RELEASE_DATE}}/$(date -u +%Y-%m-%d)/" \
    "$METAINFO_SRC" >"$METAINFO_DEST"
chmod 0644 "$METAINFO_DEST"

# Validate when the tools are there, and never fail the build on it, as with lintian and
# rpmlint. Both are absent on a minimal build rig, and a build that cannot run a linter is
# not a build that produced a bad package.
if command -v desktop-file-validate >/dev/null; then
    desktop-file-validate "$STAGE/usr/share/applications/$APPSTREAM_ID.desktop" \
        && log "desktop entry validates" \
        || log "warning: desktop-file-validate had findings (above)"
fi
if command -v appstreamcli >/dev/null; then
    # --no-net, because the homepage URL is otherwise checked over the network, which turns
    # an offline build rig into a validation failure about nothing.
    appstreamcli validate --pedantic --no-net "$METAINFO_DEST" >&2 \
        && log "metainfo validates" \
        || log "warning: appstreamcli had findings (above)"
fi

log "installed the desktop entry, metainfo, icon, launcher and window for $APPSTREAM_ID"
