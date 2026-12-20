#!/bin/bash
#
# Replaces Tabularr.app with the release in a disk image the app downloaded, and starts the new app.
#
# The server's Install Update runs this, detached and in a session of its own, once the image's
# SHA-256 matched the one the signed update feed names. This script checks what the SHA-256 cannot:
# that the app in the image carries the Developer ID of the same team as the installed app, passes
# `codesign --verify --strict` against that team, is accepted by Gatekeeper as notarized, and is the
# version the feed named. Then it copies the new app beside the old one, quits the window, swaps the
# two folders in one step, and opens the new app, whose first open copies its server and registers
# the agent again, which restarts the server on the new version, as DESKTOP.md "macOS" says.
#
# A Mac that restarts or a script that is killed can stop this at any line. Before the swap the old
# app is whole in its place, and after it the new one is. The next run deletes what a stopped one
# left, and so does run-app.sh when the server starts again.
#
# It writes how far it came to the file --outcome names, in the form Setup writes on Windows and
# src/Updates/UpdateOutcome.php reads: `checked` once nothing is left that stops it before the swap,
# or `refused` and the reason. The app's Install Update task waits for one of the two.
#
# Usage: update-app.sh --image FILE.dmg --app /Applications/Tabularr.app --version 0.3.0.200-beta --outcome FILE

set -u

IMAGE=""
APP=""
VERSION=""
OUTCOME=""
while [ $# -gt 0 ]; do
    case "$1" in
    --image) IMAGE="$2"; shift 2 ;;
    --app) APP="$2"; shift 2 ;;
    --version) VERSION="$2"; shift 2 ;;
    --outcome) OUTCOME="$2"; shift 2 ;;
    *) echo "unknown argument: $1" >&2; exit 2 ;;
    esac
done
[ -n "$IMAGE" ] && [ -n "$APP" ] && [ -n "$VERSION" ] && [ -n "$OUTCOME" ] || { echo "usage: update-app.sh --image --app --version --outcome" >&2; exit 2; }

