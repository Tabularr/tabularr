#!/bin/sh
#
# The host's half of tools/upload-website.php. That command sends this file over SSH on standard input
# and runs one subcommand of it:
#
#   sh -s -- facts    FOLDER UPLOADS WEB_ROOT MODE KEPT
#   sh -s -- stage    FOLDER UPLOADS WEB_ROOT MODE KEPT ID SHA256 SIZE
#   sh -s -- verify   FOLDER UPLOADS WEB_ROOT MODE KEPT ID
#   sh -s -- probe    FOLDER UPLOADS WEB_ROOT MODE KEPT NAME
#   sh -s -- unprobe  FOLDER UPLOADS WEB_ROOT MODE KEPT NAME
#   sh -s -- switch   FOLDER UPLOADS WEB_ROOT MODE KEPT ID KEEP [back] [preview]
#   sh -s -- status   FOLDER UPLOADS WEB_ROOT MODE KEPT
#   sh -s -- linktest FOLDER UPLOADS WEB_ROOT MODE KEPT NAME
#   sh -s -- unlinktest FOLDER UPLOADS WEB_ROOT MODE KEPT NAME
#   sh -s -- runtimes FOLDER UPLOADS WEB_ROOT MODE KEPT [SHA256/NAME ...]
#   sh -s -- runtime  FOLDER UPLOADS WEB_ROOT MODE KEPT SHA256/NAME RUN
#
# FOLDER is the website's folder, which holds the web root, relative to the home folder. UPLOADS holds
# one folder for each upload. MODE is symlink or rename. KEPT lists, with commas, what the website keeps
# between uploads, such as private. The command checks every argument before it sends one, so none
# needs quoting. Each line this prints that starts with a word and a colon is read by the command.
# A switch with back is a rollback, which leaves the live upload set aside, and a switch with preview may
# put a preview build live, which the command asks for only when --allow-preview names one.
# runtimes and runtime keep the pinned runtime files that a build downloads in UPLOADS/runtime, apart from
# every upload, so no switch or deletion of an upload takes them away, and each web root reaches them by a
# link named runtime.

set -u
umask 022
LC_ALL=C
export LC_ALL
# Names are split at line ends alone, so a name with a space stays one name.
NL='
'
IFS=$NL

fail() {
    echo "refused: $*"
    exit 1
}

