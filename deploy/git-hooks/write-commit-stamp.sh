#!/bin/sh
#
# Writes the current commit into `.commit-stamp` at the top of the working tree.
#
# The file holds two lines, the short hash from `git rev-parse --short HEAD` and the commit
# count from `git rev-list --count HEAD` plus the base offset. The count is the number
# packaging stamps into `AppVersion::BUILD`, so a copied checkout of commit N reports the
# same fourth version segment as a package of commit N.
#
# The commit and its count are known at commit time rather than at run time, so they are
# written down then. A deployed copy has no `.git`, and neither does an install made by
# unpacking a source tree, so asking `git` at run time answers only on a box that holds a
# repository. Every mechanism that copies the tree carries this file along with the code,
# nothing has to be installed on the target, and no process is spawned to read it.
#
# Rules this file lives by:
#
# - Best effort, always exit 0. It runs from `post-commit` and its siblings, and a failure
#   here must not fail the git operation that triggered it.
# - `--show-toplevel` rather than a hardcoded path, so a git worktree stamps its own root
#   and reports the commit it is on.
# - `.commit-stamp` is gitignored. Committing it would make the stamp written after commit N
#   part of commit N+1, always one behind and always dirtying the tree. It is per-tree local
#   state, which is what it describes.
# - Write the hash even when the count cannot be produced. The reader treats a missing or
#   non-numeric count line as a commit-only stamp.
# - The count carries the base offset from `deploy/build-number-base`, because git counts
#   this repository's history and the published repository's history starts after the
#   offset. It is taken without replace refs, because a copy that attaches the older history
#   with one would count the commits the offset already covers. An unreadable base writes a commit-only stamp rather than a number short by the
#   offset. See docs/VERSIONING.md, "Build-number base".
#
# Registered by `git config core.hooksPath deploy/git-hooks`, once per clone, like the
# changelog guard. A tree cloned before this existed has no stamp until its next commit,
# checkout or merge, and `AppVersion::commit()` and `build()` report `dev` until then.
root="$(git rev-parse --show-toplevel 2>/dev/null)" || exit 0
[ -n "$root" ] || exit 0

hash="$(git rev-parse --short HEAD 2>/dev/null)" || exit 0
[ -n "$hash" ] || exit 0

count="$(git --no-replace-objects rev-list --count HEAD 2>/dev/null)" || count=""
base="$(head -n 1 "$root/deploy/build-number-base" 2>/dev/null | tr -d '[:space:]')"
case "$count" in '' | *[!0-9]*) count="" ;; esac
case "$base" in '' | *[!0-9]*) count="" ;; esac
[ -z "$count" ] || count="$((count + base))"

printf '%s\n%s\n' "$hash" "$count" >"$root/.commit-stamp" 2>/dev/null || true
exit 0
