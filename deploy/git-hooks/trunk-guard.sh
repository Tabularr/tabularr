#!/bin/sh
#
# Refuses a commit made directly on a trunk, `develop` or `master`.
#
# Work lands on a trunk only through `php tools/gate.php land`, which tests the merge and moves
# the trunk only when it passes. A commit made on a trunk skips the tests and the changelog check,
# so the next landing finds the damage in the trunk itself.
#
# A merge finished by hand is let through. `pre-merge-commit` refuses the merge git completes on
# its own and never calls this script. A merge that stopped on a conflict is finished with
# `git commit`, which fires `pre-commit`, and MERGE_HEAD is present for exactly that case.
#
# Edits made on a trunk are not lost when this refuses. `git switch -c <branch>` carries
# the working tree and the index to a new branch, and the commit is made there.
#
# `git commit --no-verify` is the documented way past it, named in the refusal message.
set -e

branch="$(git symbolic-ref --short -q HEAD || true)"
case "$branch" in
    develop | master) ;;
    *) exit 0 ;;
esac

if git rev-parse -q --verify MERGE_HEAD >/dev/null; then
    exit 0
fi

printf 'Refused: %s takes merges only, and this commit is not one.\n' "$branch" >&2
cat >&2 <<'EOF'

The staged changes are safe. Move them to a branch and commit there:

    git switch -c <branch>
    git commit

Then land the branch with:

    php tools/gate.php land <branch> --message="Merge branch '<branch>' — <Category>: <what landed>"

To commit on a trunk anyway, run `git commit --no-verify`.
EOF
exit 1