[ $# -ge 6 ] || fail "too few arguments"
ACTION=$1
FOLDER=$2
UPLOADS=$3
WEB_ROOT=$4
MODE=$5
KEPT=$(printf '%s' "$6" | tr ',' '\n' | sed '/^none$/d')
shift 6
cd "$HOME" || fail "the home folder cannot be opened"
LIVE_LINK="$UPLOADS/live"
LOCK="$UPLOADS/.lock"
# The switch under way, which a later run finishes when a kill stopped it.
JOURNAL="$UPLOADS/.switching"
# Each upload that went live, oldest first. A rollback leaves the last one.
HISTORY="$UPLOADS/.history"
# Each upload a rollback left, which a switch with no upload named passes by.
ASIDE="$UPLOADS/.set-aside"
# In an upload that went live once, so its check allows what the host wrote into it while it served.
SERVED=.upload.served
# The pinned runtimes, each in a folder named for its SHA-256, which nothing here ever deletes.
RUNTIMES="$UPLOADS/runtime"
TOKEN=""
CLEANUP=""

# The path from a folder back to the home folder, such as ../.. for domains/example.com.
up_from() {
    printf '%s' "$1" | sed 's#[^/][^/]*#..#g'
}

# The id of the upload that is live, or nothing when no upload of this command is.
live_id() {
    if [ "$MODE" = symlink ]; then
        [ -L "$LIVE_LINK" ] && basename "$(readlink "$LIVE_LINK")"
    elif [ -f "$FOLDER/.upload.id" ]; then
        cat "$FOLDER/.upload.id"
    fi
}

# Gives the lock back, and removes what a step that did not finish left.
release() {
    [ -n "$CLEANUP" ] && rm -rf $CLEANUP
    [ -n "$TOKEN" ] && [ "$(readlink "$LOCK" 2>/dev/null)" = "$TOKEN" ] && rm -f "$LOCK"
    return 0
}

# Takes the lock of this website's uploads until the script ends. The lock is a link whose target names
# the run and its time, made in one step, so no run ever sees a lock without its owner. A lock whose run
# is gone, or older than 15 minutes, belongs to a run that was cut off. Answers 1 when a run holds it.
take_lock() {
    mkdir -p "$UPLOADS" || fail "$UPLOADS cannot be made"
    # The web server passes through this folder to reach the live tree.
    chmod 755 "$UPLOADS" || fail "$UPLOADS cannot be given mode 755"
    # A folder is the lock of an earlier version of this script.
    [ -d "$LOCK" ] && [ ! -L "$LOCK" ] && rm -rf "$LOCK"
    TOKEN="$$-$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    if ! ln -s "$TOKEN" "$LOCK" 2>/dev/null; then
        holder=$(readlink "$LOCK" 2>/dev/null)
        if [ -n "$holder" ] && kill -0 "${holder%%-*}" 2>/dev/null && [ -z "$(find "$LOCK" -maxdepth 0 -mmin +15 2>/dev/null)" ]; then
            HELD_SINCE=${holder#*-}
            TOKEN=""
            return 1
        fi
        # A run that ended took its lock with it, so a lock still there with its run gone was cut off.
        if [ -n "$holder" ] && [ "$(readlink "$LOCK" 2>/dev/null)" = "$holder" ]; then
            rm -f "$LOCK"
            echo "note: a lock of ${holder#*-} was left by a run that was cut off, and is taken away"
        fi
        if ! ln -s "$TOKEN" "$LOCK" 2>/dev/null; then
            HELD_SINCE=$(readlink "$LOCK" 2>/dev/null | sed 's/^[0-9]*-//')
            TOKEN=""
            return 1
        fi
    fi
    trap 'release' EXIT
    # A dropped connection ends every action but a switch, which the caller has made deaf to it.
    [ "$ACTION" = switch ] || trap 'release; exit 1' HUP INT TERM PIPE
    return 0
}

lock() {
    take_lock || fail "another upload of this website runs since ${HELD_SINCE:-a moment ago}. Wait for it, or run this again in 15 minutes"
    heal
}

# Every name at the top of a tree, one for each line, hidden names included.
top_names() {
    (cd "$1" && for name in * .[!.]* ..?*; do [ -e "$name" ] || [ -L "$name" ] && printf '%s\n' "$name"; done)
}

# The names at the top of an upload that go live, without its own files.
tree_names() {
    top_names "$1" | grep -v -x -e .upload.id -e .upload.json -e .upload.sha256 -e "$SERVED"
}

is_kept() {
    for kept in $KEPT; do
        [ "$1" = "$kept" ] && return 0
    done
    return 1
}

# Whether the first id sorts before the second. An id starts with its time, so this is older.
older() {
    [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | sort | sed -n 1p)" = "$1" ]
}

# Where a tree's link to a kept folder leads. A switch by symlinks keeps it in FOLDER. A switch by renames
# moves FOLDER itself, so it keeps it in UPLOADS/kept and the link names it from the home folder.
kept_target() {
    if [ "$MODE" = symlink ]; then
        printf '%s/%s/%s' "$(up_from "$1")" "$FOLDER" "$2"
    else
        printf '%s/%s/kept/%s' "$HOME" "$UPLOADS" "$2"
    fi
}

# Where a web root's link to the runtimes leads. A sealed upload of a switch by symlinks never moves, so
# its link names the folder from where it stands. A tree that moves, the website folder or an upload of
# a switch by renames, names it from the home folder.
runtime_target() {
    if [ "$MODE" = symlink ] && [ "$1" != "$FOLDER" ]; then
        printf '%s/%s' "$(up_from "$1/$WEB_ROOT")" "$RUNTIMES"
    else
        printf '%s/%s' "$HOME" "$RUNTIMES"
    fi
}

# Gives a tree's web root its link to the runtimes, which no upload carries.
link_runtimes() {
    [ -d "$1/$WEB_ROOT" ] || return 0
    [ -L "$1/$WEB_ROOT/runtime" ] && return 0
    [ -e "$1/$WEB_ROOT/runtime" ] && fail "$1/$WEB_ROOT/runtime is there, and only the link to $RUNTIMES may be"
    ln -s "$(runtime_target "$1")" "$1/$WEB_ROOT/runtime" || fail "$1/$WEB_ROOT/runtime cannot be linked"
    echo "linked: $1/$WEB_ROOT/runtime"
}

# Splits a pin, SHA256/NAME, into PIN_SHA and PIN_NAME, and refuses any other word before it names a path.
pin_parts() {
    PIN_SHA=${1%%/*}
    PIN_NAME=${1#*/}
    printf '%s\n' "$PIN_SHA" | grep -q -x '[0-9a-f]\{64\}' || fail "$1 is no runtime"
    printf '%s\n' "$PIN_NAME" | grep -q -x '[A-Za-z0-9][A-Za-z0-9._-]*' || fail "$1 is no runtime"
}

# Swaps two folders in one step with Linux's renameat2, which needs python3. It answers 1 where the
# host cannot, and then nothing moved.
exchange() {
    command -v python3 >/dev/null 2>&1 || return 1
    python3 - "$1" "$2" <<'PY'
import ctypes, os, sys
libc = ctypes.CDLL(None, use_errno=True)
swap = getattr(libc, "renameat2", None)
sys.exit(1 if swap is None or swap(-100, os.fsencode(sys.argv[1]), -100, os.fsencode(sys.argv[2]), 2) != 0 else 0)
PY
}

# Each sealed upload's id, oldest first. An id starts with a digit, which leaves out the live link.
uploads() {
    [ -d "$UPLOADS" ] || return 0
    ls -1 "$UPLOADS" | while read -r name; do
        case "$name" in [0-9]*) [ -f "$UPLOADS/$name/.upload.id" ] && [ ! -L "$UPLOADS/$name" ] && printf '%s\n' "$name" ;; esac
    done | sort
}

# Whether an upload is there to switch to: a sealed folder, or the folder itself when it is live by renames.
present() {
    [ -f "$UPLOADS/$1/.upload.id" ] || { [ "$MODE" = rename ] && [ "$(live_id)" = "$1" ]; }
}

# The upload that was live before the live one, which a rollback goes back to, or nothing.
before_id() {
    [ -f "$HISTORY" ] || return 0
    live=$(live_id)
    # The history is read from its end: the last line is the live upload, the one before it the answer.
    lines=$(sed -n '$=' "$HISTORY")
    [ -n "$lines" ] || return 0
    last=$(sed -n "${lines}p" "$HISTORY")
    [ "$last" = "$live" ] || return 0
    n=$((lines - 1))
    while [ "$n" -ge 1 ]; do
        name=$(sed -n "${n}p" "$HISTORY")
        if [ "$name" != "$live" ] && present "$name"; then
            printf '%s\n' "$name"
            return 0
        fi
        n=$((n - 1))
    done
}

is_aside() {
    [ -f "$ASIDE" ] && grep -q -x -F -e "$1" "$ASIDE"
}

# Compares a tree with the list it carries: every file with its hash, no file more, and every mode
# shared hosting serves. A tree that served once may hold what the host wrote there, such as a log or
# a certificate's challenge, so for it a file that was not sent is a note.
check_tree() {
    tree=$1
    [ -f "$tree/.upload.sha256" ] || fail "$tree carries no list of its files"
    (cd "$tree" && sha256sum --quiet --strict -c .upload.sha256) >"$UPLOADS/.check.$$" 2>&1 \
        || { sed -n '1,20p' "$UPLOADS/.check.$$"; rm -f "$UPLOADS/.check.$$"; fail "files of $tree differ from what was sent"; }
    (cd "$tree" && find . -type f ! -name .upload.sha256 ! -name .upload.id ! -name "$SERVED" | sed 's#^\./##' | sort) >"$UPLOADS/.found.$$"
    sed 's#^[0-9a-f]*  ##' "$tree/.upload.sha256" | sort >"$UPLOADS/.listed.$$"
    extra=$(comm -23 "$UPLOADS/.found.$$" "$UPLOADS/.listed.$$" | sed -n '1,5p')
    wrong=$( (cd "$tree" && find . -type f ! -perm 644) | sed 's#^\./##' | sort | comm -12 - "$UPLOADS/.listed.$$" | sed -n '1,5p')
    rm -f "$UPLOADS/.check.$$" "$UPLOADS/.found.$$" "$UPLOADS/.listed.$$"
    if [ -f "$tree/$SERVED" ]; then
        [ -z "$extra" ] || echo "note: $tree served before and holds files the host wrote there:" $extra
    else
        [ -z "$extra" ] || fail "$tree holds files that were not sent: $extra"
        wrong=$(find "$tree" \( -type d ! -perm 755 \) -o \( -type f ! -perm 644 \) | sed -n '1,5p')
    fi
    [ -z "$wrong" ] || fail "these have a mode shared hosting refuses: $wrong"
    [ -f "$tree/$WEB_ROOT/.htaccess" ] || fail "$tree/$WEB_ROOT has no .htaccess"
    echo "files: $(wc -l <"$tree/.upload.sha256") arrived whole, with modes 755 and 644, and $WEB_ROOT/.htaccess"
}

# A switch by symlinks to ID. What a new name needs is made before anything moves, so a full disk refuses
# with the live website as it was, and a step that fails puts back what moved before it. OLD names the
# upload that takes what the folder held under the tree's names, which only the first switch has.
switch_by_link() {
    ID=$1
    OLD=$2
    NAMES=$(tree_names "$UPLOADS/$ID")
    MOVE=""
    LINK=""
    for name in $NAMES; do
        is_kept "$name" && continue
        target="$(up_from "$FOLDER")/$LIVE_LINK/$name"
        [ "$(readlink "$FOLDER/$name" 2>/dev/null)" = "$target" ] && continue
        rm -f "$FOLDER/.$name.new"
        CLEANUP="$CLEANUP$NL$FOLDER/.$name.new"
        ln -s "$target" "$FOLDER/.$name.new" || fail "$FOLDER/$name cannot be linked, and nothing was switched"
        LINK="$LINK$name$NL"
        if [ -e "$FOLDER/$name" ] && [ ! -L "$FOLDER/$name" ]; then
            MOVE="$MOVE$name$NL"
        fi
    done
    MADE_OLD=""
    if [ -n "$MOVE" ] && [ ! -d "$UPLOADS/$OLD" ]; then
        mkdir "$UPLOADS/$OLD" || fail "$UPLOADS/$OLD cannot be made, and nothing was switched"
        MADE_OLD="$UPLOADS/$OLD"
        CLEANUP="$CLEANUP$NL$MADE_OLD"
        for kept in $KEPT; do
            ln -s "$(kept_target "$UPLOADS/$OLD" "$kept")" "$UPLOADS/$OLD/$kept" || fail "$UPLOADS/$OLD cannot be made, and nothing was switched"
        done
        printf '{"id": "%s", "preview": false, "note": "what the folder held before the first switch"}\n' "$OLD" >"$UPLOADS/$OLD/.upload.json" \
            && printf '%s\n' "$OLD" >"$UPLOADS/$OLD/.upload.id" && printf '' >"$UPLOADS/$OLD/$SERVED" \
            || fail "$UPLOADS/$OLD cannot be made, and nothing was switched"
    fi
    rm -f "$UPLOADS/.live.new" "$UPLOADS/.live.old"
    CLEANUP="$CLEANUP$NL$UPLOADS/.live.new$NL$UPLOADS/.live.old"
    ln -s "$ID" "$UPLOADS/.live.new" || fail "the live link cannot be made, and nothing was switched"
    PREVIOUS=""
    if [ -L "$LIVE_LINK" ]; then
        PREVIOUS=$(readlink "$LIVE_LINK")
        ln -s "$PREVIOUS" "$UPLOADS/.live.old" || fail "the live link cannot be kept, and nothing was switched"
    fi
    [ -f "$UPLOADS/$ID/$SERVED" ] || CLEANUP="$CLEANUP$NL$UPLOADS/$ID/$SERVED"
    printf '' >"$UPLOADS/$ID/$SERVED" && printf '%s %s\n' "$ID" "$OLD" >"$JOURNAL" || fail "the host's disk is full, and nothing was switched"

    # From here on only renames, which take no room. The one step: a new link takes the place of the old.
    mv -T "$UPLOADS/.live.new" "$LIVE_LINK" || undo_link "the live link cannot be made"
    DONE=""
    for name in $LINK; do
        if printf '%s' "$MOVE" | grep -q -x -F -e "$name"; then
            mv "$FOLDER/$name" "$UPLOADS/$OLD/$name" || undo_link "$FOLDER/$name cannot be moved aside"
        fi
        DONE="$name$NL$DONE"
        mv -T "$FOLDER/.$name.new" "$FOLDER/$name" || undo_link "$FOLDER/$name cannot be linked"
    done
    [ -n "$MOVE" ] && echo "note: what $FOLDER held is now $UPLOADS/$OLD"
    # What stays from a step that finished is no longer to be removed.
    CLEANUP="$UPLOADS/.live.old"
}

# Puts back what a switch by symlinks moved, newest first, and refuses with the reason.
undo_link() {
    for name in $DONE; do
        [ -L "$FOLDER/$name" ] && rm -f "$FOLDER/$name"
        [ -e "$UPLOADS/$OLD/$name" ] && [ ! -e "$FOLDER/$name" ] && mv "$UPLOADS/$OLD/$name" "$FOLDER/$name"
    done
    if [ -n "$PREVIOUS" ]; then
        mv -T "$UPLOADS/.live.old" "$LIVE_LINK"
    else
        rm -f "$LIVE_LINK"
    fi
    rm -f "$JOURNAL"
    # The folder made for the hand upload goes only when nothing of it stayed there.
    if [ -n "$MADE_OLD" ]; then
        CLEANUP=$(printf '%s\n' "$CLEANUP" | grep -v -x -F -e "$MADE_OLD")
        if [ -z "$(tree_names "$MADE_OLD" | grep -v -x -F -e "${KEPT:-$NL}")" ]; then
            rm -rf "$MADE_OLD"
        else
            fail "$1, and $MADE_OLD still holds what could not be put back. Move it to $FOLDER by hand"
        fi
    fi
    fail "$1, so what moved went back and the live website is as it was"
}

# Whether a switch by renames left the folder without its link to a kept folder, as a kill between
# moving the kept folder and linking it does.
kept_missing() {
    [ "$MODE" = rename ] && [ -d "$FOLDER" ] || return 1
    for kept in $KEPT; do
        [ ! -e "$FOLDER/$kept" ] && [ ! -L "$FOLDER/$kept" ] && [ -d "$UPLOADS/kept/$kept" ] && return 0
    done
    return 1
}

# Finishes a switch that a kill stopped, which its journal names, or says nothing when none did.
heal() {
    if kept_missing; then
        for kept in $KEPT; do
            if [ ! -e "$FOLDER/$kept" ] && [ ! -L "$FOLDER/$kept" ] && [ -d "$UPLOADS/kept/$kept" ]; then
                ln -s "$(kept_target "$FOLDER" "$kept")" "$FOLDER/$kept" && echo "note: $FOLDER/$kept leads to $UPLOADS/kept/$kept again"
            fi
        done
    fi
    [ -f "$JOURNAL" ] || return 0
    IFS=' ' read -r HEAL_ID HEAL_OLD <"$JOURNAL" || HEAL_ID=""
    [ -n "$HEAL_ID" ] || { rm -f "$JOURNAL"; return 0; }
    if [ "$MODE" = symlink ]; then
        [ -f "$UPLOADS/$HEAL_ID/.upload.id" ] || { rm -f "$JOURNAL"; return 0; }
        echo "note: a switch to $HEAL_ID was stopped partway, and is finished now"
        SAVED=$CLEANUP
        switch_by_link "$HEAL_ID" "${HEAL_OLD:-0-before-$(date -u +%Y%m%dT%H%M%SZ)}"
        CLEANUP="$SAVED$NL$CLEANUP"
        record "$HEAL_ID" ""
    else
        if [ ! -e "$FOLDER" ] && [ -d "$UPLOADS/$HEAL_ID" ] && [ -d "$UPLOADS/$HEAL_OLD" ]; then
            # The folder went to the uploads, and the new upload had yet to take its place.
            mv "$UPLOADS/$HEAL_ID" "$FOLDER" || fail "$UPLOADS/$HEAL_ID cannot take the place of $FOLDER. Move it there by hand"
            echo "note: a switch to $HEAL_ID was stopped between its two renames, and is finished now"
        elif [ "$(live_id)" = "$HEAL_ID" ] && [ -d "$UPLOADS/$HEAL_ID" ] && [ ! -e "$UPLOADS/$HEAL_OLD" ]; then
            # The folders traded places, and the one before had yet to get its name.
            mv "$UPLOADS/$HEAL_ID" "$UPLOADS/$HEAL_OLD" && echo "note: the folder before a stopped switch is named $HEAL_OLD now"
        elif [ -d "$FOLDER" ] && [ -f "$UPLOADS/$HEAL_ID/.upload.sha256" ]; then
            # The switch stopped before the renames, so what it carried into the upload goes back.
            sed 's#^[0-9a-f]*  ##; s#/.*##' "$UPLOADS/$HEAL_ID/.upload.sha256" | sort -u >"$UPLOADS/.tops.$$"
            tree_names "$UPLOADS/$HEAL_ID" | while read -r name; do
                is_kept "$name" && continue
                grep -q -x -F -e "$name" "$UPLOADS/.tops.$$" && continue
                [ -e "$FOLDER/$name" ] || mv "$UPLOADS/$HEAL_ID/$name" "$FOLDER/$name"
            done
            rm -f "$UPLOADS/.tops.$$" "$UPLOADS/$HEAL_ID/$SERVED"
            echo "note: a switch to $HEAL_ID was stopped before it began, and what it carried is back in $FOLDER"
        fi
        [ "$(live_id)" = "$HEAL_ID" ] && record "$HEAL_ID" ""
    fi
    rm -f "$JOURNAL"
}

# Writes down that ID went live. A rollback, BACK, takes the live one off the history and sets it aside.
record() {
    if [ -n "$2" ]; then
        if [ -f "$HISTORY" ] && [ "$(sed -n '$p' "$HISTORY")" = "$2" ]; then
            sed '$d' "$HISTORY" >"$HISTORY.new" && mv -f "$HISTORY.new" "$HISTORY"
        fi
        printf '%s\n' "$2" >>"$ASIDE"
    fi
    if [ ! -f "$HISTORY" ] || [ "$(sed -n '$p' "$HISTORY")" != "$1" ]; then
        printf '%s\n' "$1" >>"$HISTORY"
    fi
    if [ -f "$ASIDE" ]; then
        grep -v -x -F -e "$1" "$ASIDE" >"$ASIDE.new"; mv -f "$ASIDE.new" "$ASIDE"
    fi
    # Fifty lines go back further than any kept upload.
    [ "$(sed -n '$=' "$HISTORY")" -gt 50 ] && { sed '1,10d' "$HISTORY" >"$HISTORY.new"; mv -f "$HISTORY.new" "$HISTORY"; }
    return 0
}

case "$ACTION" in
facts)
    # Reads and changes nothing, but for finishing a switch that a kill stopped, so it may run on a host
    # before anything was uploaded.
    if { [ -f "$JOURNAL" ] || kept_missing; } && take_lock; then heal; fi
    echo "home: $HOME"
    echo "system: $(uname -sr)"
    for tool in tar gzip sha256sum find sort comm sed mv ln readlink php python3; do
        if command -v "$tool" >/dev/null 2>&1; then echo "tool: $tool yes"; else echo "tool: $tool no"; fi
    done
    if mv --help 2>&1 | grep -q -- '--no-target-directory'; then echo "tool: mv-T yes"; else echo "tool: mv-T no"; fi
    command -v php >/dev/null 2>&1 && echo "php-cli: $(php -r 'echo PHP_VERSION;' 2>/dev/null)"
    if [ -d "$FOLDER" ]; then
        echo "folder: there"
        [ -O "$FOLDER" ] && echo "folder-owner: you" || echo "folder-owner: another user"
        [ -w "$(dirname "$FOLDER")" ] && echo "parent-writable: yes" || echo "parent-writable: no"
        if [ -L "$FOLDER/$WEB_ROOT" ]; then
            echo "web-root: link to $(readlink "$FOLDER/$WEB_ROOT")"
        elif [ -d "$FOLDER/$WEB_ROOT" ]; then
            echo "web-root: folder"
        else
            echo "web-root: missing"
        fi
        top_names "$FOLDER" | while read -r name; do echo "holds: $name"; done
    else
        echo "folder: missing"
    fi
    for kept in $KEPT; do
        [ -e "$FOLDER/$kept" ] && echo "kept: $kept there" || echo "kept: $kept missing"
    done
    [ -f "$FOLDER/private/config.json" ] && echo "accounts: config there"
    [ -L "public_html" ] && echo "home-public_html: link to $(readlink public_html)"
    echo "live: $(live_id)"
    ;;

