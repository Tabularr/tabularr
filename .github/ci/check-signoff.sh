#!/usr/bin/env bash
#
# Fails when a commit of a branch lacks a Signed-off-by line of its own author.
#
# Usage: bash .github/ci/check-signoff.sh BASE HEAD
#
# A merge commit brings no change of its own and needs no line. Dependabot signs its commits off
# under another address than it authors them with, so its author stands for the line.
set -euo pipefail

if [ "$#" -ne 2 ]; then
    echo "usage: check-signoff.sh BASE HEAD" >&2
    exit 2
fi
dependabot='49699333+dependabot[bot]@users.noreply.github.com'
commits="$(git rev-list --no-merges "$1..$2")"
missing=0
for commit in $commits; do
    email="$(git show -s --format=%ae "$commit")"
    if [ "$email" = "$dependabot" ]; then
        continue
    fi
    signed="$(git show -s --format='%(trailers:key=Signed-off-by,valueonly)' "$commit")"
    if ! grep -qiF -- "<$email>" <<<"$signed"; then
        echo "No sign-off by its author: $(git show -s --format='%h %an <%ae>: %s' "$commit")"
        missing=$((missing + 1))
    fi
done
if [ "$missing" -gt 0 ]; then
    echo
    echo "Each commit above needs the line 'Signed-off-by: Name <address>' with its author's own address."
    echo "'git rebase --signoff $1' adds it to every commit of the branch."
    echo "CONTRIBUTING.md 'License and the sign-off' says what the line means."
    exit 1
fi
echo "Every commit is signed off."
