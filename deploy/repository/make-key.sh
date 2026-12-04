#!/usr/bin/env bash
#
# Makes, replaces, and retires the key that signs the package repositories. The maintainer runs
# it, because it asks for a passphrase that nobody else should know.
#
#   make-key.sh new     --backup DIR               the first key
#   make-key.sh replace --backup DIR               a second key, months before the first expires
#   make-key.sh retire  FINGERPRINT --backup DIR   stop signing with a key, which people still trust
#   make-key.sh drop    FINGERPRINT --backup DIR   stop asking people to trust a retired key
#   make-key.sh keep    FINGERPRINT --backup DIR   take a drop back
#   make-key.sh backup  --backup DIR               write the backup again
#   make-key.sh check   --from DIR                 open every key of a backup, such as a second copy
#   make-key.sh restore --from DIR                 put a backup into an empty home
#   make-key.sh show                               the keys, their expiry, and which of them sign
#
# The home is ~/.tabularr-signing unless --home names another, and it must be outside every
# repository. It holds gnupg/, which is the secret half, and public/, whose files are committed to
# deploy/repository/keys and uploaded with the repository. The backup folder is a USB stick or
# another disk. Each step writes the whole backup again and tries it before the home changes, so
# a step that stops part way changed nothing and is run again.
#
# docs/PACKAGING.md "The signing key" says what each step changes for the people who use the
# repository.

set -euo pipefail
umask 077

# The name belongs to the maintainer's key. TABULARR_TEST_KEY_NAME names a throwaway key for a lab
# run, and only such a key may go without a passphrase.
NAME="Tabularr Packages <contact@tabularr.com>"
LIFETIME="3y"
BACKUP_NAME="tabularr-signing-key"
LISTS=(sign-with verify-with dropped)

log() { echo "[key] $*"; }
die() {
    echo "[key] stopped: $*" >&2
    exit 1
}

ACTION="${1:-}"
[ $# -gt 0 ] && shift
KEY_HOME="$HOME/.tabularr-signing"
BACKUP=""
FROM=""
TARGET=""
while [ $# -gt 0 ]; do
    case "$1" in
    --home | --backup | --from)
        [ $# -ge 2 ] || die "$1 needs a folder"
        case "$1" in
        --home) KEY_HOME="$2" ;;
        --backup) BACKUP="$2" ;;
        --from) FROM="$2" ;;
        esac
        shift 2
        ;;
    -*) die "unknown option: $1" ;;
    *)
        TARGET="$1"
        shift
        ;;
    esac
done

command -v gpg >/dev/null || die "gpg is not installed (apt-get install gnupg)"

# A test key has its own name, so no test can make a key that looks like the real one.
PASSPHRASE_ARGS=()
if [ -n "${TABULARR_TEST_KEY_NAME:-}" ]; then
    case "$TABULARR_TEST_KEY_NAME" in
    *contact@tabularr.com*) die "a test key must not carry the real key's address" ;;
    esac
    NAME="$TABULARR_TEST_KEY_NAME"
    LIFETIME="${TABULARR_TEST_KEY_LIFETIME:-$LIFETIME}"
    PASSPHRASE_ARGS=(--batch --pinentry-mode loopback --passphrase "")
elif [ "$ACTION" != "" ] && [ "$ACTION" != show ]; then
    [ -t 0 ] || die "run this in a terminal, because it asks for a passphrase"
    GPG_TTY="$(tty)"
    export GPG_TTY
fi

STAGE=""
TRIAL=""
finish() {
    if [ -n "$TRIAL" ]; then
        GNUPGHOME="$TRIAL" gpgconf --kill all 2>/dev/null || true
        rm -rf "$TRIAL"
    fi
    [ -z "$STAGE" ] || rm -rf "$STAGE"
}
trap finish EXIT