stage)
    [ $# -eq 3 ] || fail "stage takes ID SHA256 SIZE"
    ID=$1
    SHA=$2
    SIZE=$3
    lock
    ARCHIVE="$UPLOADS/.incoming/$ID.tgz.part"
    [ -f "$ARCHIVE" ] || fail "the archive did not arrive"
    # Leftovers of runs that were cut off, never a sealed upload.
    find "$UPLOADS/.incoming" -maxdepth 1 -name '*.tgz.part' ! -name "$ID.tgz.part" -exec rm -f {} + 2>/dev/null
    find "$UPLOADS" -maxdepth 1 -name '*.part' -type d -exec rm -rf {} + 2>/dev/null
    [ -e "$UPLOADS/$ID" ] && fail "$UPLOADS/$ID is there already"
    # Whatever this step leaves when it stops short, a full disk above all, goes with it.
    CLEANUP="$ARCHIVE$NL$UPLOADS/$ID.part"
    got=$(wc -c <"$ARCHIVE" | tr -d ' ')
    [ "$got" = "$SIZE" ] || fail "the archive arrived with $got of $SIZE bytes, so the connection broke. Nothing changed"
    sum=$(sha256sum "$ARCHIVE" | cut -d' ' -f1)
    [ "$sum" = "$SHA" ] || fail "the archive arrived changed. Nothing changed"
    mkdir "$UPLOADS/$ID.part" || fail "$UPLOADS/$ID.part cannot be made"
    # A clock a little behind this PC's would warn about each file, which says nothing here.
    tar -xzf "$ARCHIVE" -C "$UPLOADS/$ID.part" --no-same-owner --warning=no-timestamp || fail "the archive did not unpack. The host's disk may be full"
    rm -f "$ARCHIVE"
    find "$UPLOADS/$ID.part" -type d -exec chmod 755 {} +
    find "$UPLOADS/$ID.part" -type f -exec chmod 644 {} +
    for kept in $KEPT; do
        [ -e "$UPLOADS/$ID.part/$kept" ] && fail "the tree holds $kept, which the host keeps between uploads"
    done
    check_tree "$UPLOADS/$ID.part"
    # Every tree reaches the kept folders by a link, so no switch moves them.
    for kept in $KEPT; do
        if [ "$MODE" = symlink ]; then
            [ -e "$FOLDER/$kept" ] || mkdir -m 700 "$FOLDER/$kept" || fail "$FOLDER/$kept cannot be made"
        fi
        ln -s "$(kept_target "$UPLOADS/$ID" "$kept")" "$UPLOADS/$ID.part/$kept" || fail "the link to $kept cannot be made"
    done
    printf '%s\n' "$ID" >"$UPLOADS/$ID.part/.upload.id" && [ -s "$UPLOADS/$ID.part/.upload.id" ] || fail "the upload cannot be sealed. The host's disk may be full"
    chmod 644 "$UPLOADS/$ID.part/.upload.id"
    mv "$UPLOADS/$ID.part" "$UPLOADS/$ID" || fail "the upload cannot be sealed"
    CLEANUP=""
    echo "staged: $UPLOADS/$ID"
    ;;

verify)
    [ $# -eq 1 ] || fail "verify takes ID"
    [ -d "$UPLOADS/$1" ] || fail "there is no upload $1"
    case "$1" in
    0-before-*) echo "note: $1 is what the folder held before the first switch, which carries no list of its files" ;;
    *) check_tree "$UPLOADS/$1" ;;
    esac
    grep -q '"preview": *true' "$UPLOADS/$1/.upload.json" 2>/dev/null && echo "preview: yes"
    for kept in $KEPT; do
        [ -L "$UPLOADS/$1/$kept" ] && continue
        # The folder before the first switch by renames has no link to a kept folder it never held, and
        # the switch back to it makes the link.
        case "$1" in 0-before-*) [ "$MODE" = rename ] && [ ! -e "$UPLOADS/$1/$kept" ] && continue ;; esac
        fail "$UPLOADS/$1/$kept is no link to what the host keeps"
    done
    echo "verified: $1"
    ;;