# The server names an app that was moved or renamed since it opened by its device and inode numbers.
case "$APP" in /.vol/*) APP="$(cd "$APP" 2>/dev/null && pwd -P)" ;; esac

# The time the app's task has to write its last state after `checked`, before the window quits.
GRACE_SECONDS="${TABULARR_UPDATE_GRACE_SECONDS:-5}"
MOUNT="$(mktemp -d "${TMPDIR:-/tmp}/tabularr-update.XXXXXX")"
PARENT="$(dirname "$APP")"
STAGED="$PARENT/.Tabularr.app.update-$$"
OLD="$PARENT/.Tabularr.app.old-$$"

# Written under another name first, so the app never reads half of it.
say() {
    printf '%s\r\n%s' "$1" "$2" > "$OUTCOME.new" && mv -f "$OUTCOME.new" "$OUTCOME"
    echo "$1${2:+: $2}"
}

clean_up() {
    hdiutil detach "$MOUNT" -force -quiet >/dev/null 2>&1
    rmdir "$MOUNT" 2>/dev/null
    rm -rf "$STAGED"
    rm -f "$IMAGE"
}

refuse() {
    say refused "$1"
    clean_up
    exit 3
}

# Whether the script with this process number still runs, so its folders are in use.
still_runs() {
    case "$(ps -p "$1" -o command= 2>/dev/null)" in *update-app.sh*) return 0 ;; *) return 1 ;; esac
}

# Deletes the copies of the app and lets go of the disk images that a stopped update left.
clean_up_stopped_updates() {
    local left
    for left in "$PARENT"/.Tabularr.app.update-* "$PARENT"/.Tabularr.app.old-*; do
        [ -d "$left" ] && ! still_runs "${left##*-}" && rm -rf "$left"
    done
    for left in "${TMPDIR:-/tmp}"/tabularr-update.*; do
        [ -d "$left" ] && [ "$left" != "$MOUNT" ] || continue
        hdiutil detach "$left" -force -quiet >/dev/null 2>&1
        rmdir "$left" 2>/dev/null
    done
}

# Exchanges two folders in one step, so there is an app in its place at every moment. No command
# of macOS does it, so JavaScript for Automation calls renamex_np with RENAME_SWAP, which is 2.
# APFS has the swap, and every startup volume is APFS. HFS+, ExFAT, and FAT answer that they do not.
swap_folders() {
    [ "$(osascript -l JavaScript -e 'function run(folders) { ObjC.bindFunction("renamex_np", ["int", ["char *", "char *", "unsigned int"]]); return $.renamex_np(folders[0], folders[1], 2); }' "$1" "$2" 2>/dev/null)" = 0 ]
}

team_of() {
    codesign -dv "$1" 2>&1 | sed -n 's/^TeamIdentifier=//p'
}

# Whether every file the signature covers is there and unchanged, signed by the installed app's team.
is_sealed() {
    codesign --verify --deep --strict -R="anchor apple generic and certificate leaf[subject.OU] = \"$TEAM\"" "$1" >/dev/null 2>&1
}

clean_up_stopped_updates

hdiutil attach "$IMAGE" -nobrowse -readonly -noautoopen -mountpoint "$MOUNT" -quiet \
    || refuse "macOS could not open the downloaded disk image, so nothing was installed."
NEW="$MOUNT/Tabularr.app"
[ -d "$NEW/Contents/MacOS" ] || refuse "The disk image holds no Tabularr app, so nothing was installed."

TEAM="$(team_of "$APP")"
case "$TEAM" in
"" | "not set")
    refuse "This Tabularr app has no Developer ID signature to compare the update with, so nothing was installed. Install the update from its disk image yourself."
    ;;
esac
[ "$(team_of "$NEW")" = "$TEAM" ] \
    || refuse "The app in the disk image is not signed by the developer who signed this one, so nothing was installed."
is_sealed "$NEW" \
    || refuse "The app in the disk image does not pass its signature check, so nothing was installed."
spctl --assess --type execute "$NEW" >/dev/null 2>&1 \
    || refuse "macOS does not accept the app in the disk image as notarized, so nothing was installed."

# The bundle names the version's first three numbers and its build number apart.
NUMBERS="${VERSION%%-*}"
WANT_SHORT="$(echo "$NUMBERS" | cut -d. -f1-3)"
WANT_BUILD="$(echo "$NUMBERS" | cut -s -d. -f4)"
SHORT="$(defaults read "$NEW/Contents/Info" CFBundleShortVersionString 2>/dev/null)"
BUILD="$(defaults read "$NEW/Contents/Info" CFBundleVersion 2>/dev/null)"
[ "$SHORT" = "$WANT_SHORT" ] && { [ -z "$WANT_BUILD" ] || [ "$BUILD" = "$WANT_BUILD" ]; } \
    || refuse "The app in the disk image is version $SHORT ($BUILD) rather than $VERSION, so nothing was installed."

# Copied beside the installed app first, so the two folders change places on one volume.
rm -rf "$STAGED"
# On a nearly full disk ditto can leave out the files that do not fit and answer 0, measured on
# macOS 27, so the copy is checked as the image's app was.
ditto "$NEW" "$STAGED" && is_sealed "$STAGED" \
    || refuse "The new app could not be copied into $PARENT, so nothing was installed."

say checked "$VERSION"
sleep "$GRACE_SECONDS"

# The processes of the window, which run this app's own program file. The server's runtime bundle is
# named Tabularr too and is another file, and the path `ps` prints is the one a process started
# with, which an app renamed while it is open no longer has.
window_processes() {
    lsof -a -d txt -t -- "$APP/Contents/MacOS/Tabularr" 2>/dev/null
}

for pid in $(window_processes); do
    kill -TERM "$pid" 2>/dev/null
done
for _ in 1 2 3 4 5 6 7 8 9 10; do
    [ -n "$(window_processes)" ] || break
    sleep 1
done

# A sign-out ends every process with a signal first, which waits until the app is in its place.
trap '' HUP INT TERM
if swap_folders "$STAGED" "$APP"; then
    rm -rf "$STAGED"
elif mv "$APP" "$OLD" && mv "$STAGED" "$APP"; then
    # A stop between these two renames leaves no app in its place, and run-app.sh puts the old one
    # back when the server starts again.
    rm -rf "$OLD"
else
    [ -d "$APP" ] || mv "$OLD" "$APP"
    say refused "The new app could not take the place of the old one in $PARENT, so the old one stays."
    open "$APP"
    clean_up
    exit 1
fi

open "$APP"
clean_up
echo "installed: $VERSION"
exit 0
