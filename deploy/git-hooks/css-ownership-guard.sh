#!/bin/sh
#
# Runs the CSS class ownership checker on the staged files when a commit stages a stylesheet,
# markup, a script or the ownership manifest.
#
# The checker reads the tree under its working directory. The guard exports the index entries
# the checker reads into a temporary directory and runs this checkout's checker there, so a
# commit that stages one half of a class rename fails here. `GIT_INDEX_FILE` selects the index
# when git sets it. The checker's postcss resolves from the checker's own directory.
#
# The checker fails on any violation in that snapshot. Its message names the class, both files,
# the rule and the fix. The rules are in docs/STYLE_GUIDELINES.md "Class ownership and naming".
#
# A repository without the checker, such as a scratch repository in a hook test, skips it.
# Bypass with `git commit --no-verify`.

root=$(git rev-parse --show-toplevel) || exit 1
cd "$root" || exit 1
checker="$root/tools/css-class-ownership.mjs"

if [ ! -f "$checker" ]; then
    exit 0
fi

if ! git diff --cached --name-only | grep -qE '^(web/assets/css/|web/assets/js/app/|src/|web/[^/]+\.php$|tools/css-ownership)'; then
    exit 0
fi

if ! command -v node >/dev/null 2>&1; then
    echo "The CSS class ownership guard needs node on PATH and cannot find it. Install Node.js or commit with --no-verify." >&2
    exit 1
fi

# The checker's inputs as pathspecs. Layout files are under src.
set -- web/assets/css/app src web/assets/js/app ':(glob)web/*.php' tools/css-ownership.json

# A checkout that matches the index for every input and holds no untracked input is already
# the staged snapshot, and checking it in place skips the export.
if git diff --quiet -- "$@" && [ -z "$(git ls-files --others -- "$@")" ]; then
    directory=$root
else
    snapshot=$(mktemp -d "${TMPDIR:-/tmp}/css-ownership.XXXXXX") || {
        echo "The CSS class ownership guard cannot create a temporary directory. Point TMPDIR at a writable directory or commit with --no-verify." >&2
        exit 1
    }
    trap 'rm -rf "$snapshot"' EXIT
    trap 'exit 1' HUP INT TERM

    # Git for Windows takes a Windows path, which `pwd -W` prints there and refuses elsewhere.
    prefix=$(cd "$snapshot" && { pwd -W 2>/dev/null || pwd; })

    # Parallel checkout exports the 2,300 files in 0.4 s rather than 0.9 s on Windows.
    git ls-files -z -- "$@" \
        | git -c checkout.workers=8 -c checkout.thresholdForParallelism=1 checkout-index -z --stdin --prefix="$prefix/" || {
        echo "The CSS class ownership guard cannot export the staged files to $prefix. Free space there or commit with --no-verify." >&2
        exit 1
    }
    directory=$snapshot
fi

(cd "$directory" && node "$checker") >/dev/null || {
    echo "Refused: the CSS class ownership check failed on the staged files. Stage the rest of the change or fix the classes it names, then commit again." >&2
    exit 1
}
