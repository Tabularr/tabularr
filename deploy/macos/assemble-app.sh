#!/usr/bin/env bash
#
# Assembles Tabularr.app and its disk image on the Linux build rig, from the window and the launcher
# a Mac with Apple silicon built, because the signing identity stays on the rig.
# deploy/macos/build-app.sh does the same on a Mac. docs/PACKAGING.md "The macOS app" has the whole
# route.
#
# Usage, on the build rig:
#   deploy/macos/assemble-app.sh --payload tabularr-<version>-macos-arm64.tar.gz \
#       --window TabularrShell --launcher Tabularr [--out DIR]
#   deploy/macos/assemble-app.sh --signed-app Tabularr-<version>.signed.tar.gz [--out DIR]
#
# --payload packs Tabularr-<version>.app.tar.gz for deploy/macos/sign-app.sh --app, which signs
# every Mach-O file with the Developer ID, so nothing here signs. The bundle is laid out as
# build-app.sh lays it out, its Info.plist is the one build-app.sh writes, read from that script so
# the two cannot part, and a Mach-O file that needs a newer macOS than build-app.sh's MINIMUM_MACOS
# stops it. The window and the launcher are the files of .github/ci/runtime-build.sh macos-window,
# which the rig checks before this runs, by their SHA-256 beside the Mac's or by the attestation of
# GitHub's runner. The last line on stdout is `APP=<path>`.
#
# --signed-app makes Tabularr-<version>.dmg from what sign-app.sh --app returns, for
# sign-app.sh --image. The image holds the app, a link to /Applications, and
# deploy/macos/dmg-window.DS_Store as its folder's .DS_Store, as build-app.sh's image does.
# hdiutil runs on macOS alone, so a Fedora container, pinned by digest, makes an HFS+ volume with
# mkfs.hfsplus, fills it with Mozilla's libdmg-hfsplus at a pinned commit, which keeps each file's
# mode, and writes the compressed image, as Mozilla makes Firefox's. The image is packed with zlib,
# as hdiutil packs build-app.sh's, because tools/prepare-release.php reads the app's build out of
# the image and PHP unpacks zlib without a further extension, where the tool's own choice is bzip2.
# It needs Podman, as deploy/linux/build-frankenphp.sh does. The last line on stdout is
# `DMG=<path>`.

set -euo pipefail

FEDORA_IMAGE="registry.fedoraproject.org/fedora@sha256:1ace973b468d2a1c986dfe3d29ae1525937af78b13877e45028a5aa955044bcf"
LIBDMG_COMMIT="fa1f1561cad074f5bd75811d3914a4d6191679e1"
LIBDMG_URL="https://codeload.github.com/mozilla/libdmg-hfsplus/tar.gz/$LIBDMG_COMMIT"
LIBDMG_SHA256="edfd8feffd2a4115405116ab1d96e3f25e00e7be7a334ac1851aff02077844e1"

PAYLOAD=""
WINDOW=""
LAUNCHER=""
SIGNED_APP=""
OUT=""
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
    --launcher)
        LAUNCHER="$2"
        shift 2
        ;;
    --signed-app)
        SIGNED_APP="$2"
        shift 2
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
BUILD_APP="$MACOS_DIR/build-app.sh"

log() { echo "[assemble-app] $*" >&2; }
WORK=""
trap '[ -z "$WORK" ] || rm -rf "$WORK"' EXIT
die() {
    echo "[assemble-app] error: $*" >&2
    exit 1
}

[ "$(uname -s)" = Linux ] || die "this script runs on the Linux build rig. On a Mac, deploy/macos/build-app.sh builds the app"
command -v python3 >/dev/null || die "python3 is not installed"
MINIMUM_MACOS="$(sed -n 's/^MINIMUM_MACOS=\([0-9.]*\)$/\1/p' "$BUILD_APP")"
[ -n "$MINIMUM_MACOS" ] || die "$BUILD_APP names no MINIMUM_MACOS"

# Each Mach-O file under $1, one path a line, by its magic number, because a library need not be
# executable to load.
macho_files() {
    find "$1" -type f -print0 | while IFS= read -r -d '' file; do
        case "$(od -An -tx1 -N4 "$file" 2>/dev/null | tr -d ' \n')" in
        cffaedfe | cefaedfe | cafebabe | cafebabf) printf '%s\n' "$file" ;;
        esac
    done
}

# Succeeds when version $1 is above version $2, comparing the major and then the minor number.
version_above() {
    awk -v a="$1" -v b="$2" 'BEGIN {
        split(a, x, "."); split(b, y, ".")
        if (x[1] + 0 != y[1] + 0) exit !(x[1] + 0 > y[1] + 0)
        exit !(x[2] + 0 > y[2] + 0)
    }'
}