# The secret half must never land in a folder that git could commit.
outside_repositories() {
    local folder
    folder="$(realpath -m "$1")"
    while [ "$folder" != / ]; do
        [ ! -e "$folder/.git" ] || die "$1 is inside a repository, $folder. Name a folder outside it"
        folder="$(dirname "$folder")"
    done
}

open_home() {
    outside_repositories "$KEY_HOME"
    mkdir -p "$KEY_HOME/gnupg" "$KEY_HOME/public"
    chmod 700 "$KEY_HOME" "$KEY_HOME/gnupg"
    export GNUPGHOME="$KEY_HOME/gnupg"
    # Ten minutes for each passphrase question, where gpg gives one.
    [ -f "$GNUPGHOME/gpg-agent.conf" ] || echo "pinentry-timeout 600" >"$GNUPGHOME/gpg-agent.conf"
    local list
    for list in "${LISTS[@]}"; do touch "$KEY_HOME/$list"; done
    touch "$KEY_HOME/public/superseded.txt"
}

# Every step works on a copy of the lists and the public files, which replaces them at its end.
open_stage() {
    [ -n "$BACKUP" ] || die "--backup is required. Name a folder on a USB stick or another disk"
    outside_repositories "$BACKUP"
    mkdir -p "$BACKUP"
    STAGE="$(mktemp -d "$KEY_HOME/.step-XXXXXX")"
    local list
    for list in "${LISTS[@]}"; do cp "$KEY_HOME/$list" "$STAGE/$list"; done
    cp -r "$KEY_HOME/public" "$STAGE/public"
}

close_stage() {
    publish_public
    back_up
    local file
    for file in "$STAGE/public/"*; do mv -f "$file" "$KEY_HOME/public/"; done
    for file in "${LISTS[@]}"; do mv -f "$STAGE/$file" "$KEY_HOME/$file"; done
    chmod 755 "$KEY_HOME/public"
    chmod 644 "$KEY_HOME/public/"*
    show
    log "copy $BACKUP/$BACKUP_NAME to a second place, and keep the passphrase apart from both"
}

fingerprints() { gpg --batch --list-secret-keys --with-colons 2>/dev/null | awk -F: '$1 == "sec" { want = 1 } $1 == "fpr" && want { print $10; want = 0 }'; }

# Writes the public files from every key that signs and every retired one that still verifies an
# older package. A file that changes adds the one it replaces to superseded.txt, which is how an
# installed package knows it may refresh that copy.
publish_public() {
    local public="$STAGE/public" keys=() key file
    mapfile -t keys < <(cat "$STAGE/verify-with" "$STAGE/sign-with")
    [ -s "$STAGE/sign-with" ] || die "no key signs, so there is no public file to write"
    gpg --batch --yes --export-options export-minimal --output "$public/tabularr.gpg.new" --export "${keys[@]}"
    : >"$public/tabularr.asc.new"
    # rpm reads one key from each block, so every key gets its own.
    for key in "${keys[@]}"; do
        gpg --batch --armor --export-options export-minimal --export "$key" >>"$public/tabularr.asc.new"
    done
    for file in tabularr.gpg tabularr.asc; do
        if [ -f "$public/$file" ] && ! cmp -s "$public/$file" "$public/$file.new"; then
            sha256sum <"$public/$file" | cut -d' ' -f1 >>"$public/superseded.txt"
        fi
        mv "$public/$file.new" "$public/$file"
    done
}