probe | unprobe)
    # A file in the live web root that prints PHP's version for one request and deletes itself.
    [ $# -eq 1 ] || fail "probe takes NAME"
    case "$1" in tabularr-php-[0-9a-f]*.php) ;; *) fail "not a probe name" ;; esac
    if [ "$ACTION" = unprobe ]; then
        rm -f "$FOLDER/$WEB_ROOT/$1"
        exit 0
    fi
    [ -d "$FOLDER/$WEB_ROOT/." ] || fail "$FOLDER/$WEB_ROOT is missing, so the host's PHP cannot be read"
    cat >"$FOLDER/$WEB_ROOT/$1" <<'PHP' || fail "the probe cannot be written into the web root"
<?php
@unlink(__FILE__);
header('Content-Type: application/json');
header('Cache-Control: no-store');
$extensions = [];
foreach (get_loaded_extensions() as $name) {
    $extensions[strtolower($name)] = true;
}
print json_encode(['php' => PHP_VERSION, 'extensions' => $extensions]);
PHP
    chmod 644 "$FOLDER/$WEB_ROOT/$1"
    echo "probe: $1"
    ;;

linktest | unlinktest)
    # A link in the web root to a folder beside it, which shows whether the web server follows links.
    [ $# -eq 1 ] || fail "linktest takes NAME"
    case "$1" in tabularr-link-[0-9a-f]*) ;; *) fail "not a link test name" ;; esac
    if [ "$ACTION" = unlinktest ]; then
        rm -f "$FOLDER/$WEB_ROOT/$1"
        rm -rf "$UPLOADS/.$1"
        exit 0
    fi
    mkdir -p "$UPLOADS/.$1" && printf 'linked\n' >"$UPLOADS/.$1/check.txt" || fail "the test folder cannot be made"
    chmod 755 "$UPLOADS/.$1" && chmod 644 "$UPLOADS/.$1/check.txt"
    ln -s "$(up_from "$FOLDER/$WEB_ROOT")/$UPLOADS/.$1" "$FOLDER/$WEB_ROOT/$1" || fail "the test link cannot be made"
    mkdir "$UPLOADS/.$1/x" "$UPLOADS/.$1/y" && if exchange "$UPLOADS/.$1/x" "$UPLOADS/.$1/y"; then echo "exchange: yes"; else echo "exchange: no"; fi
    echo "linktest: $1"
    ;;

