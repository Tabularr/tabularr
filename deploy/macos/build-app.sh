#!/bin/sh
#
# Builds Tabularr.app and Tabularr.dmg from the macOS server tarball and the window.
#
# It runs on a Mac, because the window links against the macOS SDK, which Apple's license ties to
# Apple hardware, and `hdiutil` makes the disk image. The server tarball comes from
# deploy/macos/stage-payload.sh on the build rig.
#
# Usage:
#   deploy/macos/build-app.sh --payload tabularr-<version>-macos-arm64.tar.gz \
#       [--window PATH] [--out DIR] [--app-only]
#   deploy/macos/build-app.sh --signed-app Tabularr-<version>.signed.tar.gz [--out DIR]
#
# Without --window it builds the window with cargo from desktop/. The bundle and the image land
# in deploy/macos/dist unless --out names another folder, and the last line on stdout is
# `DMG=<path>`.
#
# Every Mach-O file is signed ad hoc, which Apple silicon requires before it runs anything, and a
# downloaded image opens through System Settings' Open Anyway. See docs/PACKAGING.md "The macOS
# app".
#
# A Developer ID build takes two more steps, because its key stays on the build rig.
# --app-only stops before the image and packs the app as Tabularr-<version>.app.tar.gz, with
# `APP=<path>` as the last line, for deploy/macos/sign-app.sh --app. --signed-app makes the image
# from what that step returns, after checking that every Mach-O file carries the hardened runtime
# and one Team ID, and signs nothing. sign-app.sh --image then signs and notarizes the image.
#
# The app starts on MINIMUM_MACOS and later, and the build stops on any Mach-O file that needs a
# newer macOS.
#
# The layout:
#
#   Tabularr.app/Contents/Info.plist
#   Tabularr.app/Contents/MacOS/Tabularr                 the window
#   Tabularr.app/Contents/Resources/Tabularr.icns
#   Tabularr.app/Contents/Resources/server/              the tarball's tabularr/ folder
#
# The window registers the Server's launchd agent from Resources/server on its first open.

set -eu

# The oldest macOS the app starts on, the oldest release Apple still patches. The window links
# for it, Info.plist states it, and every Mach-O file in the bundle is checked against it. The
# Homebrew formula's `depends_on macos:` names the same release.
MINIMUM_MACOS=15.0

PAYLOAD=""
WINDOW=""
OUT=""
APP_ONLY=0
SIGNED_APP=""

while [ $# -gt 0 ]; do
    case "$1" in
    --payload)
        PAYLOAD="$2"
        shift 2
        ;;
    --window)
        WINDOW="$2"
        shift 2
        ;;
    --out)
        OUT="$2"
        shift 2
        ;;
    --app-only)
        APP_ONLY=1
        shift
        ;;
    --signed-app)
        SIGNED_APP="$2"
        shift 2
        ;;
    *)
        echo "unknown argument: $1" >&2
        exit 2
        ;;
    esac
done

MACOS_DIR="$(cd "$(dirname "$0")" && pwd -P)"
APP_ROOT="$(cd "$MACOS_DIR/../.." && pwd -P)"
OUT="${OUT:-$MACOS_DIR/dist}"

log() { echo "[build-app] $*" >&2; }
die() {
    echo "[build-app] error: $*" >&2
    exit 1
}

# Every Mach-O file under $1, whatever its mode, one path a line. A library need not be
# executable to load.
macho_files() {
    find "$1" -type f -exec file -F '|' {} + | sed -n 's/| *Mach-O.*$//p'
}

# The lowest macOS a Mach-O file starts on, from LC_BUILD_VERSION or the older
# LC_VERSION_MIN_MACOSX, the highest across a universal file's slices. It prints nothing for a
# file that carries neither.
macho_minimum() {
    otool -arch all -l "$1" | awk '
        $1 == "cmd" { build = ($2 == "LC_BUILD_VERSION" || $2 == "LC_VERSION_MIN_MACOSX"); next }
        build && ($1 == "minos" || $1 == "version") {
            split($2, v, "."); n = v[1] * 1000 + v[2]
            if (needs == "" || n > most) { most = n; needs = $2 }
            build = 0
        }
        END { if (needs != "") print needs }'
}

