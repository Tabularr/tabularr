import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import {afterEach, describe, expect, it} from "vitest";
import {mainCheckoutFor} from "../Visual/fixture-tree.mjs";

/**
 * The visual suite keeps its browser profiles under the main checkout, and this is what finds
 * it. A wrong answer puts them back inside a worktree, where one profile the host refuses to
 * release makes the whole worktree undeletable, which cost two reboots and a safe mode boot
 * to clear once already.
 *
 * Every failure path is graded too, because they all return `rootDir`, and returning `rootDir`
 * silently restores exactly the behavior this replaced.
 */
describe("main checkout resolution", () => {
    const created = [];

    function temporaryTree() {
        const made = fs.mkdtempSync(path.join(os.tmpdir(), "fixture-tree-"));
        created.push(made);

        return made;
    }

    afterEach(() => {
        while (created.length > 0) {
            fs.rmSync(created.pop(), {recursive: true, force: true});
        }
    });

    it("returns the tree itself when .git is a directory", () => {
        const main = temporaryTree();
        fs.mkdirSync(path.join(main, ".git"));

        expect(mainCheckoutFor(main)).toBe(main);
    });

    it("returns the main checkout for a worktree", () => {
        const main = temporaryTree();
        const worktree = path.join(main, ".claude", "worktrees", "some-branch-a1b2c3");
        fs.mkdirSync(path.join(main, ".git", "worktrees", "some-branch-a1b2c3"), {recursive: true});
        fs.mkdirSync(worktree, {recursive: true});
        fs.writeFileSync(
            path.join(worktree, ".git"),
            `gitdir: ${path.join(main, ".git", "worktrees", "some-branch-a1b2c3").replaceAll("\\", "/")}\n`,
        );

        expect(mainCheckoutFor(worktree)).toBe(path.resolve(main));
    });

    it("accepts a relative gitdir", () => {
        // Git writes an absolute path here in the versions this repository is used with, and
        // the format permits a relative one. Resolving against the tree covers both.
        const main = temporaryTree();
        const worktree = path.join(main, "wt");
        fs.mkdirSync(path.join(main, ".git", "worktrees", "wt"), {recursive: true});
        fs.mkdirSync(worktree, {recursive: true});
        fs.writeFileSync(path.join(worktree, ".git"), "gitdir: ../.git/worktrees/wt\n");

        expect(mainCheckoutFor(worktree)).toBe(path.resolve(main));
    });

    it("falls back to the tree when the gitdir is not a worktree layout", () => {
        // A layout git may adopt later must not send the suite's scratch somewhere arbitrary.
        const tree = temporaryTree();
        fs.writeFileSync(path.join(tree, ".git"), "gitdir: /somewhere/else/entirely\n");

        expect(mainCheckoutFor(tree)).toBe(tree);
    });

    it("falls back to the tree when .git says nothing useful", () => {
        const tree = temporaryTree();
        fs.writeFileSync(path.join(tree, ".git"), "this is not a gitdir pointer\n");

        expect(mainCheckoutFor(tree)).toBe(tree);
    });

    it("falls back to the tree when there is no .git at all", () => {
        const tree = temporaryTree();

        expect(mainCheckoutFor(tree)).toBe(tree);
    });
});
