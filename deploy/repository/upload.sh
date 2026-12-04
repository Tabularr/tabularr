#!/usr/bin/env bash
#
# Uploads a built package repository over SSH, in the order that keeps every index true.
#
#   upload.sh --output DIR --to user@host:folder [--port 22] [--remove-old]
#
# Each of the three upload folders is sent whole before the next one starts, so a client never
# reads an index that names a file which is not there yet. rsync writes every file beside its
# place and renames it, so a client never reads half of one.
#
# --remove-old then deletes what the host holds and public/ does not, and it sends nothing more. It
# keeps the files that the index the host had before this upload named, so a client that read that
# index still finds them, and it deletes a withdrawn package at once. It refuses a folder that
# holds no published.json, which is a folder this tool did not fill.

set -euo pipefail

OUTPUT=""
TO=""
PORT=22
REMOVE_OLD=0
while [ $# -gt 0 ]; do
    case "$1" in
    --output)
        OUTPUT="$2"
        shift 2
        ;;
    --to)
        TO="$2"
        shift 2
        ;;
    --port)
        PORT="$2"
        shift 2
        ;;
    --remove-old)
        REMOVE_OLD=1
        shift
        ;;
    *)
        echo "unknown argument: $1" >&2
        exit 2
        ;;
    esac
done

log() { echo "[upload] $*"; }
die() {
    echo "[upload] stopped: $*" >&2
    exit 1
}

command -v rsync >/dev/null || die "rsync is not installed (apt-get install rsync openssh-client)"
[ -n "$OUTPUT" ] || die "--output is required"
case "$TO" in
*:?*) ;;
*) die "--to must be user@host:folder" ;;
esac
[ -f "$OUTPUT/public/published.json" ] || die "$OUTPUT holds no built repository"
HOST="${TO%%:*}"
FOLDER="${TO#*:}"
FOLDER="${FOLDER#"~/"}"
QUOTED="$(printf '%q' "$FOLDER")"
SSH="ssh -p $PORT"

for stage in 1-packages 2-indexes 3-switch; do
    [ -d "$OUTPUT/upload/$stage" ] || die "$OUTPUT/upload/$stage is missing. Build again"
done
cmp -s "$OUTPUT/public/published.json" "$OUTPUT/upload/3-switch/published.json" \
    || die "$OUTPUT/upload is older than $OUTPUT/public, because a build was stopped. Build again"
# Read before anything is sent, because sending replaces it.
KEEP="$(mktemp)"
trap 'rm -f "$KEEP"' EXIT
if [ "$REMOVE_OLD" -eq 1 ]; then
    # shellcheck disable=SC2029  # the folder is expanded here on purpose
    $SSH "$HOST" "cat $QUOTED/published.json" >"$KEEP.old" 2>/dev/null \
        || { rm -f "$KEEP.old"; die "$FOLDER on $HOST holds no published.json that can be read, so --remove-old could delete another site. Nothing was sent"; }
    python3 - "$KEEP.old" "$OUTPUT/public/published.json" >"$KEEP" <<'PYTHON' || die "the published.json on the host does not read. Nothing was sent"
import json, sys
before, now = (json.load(open(path, encoding="utf-8")) for path in sys.argv[1:])
gone = {file["path"] for entry in now["versions"].values() if entry.get("withdrawn") for file in entry["files"].values()}
print("P /.well-known/")  # the host's own proof for its certificate
for path in before["indexes"]:
    if path not in gone:
        print(f"P /{path}")
PYTHON
    rm -f "$KEEP.old"
fi
for stage in 1-packages 2-indexes 3-switch; do
    log "sending $stage"
    rsync -rt --chmod=D755,F644 --delay-updates -e "$SSH" "$OUTPUT/upload/$stage/" "$TO/" \
        || die "$stage did not arrive whole, so nothing after it was sent. Run this again"
done

if [ "$REMOVE_OLD" -eq 1 ]; then
    log "deleting what the indexes no longer name"
    rsync -rt --existing --ignore-existing --delete --filter="merge $KEEP" -e "$SSH" "$OUTPUT/public/" "$TO/"
fi
log "done. check_live.py compares the host with $OUTPUT/public"