# Writes every key that signs or is retired, with the lists and the public files. A backup nobody
# has tried is a guess, so it is imported into an empty keyring and asked to sign.
back_up() {
    local folder="$BACKUP/$BACKUP_NAME.new" keys=() key file
    mapfile -t keys < <(cat "$STAGE/verify-with" "$STAGE/sign-with")
    rm -rf "$folder"
    mkdir "$folder"
    log "writing the backup to $BACKUP/$BACKUP_NAME. gpg asks for the passphrase again"
    for key in "${keys[@]}"; do
        gpg "${PASSPHRASE_ARGS[@]}" --armor --output "$folder/secret-$key.asc" --export-secret-keys "$key"
        [ -s "$folder/secret-$key.asc" ] || die "the key $key could not be read, so there is no backup of it"
        if [ -f "$GNUPGHOME/openpgp-revocs.d/$key.rev" ]; then
            sed -e 's/^:-----BEGIN/-----BEGIN/' "$GNUPGHOME/openpgp-revocs.d/$key.rev" >"$folder/revocation-$key.asc"
        fi
    done
    for file in "${LISTS[@]}"; do cp "$STAGE/$file" "$folder/$file"; done
    cp -r "$STAGE/public" "$folder/public"
    cat >"$folder/READ-ME.txt" <<TEXT
This folder is the backup of the key that signs Tabularr's package repositories.

secret-*.asc       A key itself, locked by its passphrase. Without the passphrase it is useless, so
                   keep the passphrase somewhere else, such as a password manager.
revocation-*.asc   Tells the world not to trust a key any more. Nothing locks it, so keep this
                   folder private.
public             The public half, which everybody may have.

To put it on a computer: make-key.sh restore --from this-folder
TEXT
    try_backup "$folder" "$STAGE/sign-with" "" "Nothing changed. Run this again, with another stick if it happens twice"
    rm -rf "$BACKUP/$BACKUP_NAME.old"
    [ ! -e "$BACKUP/$BACKUP_NAME" ] || mv "$BACKUP/$BACKUP_NAME" "$BACKUP/$BACKUP_NAME.old"
    mv "$folder" "$BACKUP/$BACKUP_NAME"
    rm -rf "$BACKUP/$BACKUP_NAME.old"
    log "the backup was read back and it signs"
}

# Imports a backup into an empty keyring and signs with each key of the first list. A key of the
# second list signs as of the day it was made, because a retired key may have expired.
try_backup() {
    local folder="$1" signing="$2" retired="$3" again="$4" key made
    TRIAL="$(mktemp -d)"
    GNUPGHOME="$TRIAL" gpg --batch --quiet --import "$folder"/secret-*.asc 2>/dev/null || die "the backup does not import. $again"
    for key in $(cat "$signing"); do
        # Standard input is not the terminal here, and gpg asks at GPG_TTY.
        echo trial | GNUPGHOME="$TRIAL" gpg "${PASSPHRASE_ARGS[@]}" --quiet --local-user "$key" --detach-sign >/dev/null \
            || die "the backup of $key does not sign. $again"
    done
    [ -n "$retired" ] || return 0
    for key in $(cat "$retired"); do
        made="$(GNUPGHOME="$TRIAL" gpg --batch --list-keys --with-colons "$key" 2>/dev/null | awk -F: '$1 == "pub" { print $6; exit }')"
        echo trial | GNUPGHOME="$TRIAL" gpg "${PASSPHRASE_ARGS[@]}" --quiet --local-user "$key" ${made:+--faked-system-time "$((made + 1))!"} --detach-sign >/dev/null \
            || die "the backup of $key does not open. $again"
    done
}

# A key an earlier run made and did not finish is used, rather than a second one made.
unfinished() { comm -23 <(fingerprints | sort) <(sort -u "$KEY_HOME/sign-with" "$KEY_HOME/verify-with" "$KEY_HOME/dropped") | grep -v '^$' || true; }

add_key() {
    local key
    key="$(unfinished)"
    if [ -n "$key" ]; then
        log "an earlier run made a key and stopped before its backup, so this run goes on with it"
    else
        log "making the key $NAME. gpg asks for a new passphrase twice"
        # A second key carries the same name, which gpg refuses without --yes.
        gpg "${PASSPHRASE_ARGS[@]}" --yes --quick-generate-key "$NAME" rsa4096 sign,cert "$LIFETIME"
        key="$(unfinished)"
    fi
    [ "${#key}" -eq 40 ] || die "could not tell which key is the new one. show lists them"
    echo "$key" >>"$STAGE/sign-with"
}

