import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import {afterEach, describe, expect, it} from "vitest";
import {browserTempRootFor, fixtureSlotDirFor, fixtureTempRootFor, pruneTreeDirectories, treeTempDirFor} from "../Visual/fixture-temp.mjs";

/**
 * The visual suite keeps its browser profiles under the system temp directory, one folder per
 * tree, and removes the folders earlier runs left there. A profile under a checkout is a folder
 * the maintainer cannot delete in the Documents folder, which is what this placement prevents.
 */
describe("browser profile placement", () => {
    it("puts every tree's profiles in one folder under the system temp", () => {
        const temp = path.join("S:", "Windows", "Temp");

        expect(browserTempRootFor(temp)).toBe(path.join(temp, "tabularr-visual-chrome"));
    });

    it("gives each tree its own folder, named by its fixture port", () => {
        const root = path.join("S:", "Windows", "Temp", "tabularr-visual-chrome");

        expect(treeTempDirFor(root, 9015)).toBe(path.join(root, "tree-9015"));
        expect(treeTempDirFor(root, 9016)).not.toBe(treeTempDirFor(root, 9015));
    });

    it("keeps the profiles out of the checkout that runs the suite", () => {
        const checkout = path.resolve(import.meta.dirname, "..", "..");
        const folder = treeTempDirFor(browserTempRootFor(os.tmpdir()), 9015);

        expect(path.relative(checkout, folder).startsWith("..")).toBe(true);
    });
});

/**
 * Each worker slot's fixture data root and server log live under the system temp too, in the
 * tree's own folder, because every run seeds them again and nothing reads them afterward but a
 * person after a failed run.
 */
describe("fixture data root placement", () => {
    it("puts every tree's fixture data roots in one folder under the system temp", () => {
        const temp = path.join("S:", "Windows", "Temp");

        expect(fixtureTempRootFor(temp)).toBe(path.join(temp, "tabularr-visual-fixture"));
    });

    it("gives each worker slot of a tree its own folder", () => {
        const tree = treeTempDirFor(fixtureTempRootFor(path.join("S:", "Windows", "Temp")), 9015);

        expect(fixtureSlotDirFor(tree, 0)).toBe(path.join(tree, "slot-0"));
        expect(fixtureSlotDirFor(tree, 11)).toBe(path.join(tree, "slot-11"));
    });

    it("keeps the fixture data roots out of the checkout that runs the suite", () => {
        const checkout = path.resolve(import.meta.dirname, "..", "..");
        const slot = fixtureSlotDirFor(treeTempDirFor(fixtureTempRootFor(os.tmpdir()), 9015), 3);

        expect(path.relative(checkout, slot).startsWith("..")).toBe(true);
    });
});

describe("pruning the tree folders of earlier runs", () => {
    const created = [];
    const HOUR = 60 * 60 * 1000;

    function temporaryRoot() {
        const made = fs.mkdtempSync(path.join(os.tmpdir(), "fixture-temp-"));
        created.push(made);

        return made;
    }

    function tree(root, name, ageMs) {
        const folder = path.join(root, name);
        fs.mkdirSync(path.join(folder, "playwright_chromiumdev_profile-x", "Default"), {recursive: true});
        fs.writeFileSync(path.join(folder, "playwright_chromiumdev_profile-x", "Default", "Cookies"), "");
        const when = new Date(Date.now() - ageMs);
        fs.utimesSync(folder, when, when);

        return folder;
    }

    afterEach(() => {
        while (created.length > 0) {
            fs.rmSync(created.pop(), {recursive: true, force: true});
        }
    });

    it("removes another tree's folder once it has been idle past the limit", () => {
        const root = temporaryRoot();
        const idle = tree(root, "tree-9001", 25 * HOUR);

        expect(pruneTreeDirectories(root, "tree-9015", {idleMs: 24 * HOUR})).toBe(1);
        expect(fs.existsSync(idle)).toBe(false);
    });

    it("leaves a tree that ran recently, which may be running now", () => {
        const root = temporaryRoot();
        const live = tree(root, "tree-9002", HOUR);

        expect(pruneTreeDirectories(root, "tree-9015", {idleMs: 24 * HOUR})).toBe(0);
        expect(fs.existsSync(live)).toBe(true);
    });

    it("leaves this tree's own folder and anything not named like a tree", () => {
        const root = temporaryRoot();
        const own = tree(root, "tree-9015", 48 * HOUR);
        const other = tree(root, "keep-me", 48 * HOUR);

        expect(pruneTreeDirectories(root, "tree-9015", {idleMs: 24 * HOUR})).toBe(0);
        expect(fs.existsSync(own)).toBe(true);
        expect(fs.existsSync(other)).toBe(true);
    });

    it("counts a refused folder as kept and goes on to the next one", () => {
        const root = temporaryRoot();
        tree(root, "tree-9003", 48 * HOUR);
        const second = tree(root, "tree-9004", 48 * HOUR);
        const refused = path.join(root, "tree-9003");
        const remove = (target) => {
            if (target === refused) {
                throw new Error("EPERM: operation not permitted");
            }
            fs.rmSync(target, {recursive: true, force: true});
        };

        expect(pruneTreeDirectories(root, "tree-9015", {idleMs: 24 * HOUR, remove})).toBe(1);
        expect(fs.existsSync(refused)).toBe(true);
        expect(fs.existsSync(second)).toBe(false);
    });

    it("returns nothing for a root that does not exist yet", () => {
        expect(pruneTreeDirectories(path.join(temporaryRoot(), "missing"), "tree-9015", {idleMs: HOUR})).toBe(0);
    });
});
