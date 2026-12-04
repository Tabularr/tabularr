#!/bin/sh
#
# Refuses a push that would carry history from before the published repository's first commit.
#
# The published repository starts from one commit, and a working copy can attach the history
# that precedes it with a replace ref. That history is private. Git sends a commit's real
# parents, so a push of a published branch never carries it. A push of an older branch, an
# older tag, the replace ref itself, or a branch merged with any of them would.
#
# Every root commit a push reaches must hold a positive integer in `deploy/build-number-base`.
# The published root holds one, because its count continues from the history before it. The
# first commit of that history has no such file, so nothing that descends from it passes. The
# rule names no commit, so it holds in every clone, before and after publication.
#
# The guard reads each pushed object as git sends it, without replacements, so an attached
# history is neither followed nor mistaken for part of a published branch. An object it cannot
# read as a commit is refused, because it cannot be shown to be safe. A deletion sends nothing
# and passes.
#
# `git push --no-verify` bypasses it, as it bypasses every hook.
GIT_NO_REPLACE_OBJECTS=1
export GIT_NO_REPLACE_OBJECTS

base_file="deploy/build-number-base"
refused=""

refuse() {
    refused="${refused}    $1
"
}

# Git writes one line per ref: the local ref, its object, the remote ref and its object. A local
# ref may be an expression that holds spaces, so the fields are read from the end.
while IFS= read -r line; do
    [ -n "$line" ] || continue
    rest="${line% *}"
    remote_ref="${rest##* }"
    rest="${rest% *}"
    oid="${rest##* }"
    local_ref="${rest% *}"

    case "$oid" in *[!0]*) ;; *) continue ;; esac

    case "$local_ref $remote_ref" in
        refs/replace/* | *" refs/replace/"*)
            refuse "$local_ref: a replace ref attaches the private history and is never pushed"
            continue
            ;;
    esac

    if ! roots="$(git rev-list --max-parents=0 "$oid" -- 2>/dev/null)" || [ -z "$roots" ]; then
        refuse "$local_ref: $oid cannot be read as a commit"
        continue
    fi

    for root in $roots; do
        base="$(git show "$root:$base_file" 2>/dev/null)"
        case "$base" in
            '' | *[!0-9]* | 0)
                refuse "$local_ref: reaches the root commit $root, which is not the published one"
                ;;
        esac
    done
done

[ -n "$refused" ] || exit 0

printf '%s\n' "Refused: this push would carry history from before the published repository." "" >&2
printf '%s' "$refused" >&2
printf '%s\n' "" \
    "Push only branches and tags that start at the published root commit. To check one:" "" \
    "    git --no-replace-objects log --oneline --max-parents=0 <branch>" "" >&2
exit 1