# Moves a fingerprint from one list to another.
move_key() {
    local from="$1" to="$2"
    { grep -vxF "$TARGET" "$STAGE/$from" || true; } >"$STAGE/moved"
    mv "$STAGE/moved" "$STAGE/$from"
    echo "$TARGET" >>"$STAGE/$to"
}

show() {
    gpg --list-keys --keyid-format long --with-fingerprint 2>/dev/null || true
    log "these keys sign: $(tr '\n' ' ' <"$KEY_HOME/sign-with")"
    [ ! -s "$KEY_HOME/verify-with" ] || log "retired, still trusted: $(tr '\n' ' ' <"$KEY_HOME/verify-with")"
    [ ! -s "$KEY_HOME/dropped" ] || log "dropped: $(tr '\n' ' ' <"$KEY_HOME/dropped")"
}

TARGET="$(tr -d ' ' <<<"$TARGET")"
case "$ACTION" in
new)
    open_home
    [ ! -s "$KEY_HOME/sign-with" ] || die "there is already a key in $KEY_HOME. replace makes the next one"
    open_stage
    add_key
    close_stage
    ;;
replace)
    open_home
    [ -s "$KEY_HOME/sign-with" ] || die "no key signs yet. new makes the first one"
    open_stage
    add_key
    close_stage
    ;;
retire)
    open_home
    grep -qxF "$TARGET" "$KEY_HOME/sign-with" || die "no signing key has the fingerprint $TARGET. show lists them"
    [ "$(wc -l <"$KEY_HOME/sign-with")" -gt 1 ] || die "this is the only key that signs. replace makes the next one first"
    open_stage
    move_key sign-with verify-with
    close_stage
    ;;
drop)
    open_home
    grep -qxF "$TARGET" "$KEY_HOME/verify-with" || die "no retired key has the fingerprint $TARGET. retire comes first, and show lists them"
    open_stage
    move_key verify-with dropped
    close_stage
    ;;
keep)
    open_home
    grep -qxF "$TARGET" "$KEY_HOME/dropped" || die "no dropped key has the fingerprint $TARGET. show lists them"
    open_stage
    move_key dropped verify-with
    close_stage
    ;;
backup)
    open_home
    open_stage
    close_stage
    ;;
check)
    [ -s "$FROM/sign-with" ] || die "--from must name a backup folder, which holds sign-with"
    for file in "${LISTS[@]}"; do
        [ -f "$FROM/$file" ] || die "the backup lacks $file. Write it again"
        [ ! -s "$KEY_HOME/sign-with" ] || cmp -s "$FROM/$file" "$KEY_HOME/$file" \
            || die "the backup in $FROM is another one than this computer's key, such as an older copy. Copy the newest again"
    done
    try_backup "$FROM" "$FROM/sign-with" "$FROM/verify-with" "Copy the newest backup again, and check that copy"
    log "every key in $FROM opened and signed"
    ;;
restore)
    [ -f "$FROM/sign-with" ] || die "--from must name a backup folder, which holds sign-with"
    open_home
    [ ! -s "$KEY_HOME/sign-with" ] || die "$KEY_HOME already holds a key. Restore into an empty home"
    gpg "${PASSPHRASE_ARGS[@]}" --import "$FROM"/secret-*.asc
    for key in $(cat "$FROM/sign-with" "$FROM/verify-with"); do
        fingerprints | grep -qxF "$key" || die "the backup lacks the key $key"
        echo "$key:6:" | gpg --batch --quiet --import-ownertrust
    done
    cp "$FROM/public/"* "$KEY_HOME/public/"
    for list in "${LISTS[@]}"; do cp "$FROM/$list" "$KEY_HOME/$list"; done
    chmod 755 "$KEY_HOME/public"
    chmod 644 "$KEY_HOME/public/"*
    show
    ;;
show)
    open_home
    show
    ;;
*)
    sed -n '2,24p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
    [ "$ACTION" = "" ] || exit 2
    ;;
esac
