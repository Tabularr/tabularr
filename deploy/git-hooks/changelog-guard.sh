#!/bin/sh
#
# Refuses a merge to a trunk, `develop` or `master`, finished by hand, that does not change CHANGELOG.md.
#
# `pre-commit` runs it. `php tools/gate.php land` applies the same rule to the branches it lands
# and runs no hook, and `pre-merge-commit` refuses a merge git completes on its own.
#
# It checks one mechanical fact, whether this merge changes CHANGELOG.md at all. Whether the
# entry is accurate or in the right section is a review question. The structural half, the
# headings and sections and dates and ordering, is enforced by
# Tests\Unit\Meta\ChangelogFormatTest, which runs on every branch rather than only at the
# moment of merging.
#
# The comparison is the index against HEAD rather than the merge base against MERGE_HEAD. The
# index holds the merge result while HEAD is still the trunk, so their difference is the merge's
# contribution. A branch that edits CHANGELOG.md into what the trunk already says has contributed
# no entry whatever its own diff claims.
#
# `--no-verify` is the documented way past the guard, named in the refusal message. A merge
# that has nothing to tell a user, a pure refactor or a test-only branch or a documentation
# fix, uses it. A guard with no way past it gets disabled wholesale the first time it is
# wrong, and then it protects nothing.
set -e

# Only the trunks are guarded. Merging a trunk into a feature branch to catch up has no changelog
# to write, and requiring one there would train people to bypass the hook by habit.
branch="$(git symbolic-ref --short -q HEAD || true)"
case "$branch" in
    develop | master) ;;
    *) exit 0 ;;
esac

# Git writes MERGE_HEAD for a merge the user is finishing by hand, so it tells that this commit
# is a merge at all.
merge_head="$(git rev-parse -q --verify MERGE_HEAD || true)"
if [ -z "$merge_head" ]; then
    exit 0
fi

# The merge's own contribution: the staged result against the trunk it is landing on.
if [ -n "$(git diff --cached --name-only HEAD -- CHANGELOG.md)" ]; then
    exit 0
fi

merged_name="$(git name-rev --name-only --refs='refs/heads/*' "$merge_head" 2>/dev/null || echo "$merge_head")"
subject="Merge refused: $merged_name does not change CHANGELOG.md."

cat >&2 <<EOF

  $subject

  Every branch that lands on $branch carries its own entry, written in the branch and
  merged with it. Filing them afterwards does not work - by then the change is one of
  several on $branch and the person who knew what it did has moved on.

  Add the entry under '## [Unreleased]', in the section it belongs to (Added / Changed /
  Fixed / Removed / Security - use the existing heading, do not add a second one), then
  commit again.

  If this branch genuinely has nothing to tell a user - a pure refactor, tests only, an
  internal doc - say so explicitly with --no-verify. The first line lands a branch through
  the gate, and the second finishes this merge by hand:

      php tools/gate.php land <branch> --no-verify --message="..."
      git commit --no-verify

  The rule, and why it is a hook: docs/VERSIONING.md

EOF
exit 1