# Succeeds when version $1 is above version $2, comparing the major and then the minor number.
version_above() {
    awk -v a="$1" -v b="$2" 'BEGIN {
        split(a, x, "."); split(b, y, ".")
        if (x[1] + 0 != y[1] + 0) exit !(x[1] + 0 > y[1] + 0)
        exit !(x[2] + 0 > y[2] + 0)
    }'
}

# Makes Tabularr-$2.dmg from the app $1, which it moves into the image's folder, and prints the
# image's hash and path. dmg-window.DS_Store becomes the folder's .DS_Store, so Finder opens the
# image with Tabularr on the left and the Applications shortcut on the right, and a person drags
# from left to right. dmg-window.py writes that file and says how to change the layout.
make_image() {
    local stage dmg
    log "making the disk image"
    stage="$WORK/image"
    mkdir -p "$stage" "$OUT"
    mv "$1" "$stage/Tabularr.app"
    ln -s /Applications "$stage/Applications"
    cp "$MACOS_DIR/dmg-window.DS_Store" "$stage/.DS_Store"
    dmg="$OUT/Tabularr-$2.dmg"
    rm -f "$dmg"
    hdiutil create -quiet -volname Tabularr -srcfolder "$stage" -fs HFS+ -format UDZO -ov "$dmg"

    echo "SHA256=$(shasum -a 256 "$dmg" | cut -d' ' -f1)"
    echo "DMG=$dmg"
}

# Stops unless the app $1 verifies and every Mach-O file in it carries the hardened runtime and
# one Team ID. The Team ID itself is never printed.
check_developer_id() {
    local file info team teams=""
    codesign --verify --strict --deep "$1" || die "the signed app does not verify"
    macho_files "$1/Contents" > "$WORK/macho"
    while IFS= read -r file; do
        info="$(codesign -d --verbose=2 "$file" 2>&1)" || die "codesign cannot read ${file#"$1"/}"
        printf '%s\n' "$info" | grep -q '^CodeDirectory .*flags=0x[0-9a-f]*(.*runtime.*)' ||
            die "${file#"$1"/} is not signed with the hardened runtime"
        team="$(printf '%s\n' "$info" | sed -n 's/^TeamIdentifier=\([A-Z0-9]\{10\}\)$/\1/p')"
        [ -n "$team" ] || die "${file#"$1"/} carries no Team ID"
        teams="$teams$team
"
    done < "$WORK/macho"
    [ -n "$teams" ] || die "found no Mach-O file in the signed app"
    [ "$(printf '%s' "$teams" | sort -u | wc -l | tr -d ' ')" = 1 ] || die "the signed app's Mach-O files carry more than one Team ID"
}

[ "$(uname -s)" = "Darwin" ] || die "this script runs on a Mac"

if [ -n "$SIGNED_APP" ]; then
    [ -z "$PAYLOAD" ] && [ -z "$WINDOW" ] && [ "$APP_ONLY" = 0 ] || die "--signed-app takes no --payload, --window or --app-only"
    [ -f "$SIGNED_APP" ] || die "no signed app at $SIGNED_APP"
    NAME="$(basename "$SIGNED_APP")"
    VERSION="${NAME#Tabularr-}"
    VERSION="${VERSION%.signed.tar.gz}"
    [ "$NAME" = "Tabularr-$VERSION.signed.tar.gz" ] || die "the signed app's name is not Tabularr-<version>.signed.tar.gz: $NAME"
    WORK="$(mktemp -d "${TMPDIR:-/tmp}/tabularr-app.XXXXXX")"
    trap 'rm -rf "$WORK"' EXIT
    tar -xzf "$SIGNED_APP" -C "$WORK"
    log "checking the Developer ID signature"
    check_developer_id "$WORK/Tabularr.app"
    make_image "$WORK/Tabularr.app" "$VERSION"
    exit 0
fi

[ -n "$PAYLOAD" ] || die "--payload names the server tarball"
[ -f "$PAYLOAD" ] || die "no tarball at $PAYLOAD"