switch)
    [ $# -ge 2 ] && [ $# -le 4 ] || fail "switch takes ID KEEP [back] [preview]"
    ID=$1
    KEEP=$2
    shift 2
    BACK=""
    PREVIEW=""
    for word in "$@"; do
        case "$word" in
        back) BACK=back ;;
        preview) PREVIEW=yes ;;
        *) fail "switch takes ID KEEP [back] [preview]" ;;
        esac
    done
    # A dropped connection must not stop a switch halfway.
    trap '' HUP INT TERM PIPE
    lock
    [ -f "$UPLOADS/$ID/.upload.id" ] || fail "there is no sealed upload $ID"
    # A preview goes live only when the command names it and passes preview, for a closed test before the release.
    if [ -z "$PREVIEW" ] && grep -q '"preview": *true' "$UPLOADS/$ID/.upload.json" 2>/dev/null; then fail "$ID is a preview, which goes live only with --allow-preview"; fi
    BEFORE=$(live_id)
    [ "$BEFORE" = "$ID" ] && fail "$ID is live already"
    STAMP=$(date -u +%Y%m%dT%H%M%SZ)
    # The upload before the first switch, which the history starts with.
    [ -f "$HISTORY" ] || [ -z "$BEFORE" ] || printf '%s\n' "$BEFORE" >"$HISTORY"
    if [ "$MODE" = symlink ]; then
        switch_by_link "$ID" "0-before-$STAMP"
        rm -f "$JOURNAL"
        [ -d "$UPLOADS/0-before-$STAMP" ] && { [ -f "$HISTORY" ] || printf '0-before-%s\n' "$STAMP" >"$HISTORY"; }
    else
        # The folder itself trades places with the upload. What it holds beyond the tree goes with it.
        [ -d "$FOLDER" ] || fail "$FOLDER is missing"
        NAMES=$(tree_names "$UPLOADS/$ID")
        OLD_ID=${BEFORE:-0-before-$STAMP}
        [ -e "$UPLOADS/$OLD_ID" ] && fail "$UPLOADS/$OLD_ID is there already"
        if [ -z "$BEFORE" ]; then
            printf '%s\n' "$OLD_ID" >"$FOLDER/.upload.id" || fail "the host's disk is full, and nothing was switched"
            [ -f "$HISTORY" ] || printf '%s\n' "$OLD_ID" >"$HISTORY"
        fi
        printf '' >"$FOLDER/$SERVED" && printf '' >"$UPLOADS/$ID/$SERVED" || { rm -f "$UPLOADS/$ID/$SERVED"; fail "the host's disk is full, and nothing was switched"; }
        # A kept folder of a hand upload moves once to UPLOADS/kept, and a link takes its place.
        mkdir -p "$UPLOADS/kept" && chmod 755 "$UPLOADS/kept" || fail "$UPLOADS/kept cannot be made"
        for kept in $KEPT; do
            if [ -d "$FOLDER/$kept" ] && [ ! -L "$FOLDER/$kept" ]; then
                [ -e "$UPLOADS/kept/$kept" ] && fail "$FOLDER/$kept and $UPLOADS/kept/$kept are both there. Keep one of them"
                # The link is made first, so only a rename stands between the folder and its link.
                rm -f "$FOLDER/.$kept.new"
                ln -s "$(kept_target "$FOLDER" "$kept")" "$FOLDER/.$kept.new" || fail "$FOLDER/$kept cannot be linked, and nothing was switched"
                mv "$FOLDER/$kept" "$UPLOADS/kept/$kept" || { rm -f "$FOLDER/.$kept.new"; fail "$FOLDER/$kept cannot be moved, and nothing was switched"; }
                mv -T "$FOLDER/.$kept.new" "$FOLDER/$kept" || fail "$FOLDER/$kept cannot be linked. The next run links it"
                echo "note: $FOLDER/$kept is now $UPLOADS/kept/$kept, which every upload links to"
            fi
            [ -e "$UPLOADS/kept/$kept" ] || mkdir -m 700 "$UPLOADS/kept/$kept" || fail "$UPLOADS/kept/$kept cannot be made"
            # Both folders reach the kept folder by their own link, so neither takes the other's along. The
            # folder before the first switch gets its link here when it never held that kept folder.
            for tree in "$FOLDER" "$UPLOADS/$ID"; do
                [ -e "$tree/$kept" ] || [ -L "$tree/$kept" ] || ln -s "$(kept_target "$tree" "$kept")" "$tree/$kept" || fail "$tree/$kept cannot be linked, and nothing was switched"
            done
        done
        # What the live upload was sent stays in it, so it is whole when it goes live again. Only what the
        # host or a person put into the folder beyond that goes along to the folder that takes its place.
        { [ ! -f "$FOLDER/.upload.sha256" ] || sed 's#^[0-9a-f]*  ##; s#/.*##' "$FOLDER/.upload.sha256"; } | sort -u >"$UPLOADS/.own.$$" \
            && tree_names "$FOLDER" >"$UPLOADS/.names.$$" && printf '' >"$UPLOADS/.moved.$$" && printf '%s %s\n' "$ID" "$OLD_ID" >"$JOURNAL" \
            || { rm -f "$UPLOADS/.own.$$" "$UPLOADS/.names.$$" "$UPLOADS/.moved.$$" "$JOURNAL" "$UPLOADS/$ID/$SERVED"; fail "the host's disk is full, and nothing was switched"; }
        while read -r name; do
            printf '%s\n' "$NAMES" | grep -q -x -F -e "$name" && continue
            is_kept "$name" && continue
            grep -q -x -F -e "$name" "$UPLOADS/.own.$$" && continue
            if mv "$FOLDER/$name" "$UPLOADS/$ID/$name"; then
                printf '%s\n' "$name" >>"$UPLOADS/.moved.$$"
            else
                # Whatever moved goes back, so the live website keeps all it had.
                while read -r back; do mv "$UPLOADS/$ID/$back" "$FOLDER/$back"; done <"$UPLOADS/.moved.$$"
                rm -f "$UPLOADS/.own.$$" "$UPLOADS/.names.$$" "$UPLOADS/.moved.$$" "$JOURNAL" "$UPLOADS/$ID/$SERVED"
                fail "$FOLDER/$name cannot be moved, so nothing was switched"
            fi
        done <"$UPLOADS/.names.$$"
        sed 's/^/carried: /' "$UPLOADS/.moved.$$"
        if exchange "$UPLOADS/$ID" "$FOLDER"; then
            # The two folders traded places in one step, so the old tree now has the upload's name.
            mv "$UPLOADS/$ID" "$UPLOADS/$OLD_ID" || fail "the folder before cannot be named $OLD_ID"
            echo "note: the folders traded places in one step"
        else
            # Without an exchange, a request between the two renames finds no web root.
            if ! mv "$FOLDER" "$UPLOADS/$OLD_ID"; then
                while read -r back; do mv "$UPLOADS/$ID/$back" "$FOLDER/$back"; done <"$UPLOADS/.moved.$$"
                rm -f "$UPLOADS/.own.$$" "$UPLOADS/.names.$$" "$UPLOADS/.moved.$$" "$JOURNAL" "$UPLOADS/$ID/$SERVED"
                fail "$FOLDER cannot be moved, so what moved went back and nothing was switched"
            fi
            if ! mv "$UPLOADS/$ID" "$FOLDER"; then
                mv "$UPLOADS/$OLD_ID" "$FOLDER"
                while read -r back; do mv "$UPLOADS/$ID/$back" "$FOLDER/$back"; done <"$UPLOADS/.moved.$$"
                rm -f "$UPLOADS/.own.$$" "$UPLOADS/.names.$$" "$UPLOADS/.moved.$$" "$JOURNAL" "$UPLOADS/$ID/$SERVED"
                fail "$UPLOADS/$ID cannot take the place of $FOLDER, so the folder before is back"
            fi
            echo "note: the folders traded places by two renames, a moment apart"
        fi
        rm -f "$UPLOADS/.own.$$" "$UPLOADS/.names.$$" "$UPLOADS/.moved.$$" "$JOURNAL"
    fi
    # The switch is what the host shows, not what it meant to do.
    [ "$(live_id)" = "$ID" ] || fail "after the switch the live upload is $(live_id), not $ID"
    record "$ID" "${BACK:+$BEFORE}"
    rm -f "$UPLOADS/.live.old"
    echo "switched: ${BEFORE:-the hand upload} to $ID"
    # Uploads before the live one beyond KEEP are deleted, oldest first. Newer ones wait to be switched to,
    # and the one a rollback goes back to stays.
    KEEP_BEFORE=$(before_id)
    uploads | while read -r name; do
        older "$name" "$ID" && printf '%s\n' "$name"
    done | sort -r | sed -n "$((KEEP + 1)),\$p" | while read -r name; do
        [ "$name" = "$KEEP_BEFORE" ] && continue
        rm -rf "${UPLOADS:?}/$name" && echo "deleted: $name"
    done
    ;;

