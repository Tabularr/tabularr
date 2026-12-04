#!/bin/sh
#
# Refuses a commit made directly on master.
#
# Work lands on master only through `php tools/gate.php land`, which tests the merge and moves
# master only when it passes. A commit made on master skips the tests and the changelog check, so
# the next landing finds the damage in master itself.
#
# A merge finished by hand is let through. `pre-merge-commit` refuses the merge git completes on
# its own and never calls this script. A merge that stopped on a conflict is finished with
# `git commit`, which fires `pre-commit`, and MERGE_HEAD is present for exactly that case.
#
# Edits made on master are not lost when this refuses. `git switch -c <branch>` carries
# the working tree and the index to a new branch, and the commit is made there.
#
# `git commit --no-verify` is the documented way past it, named in the refusal message.
set -e

branch="$(git symbolic-ref --short -q HEAD || true)"
if [ "$branch" != "master" ]; then
    exit 0
fi

if git rev-parse -q --verify MERGE_HEAD >/dev/null; then
    exit 0
fi

cat >&2 <<'EOF'
Refused: master takes merges only, and this commit is not one.

The staged changes are safe. Move them to a branch and commit there:

    git switch -c <branch>
    git commit

Then land the branch with:

    php tools/gate.php land <branch> --message="Merge branch '<branch>' — <Category>: <what landed>"

To commit on master anyway, run `git commit --no-verify`.
EOF
exit 1