# The version is the tarball's, tabularr-<version>-macos-arm64.tar.gz.
NAME="$(basename "$PAYLOAD")"
VERSION="${NAME#tabularr-}"
VERSION="${VERSION%-macos-arm64.tar.gz}"
[ "$VERSION" != "$NAME" ] || die "the tarball's name does not carry a version: $NAME"
# CFBundleShortVersionString takes three numbers, and CFBundleVersion takes the build number.
SHORT="$(printf '%s' "$VERSION" | sed -E 's/^([0-9]+\.[0-9]+\.[0-9]+).*/\1/')"
BUILD="$(printf '%s' "$VERSION" | sed -E -n 's/^[0-9]+\.[0-9]+\.[0-9]+\.([0-9]+).*/\1/p')"
BUILD="${BUILD:-0}"

if [ -z "$WINDOW" ]; then
    command -v cargo >/dev/null || die "cargo is not installed, and no --window was given"
    # Only rustup's cargo reads desktop/rust-toolchain.toml. A cargo installed another way, such as
    # Homebrew's rust, compiles with its own version and says nothing, so the version it answers in
    # desktop/ is compared with the pin before anything compiles.
    PINNED_RUST="$(sed -n 's/^channel *= *"\([0-9][0-9.]*\)"$/\1/p' "$APP_ROOT/desktop/rust-toolchain.toml")"
    [ -n "$PINNED_RUST" ] || die "desktop/rust-toolchain.toml names no channel of the form 1.2.3"
    case "$(cd "$APP_ROOT/desktop" && cargo --version)" in
        "cargo $PINNED_RUST "*) ;;
        *) die "the cargo on the PATH answers \"$(cd "$APP_ROOT/desktop" && cargo --version)\" in desktop/, and desktop/rust-toolchain.toml pins Rust $PINNED_RUST. Only rustup's cargo follows the pin, so put rustup's cargo first on the PATH." ;;
    esac
    log "building the window for macOS $MINIMUM_MACOS and later"
    # A warning in Tabularr's own crate stops the build, as it does in deploy/linux/build-desktop.sh.
    # `cargo rustc` hands `-D warnings` to the crate itself and not to its dependencies, whose lints
    # Cargo caps. The refusal is safe because desktop/rust-toolchain.toml pins the compiler, which
    # rustup's cargo reads in desktop/, so a new Rust release cannot add a warning between two builds.
    (cd "$APP_ROOT/desktop" && MACOSX_DEPLOYMENT_TARGET="$MINIMUM_MACOS" cargo rustc --release --locked -- -D warnings >&2) ||
        die "the window did not compile, or it warned, see above"
    WINDOW="$APP_ROOT/desktop/target/release/TabularrShell"
fi
[ -x "$WINDOW" ] || die "no window binary at $WINDOW"

mkdir -p "$OUT"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/tabularr-app.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

APP="$WORK/Tabularr.app"
mkdir -p "$APP/Contents/MacOS" "$APP/Contents/Resources"
cp "$WINDOW" "$APP/Contents/MacOS/Tabularr"
chmod 0755 "$APP/Contents/MacOS/Tabularr"

log "unpacking the server"
tar -xzf "$PAYLOAD" -C "$WORK"
[ -x "$WORK/tabularr/deploy/macos/tabularr-agent.sh" ] || [ -f "$WORK/tabularr/deploy/macos/tabularr-agent.sh" ] ||
    die "the tarball carries no deploy/macos/tabularr-agent.sh"
mv "$WORK/tabularr" "$APP/Contents/Resources/server"

# The runtime cannot run on the build rig, so this is the one place the Mac's own check of the
# update feed's signature is proved.
SERVER="$APP/Contents/Resources/server"
log "checking the update feed's signing keys and the runtime's signature check"
"$SERVER/runtime/frankenphp/frankenphp" php-cli "$MACOS_DIR/../check-update-keys.php" "--app=$SERVER" >&2 ||
    die "the app could not check the update feed, see above"

# tools/prepare-release.php reads this from the finished image, and refuses one made from another
# tarball than the release's. The image has no build record of its own.
printf 'server-tarball-sha256 = %s\n' "$(shasum -a 256 "$PAYLOAD" | cut -d' ' -f1)" \
    > "$APP/Contents/Resources/server-tarball.txt"