status)
    if { [ -f "$JOURNAL" ] || kept_missing; } && take_lock; then heal; fi
    LIVE=$(live_id)
    echo "live: ${LIVE:-none}"
    BACK_TO=$(before_id)
    [ -n "$BACK_TO" ] && echo "before: $BACK_TO"
    # A switch by renames keeps the live upload in FOLDER, not among the others.
    { uploads; [ "$MODE" = rename ] && [ -n "$LIVE" ] && printf '%s\n' "$LIVE"; } | sort -u | while read -r name; do
        state=older
        if [ -z "$LIVE" ] || older "$LIVE" "$name"; then state=newer; fi
        [ "$name" = "$LIVE" ] && state=live
        # A switch by renames keeps the live upload's list in FOLDER.
        tree="$UPLOADS/$name"
        [ "$MODE" = rename ] && [ "$name" = "$LIVE" ] && tree=$FOLDER
        grep -q '"preview": *true' "$tree/.upload.json" 2>/dev/null && state="$state preview"
        is_aside "$name" && [ "$name" != "$LIVE" ] && state="$state set-aside"
        echo "upload: $name $state"
    done
    ;;

runtimes)
    # Lists which pins the host keeps whole, after every tree that can go live has its link to them.
    lock
    mkdir -p "$RUNTIMES" && chmod 755 "$RUNTIMES" || fail "$RUNTIMES cannot be made"
    for name in $(uploads); do
        link_runtimes "$UPLOADS/$name"
    done
    [ -d "$FOLDER" ] && [ ! -L "$FOLDER/$WEB_ROOT" ] && link_runtimes "$FOLDER"
    for pin in "$@"; do
        pin_parts "$pin"
        file="$RUNTIMES/$PIN_SHA/$PIN_NAME"
        if [ -f "$file" ] && [ "$(sha256sum "$file" | cut -d' ' -f1)" = "$PIN_SHA" ]; then
            echo "runtime: $pin there"
        else
            echo "runtime: $pin missing"
        fi
    done
    ;;

