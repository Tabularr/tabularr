/**
 * Which checkout a tree belongs to, so the suite can keep its scratch out of a worktree.
 *
 * A git worktree is deleted routinely, and a browser profile the host refuses to release makes
 * the whole worktree undeletable. The profiles therefore live under the main checkout, which is
 * never deleted, and this module is the part that finds it.
 *
 * Pure and side effect free on purpose, like `fixture-port.mjs`: `fixture-paths.mjs` rewrites
 * the environment on import, and the resolution is the part worth testing.
 */

import fs from "node:fs";
import path from "node:path";

/**
 * The main checkout a tree belongs to, or the tree itself when it is not a worktree.
 *
 * A worktree carries a `.git` FILE holding `gitdir: <main>/.git/worktrees/<name>`, where a
 * plain checkout carries a `.git` DIRECTORY. The main checkout is three levels above that
 * gitdir, and the shape is verified rather than assumed, because a wrong answer here would
 * put the suite's scratch somewhere nobody expects.
 *
 * Every failure returns `rootDir`, which is where the scratch used to live. A checkout with no
 * `.git` at all, an unreadable pointer and a layout git may adopt later all land there, so the
 * worst case is the previous behavior rather than a crashed run.
 *
 * @param {string} rootDir Absolute path of the tree the suite is running in.
 * @returns {string}
 */
export function mainCheckoutFor(rootDir) {
    const pointer = path.join(rootDir, ".git");

    let found;
    try {
        found = fs.statSync(pointer);
    } catch {
        return rootDir;
    }

    if (found.isDirectory()) {
        return rootDir;
    }

    let contents;
    try {
        contents = fs.readFileSync(pointer, "utf8");
    } catch {
        return rootDir;
    }

    const declared = /^gitdir:\s*(.+?)\s*$/m.exec(contents);
    if (declared === null) {
        return rootDir;
    }

    // Relative in some git versions, absolute in others, and `resolve` takes both.
    const gitDir = path.resolve(rootDir, declared[1]);
    const parts = gitDir.replaceAll("\\", "/").split("/");

    if (parts.length < 4 || parts.at(-2) !== "worktrees" || parts.at(-3) !== ".git") {
        return rootDir;
    }

    return path.resolve(gitDir, "..", "..", "..");
}