# The server agent's first program. macOS names the app in Login Items and in the background
# notice only for a program with the app's Team ID, which a script cannot carry, so the app
# ships this Mach-O file in the script's place. See deploy/macos/launcher.c.
log "compiling the server agent's launcher"
cc -O2 -Wall -Wextra -Werror -mmacosx-version-min="$MINIMUM_MACOS" \
    -o "$APP/Contents/Resources/server/deploy/macos/Tabularr" "$MACOS_DIR/launcher.c"

# The tarball's server bundle icon, which brand/logo/build.py writes, so the window and every
# privacy prompt show one drawing.
ICON="$APP/Contents/Resources/server/deploy/macos/server-bundle/Tabularr.icns"
[ -f "$ICON" ] || die "the tarball carries no deploy/macos/server-bundle/Tabularr.icns"
cp "$ICON" "$APP/Contents/Resources/Tabularr.icns"

cat > "$APP/Contents/Info.plist" <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>CFBundleIdentifier</key>
    <string>com.tabularr.tabularr</string>
    <key>CFBundleName</key>
    <string>Tabularr</string>
    <key>CFBundleDisplayName</key>
    <string>Tabularr</string>
    <key>CFBundleExecutable</key>
    <string>Tabularr</string>
    <key>CFBundleIconFile</key>
    <string>Tabularr</string>
    <key>CFBundlePackageType</key>
    <string>APPL</string>
    <key>CFBundleInfoDictionaryVersion</key>
    <string>6.0</string>
    <key>CFBundleShortVersionString</key>
    <string>$SHORT</string>
    <key>CFBundleVersion</key>
    <string>$BUILD</string>
    <key>LSApplicationCategoryType</key>
    <string>public.app-category.video</string>
    <key>LSMinimumSystemVersion</key>
    <string>$MINIMUM_MACOS</string>
    <key>NSHighResolutionCapable</key>
    <true/>
    <key>NSHumanReadableCopyright</key>
    <string>Copyright © 2023-2026 Christian Malazarte. Licensed under AGPL-3.0-or-later.</string>
</dict>
</plist>
PLIST
plutil -lint "$APP/Contents/Info.plist" >/dev/null || die "Info.plist is not a valid property list"

# A file built for a newer macOS than the stated minimum would refuse to start there.
log "checking every Mach-O file against macOS $MINIMUM_MACOS"
MACHO="$(macho_files "$APP/Contents")"
[ -n "$MACHO" ] || die "file found no Mach-O file in the bundle, not even the window"
printf '%s\n' "$MACHO" | while IFS= read -r file; do
    needs="$(macho_minimum "$file")"
    [ -n "$needs" ] || die "${file#"$APP"/} names no minimum macOS"
    if version_above "$needs" "$MINIMUM_MACOS"; then
        die "${file#"$APP"/} needs macOS $needs, above the stated $MINIMUM_MACOS"
    fi
    log "  ${file#"$APP"/}: macOS $needs"
done

# The tarball's server bundle carries the release's Developer ID signature, which an ad-hoc
# signature of its frankenphp would break, so it leaves. deploy/run-app.sh builds one ad hoc for an
# app signed here, and deploy/macos/sign-app.sh --app adds a signed one for a Developer ID app.
rm -rf "$APP/Contents/Resources/server/deploy/macos/server-bundle/Tabularr.app"

# Nested code is signed before the bundle that seals it.
log "signing ad hoc"
macho_files "$APP/Contents/Resources/server" | while IFS= read -r file; do
    codesign --force --sign - --timestamp=none "$file"
done
codesign --force --sign - --timestamp=none "$APP"
codesign --verify --strict "$APP" || die "the signed bundle does not verify"

if [ "$APP_ONLY" = 1 ]; then
    # COPYFILE_DISABLE keeps macOS's tar from adding a ._ file for each extended attribute.
    PACKED="$OUT/Tabularr-$VERSION.app.tar.gz"
    COPYFILE_DISABLE=1 tar -C "$WORK" -czf "$PACKED" Tabularr.app
    echo "SHA256=$(shasum -a 256 "$PACKED" | cut -d' ' -f1)"
    echo "APP=$PACKED"
    exit 0
fi

make_image "$APP" "$VERSION"