# Writes the app's Info.plist to $1 from the heredoc build-app.sh writes it with, with the version
# $2, the build number $3, and the minimum macOS filled in as the shell fills them in there.
write_info_plist() {
    local template
    template="$(sed -n '/^cat > "\$APP\/Contents\/Info.plist" <<PLIST$/,/^PLIST$/p' "$BUILD_APP" | sed '1d;$d')"
    [ -n "$template" ] || die "found no Info.plist in $BUILD_APP"
    template="${template//\$SHORT/$2}"
    template="${template//\$BUILD/$3}"
    template="${template//\$MINIMUM_MACOS/$MINIMUM_MACOS}"
    case "$template" in *'$'*) die "the Info.plist of $BUILD_APP names a value this script does not fill in" ;; esac
    printf '%s\n' "$template" > "$1"
    python3 -c 'import plistlib, sys; plistlib.load(open(sys.argv[1], "rb"))' "$1" ||
        die "Info.plist is not a valid property list"
}

assemble_app() {
    local name version short build app server icon packed file needs count=0
    [ -f "$PAYLOAD" ] || die "no tarball at $PAYLOAD"
    [ -f "$WINDOW" ] || die "--window names the window a Mac built, TabularrShell"
    [ -f "$LAUNCHER" ] || die "--launcher names the server agent's launcher a Mac built, Tabularr"
    name="$(basename "$PAYLOAD")"
    version="${name#tabularr-}"
    version="${version%-macos-arm64.tar.gz}"
    [ "$version" != "$name" ] || die "the tarball's name does not carry a version: $name"
    # CFBundleShortVersionString takes three numbers, and CFBundleVersion takes the build number.
    short="$(printf '%s' "$version" | sed -E 's/^([0-9]+\.[0-9]+\.[0-9]+).*/\1/')"
    build="$(printf '%s' "$version" | sed -E -n 's/^[0-9]+\.[0-9]+\.[0-9]+\.([0-9]+).*/\1/p')"
    build="${build:-0}"
    OUT="${OUT:-$(cd "$(dirname "$PAYLOAD")" && pwd)}"

    WORK="$(mktemp -d "${TMPDIR:-/tmp}/tabularr-assemble.XXXXXX")"
    app="$WORK/Tabularr.app"
    mkdir -p "$app/Contents/MacOS" "$app/Contents/Resources"
    install -m 0755 "$WINDOW" "$app/Contents/MacOS/Tabularr"

    log "unpacking the server"
    tar -xzf "$PAYLOAD" -C "$WORK"
    [ -f "$WORK/tabularr/deploy/macos/tabularr-agent.sh" ] || die "the tarball carries no deploy/macos/tabularr-agent.sh"
    mv "$WORK/tabularr" "$app/Contents/Resources/server"
    server="$app/Contents/Resources/server"

    # tools/prepare-release.php reads this from the finished image, as build-app.sh writes it.
    printf 'server-tarball-sha256 = %s\n' "$(sha256sum "$PAYLOAD" | cut -d' ' -f1)" > "$app/Contents/Resources/server-tarball.txt"

    # The server agent's first program, compiled from deploy/macos/launcher.c on the runner.
    install -m 0755 "$LAUNCHER" "$server/deploy/macos/Tabularr"

    icon="$server/deploy/macos/server-bundle/Tabularr.icns"
    [ -f "$icon" ] || die "the tarball carries no deploy/macos/server-bundle/Tabularr.icns"
    cp "$icon" "$app/Contents/Resources/Tabularr.icns"

    write_info_plist "$app/Contents/Info.plist" "$short" "$build"

    # The tarball's server bundle carries its own signature, and sign-app.sh --app adds the app's.
    rm -rf "$server/deploy/macos/server-bundle/Tabularr.app"

    log "checking every Mach-O file against macOS $MINIMUM_MACOS"
    while IFS= read -r file; do
        count=$((count + 1))
        needs="$(python3 "$MACOS_DIR/macho-minimum.py" "$file" | sed 's/.*: //')" || die "${file#"$app"/} names no minimum macOS"
        if version_above "$needs" "$MINIMUM_MACOS"; then
            die "${file#"$app"/} needs macOS $needs, above the stated $MINIMUM_MACOS"
        fi
        log "  ${file#"$app"/}: macOS $needs"
    done < <(macho_files "$app/Contents")
    [ "$count" -eq 3 ] || die "found $count Mach-O files where the window, the launcher, and frankenphp make 3"

    mkdir -p "$OUT"
    packed="$OUT/Tabularr-$version.app.tar.gz"
    tar -C "$WORK" --owner=0 --group=0 --numeric-owner -czf "$packed" Tabularr.app
    chmod 0644 "$packed"
    echo "SHA256=$(sha256sum "$packed" | cut -d' ' -f1)"
    echo "APP=$packed"
}