runtime)
    # Keeps one runtime that arrived in .incoming, once its SHA-256 is the pin's. A file that arrived
    # changed is removed, and nothing the host kept before is touched. RUN names the run that sent it,
    # because each run sends into a file of its own, so a second run that sends the same pin at the same
    # time never writes into the file this one checks and then moves to the address the website serves.
    [ $# -eq 2 ] || fail "runtime takes SHA256/NAME RUN"
    pin_parts "$1"
    printf '%s\n' "$2" | grep -q -x '[0-9a-f]\{1,32\}' || fail "$2 is no run"
    lock
    PART="$UPLOADS/.incoming/runtime-$PIN_SHA-$2.part"
    [ -f "$PART" ] || fail "$PIN_NAME did not arrive"
    CLEANUP="$PART"
    sum=$(sha256sum "$PART" | cut -d' ' -f1)
    [ "$sum" = "$PIN_SHA" ] || fail "$PIN_NAME arrived as another file (sha256 $sum), so nothing was kept"
    mkdir -p "$RUNTIMES/$PIN_SHA" && chmod 755 "$RUNTIMES" "$RUNTIMES/$PIN_SHA" || fail "$RUNTIMES/$PIN_SHA cannot be made"
    chmod 644 "$PART" && mv -f "$PART" "$RUNTIMES/$PIN_SHA/$PIN_NAME" || fail "$PIN_NAME cannot be kept. The host's disk may be full"
    CLEANUP=""
    echo "runtime: $1 kept"
    ;;

*)
    fail "unknown action $ACTION"
    ;;
esac