# Runs in the Fedora container: builds libdmg-hfsplus from the pinned archive, makes the HFS+
# volume from the image's folder, and writes the compressed image.
CONTAINER_SCRIPT='set -euo pipefail
dnf -q -y install hfsplus-tools cmake gcc gcc-c++ make zlib-devel bzip2-devel openssl-devel >/dev/null
echo "$LIBDMG_SHA256  /work/libdmg.tar.gz" | sha256sum -c - >/dev/null
mkdir -p /tmp/libdmg && tar -xzf /work/libdmg.tar.gz -C /tmp/libdmg --strip-components=1
cmake -S /tmp/libdmg -B /tmp/libdmg/build -DCMAKE_BUILD_TYPE=Release >/dev/null
cmake --build /tmp/libdmg/build -j"$(nproc)" >/dev/null 2>&1
mkdir -p /tmp/image && tar -xf /work/image.tar -C /tmp/image
size=$(( $(du -sk /tmp/image | cut -f1) * 1024 * 12 / 10 + 16 * 1024 * 1024 ))
truncate -s "$size" /tmp/volume.hfs
mkfs.hfsplus -v Tabularr /tmp/volume.hfs >/dev/null
/tmp/libdmg/build/hfs/hfsplus /tmp/volume.hfs addall /tmp/image --symlinks clone_link --special-modes no >/dev/null
/tmp/libdmg/build/hfs/hfsplus /tmp/volume.hfs symlink /Applications /Applications
/tmp/libdmg/build/hfs/hfsplus /tmp/volume.hfs ls /
/tmp/libdmg/build/dmg/dmg --compression zlib build /tmp/volume.hfs /work/Tabularr.dmg >/dev/null'

make_image() {
    local name version image dmg
    [ -f "$SIGNED_APP" ] || die "no signed app at $SIGNED_APP"
    name="$(basename "$SIGNED_APP")"
    version="${name#Tabularr-}"
    version="${version%.signed.tar.gz}"
    [ "$name" = "Tabularr-$version.signed.tar.gz" ] || die "the signed app's name is not Tabularr-<version>.signed.tar.gz: $name"
    command -v podman >/dev/null || die "podman not found (apt-get install podman)"
    command -v curl >/dev/null || die "curl is not installed"
    OUT="${OUT:-$(cd "$(dirname "$SIGNED_APP")" && pwd)}"

    WORK="$(mktemp -d "${TMPDIR:-/tmp}/tabularr-image.XXXXXX")"
    curl -fsSL --proto '=https' -o "$WORK/libdmg.tar.gz" "$LIBDMG_URL" || die "could not download libdmg-hfsplus from $LIBDMG_URL"
    echo "$LIBDMG_SHA256  $WORK/libdmg.tar.gz" | sha256sum -c - >/dev/null || die "libdmg-hfsplus is not the pinned archive"

    # The image's folder: the app, keeping the modes the signed tarball holds, and the window layout.
    image="$WORK/image"
    mkdir -p "$image"
    tar -xzf "$SIGNED_APP" -C "$image"
    [ -d "$image/Tabularr.app" ] || die "the signed tarball holds no Tabularr.app"
    install -m 0644 "$MACOS_DIR/dmg-window.DS_Store" "$image/.DS_Store"
    tar -C "$image" --owner=0 --group=0 --numeric-owner -cf "$WORK/image.tar" .

    log "making the disk image in $FEDORA_IMAGE"
    podman run --rm --network host --env "LIBDMG_SHA256=$LIBDMG_SHA256" --volume "$WORK:/work" \
        "$FEDORA_IMAGE" bash -c "$CONTAINER_SCRIPT" >&2 || die "the container could not make the image, see above"
    [ -s "$WORK/Tabularr.dmg" ] || die "the container wrote no image"
    [ "$(tail -c 512 "$WORK/Tabularr.dmg" | head -c 4)" = koly ] || die "the image is not a UDIF disk image"

    mkdir -p "$OUT"
    dmg="$OUT/Tabularr-$version.dmg"
    mv -f "$WORK/Tabularr.dmg" "$dmg"
    chmod 0644 "$dmg"
    echo "SHA256=$(sha256sum "$dmg" | cut -d' ' -f1)"
    echo "DMG=$dmg"
}

if [ -n "$SIGNED_APP" ]; then
    [ -z "$PAYLOAD" ] && [ -z "$WINDOW" ] && [ -z "$LAUNCHER" ] || die "--signed-app takes no --payload, --window or --launcher"
    make_image
else
    [ -n "$PAYLOAD" ] || die "--payload names the server tarball, or --signed-app the app sign-app.sh --app signed"
    assemble_app
fi
