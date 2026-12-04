/**
 * Where the visual suite keeps its browser profiles and its fixture data roots, and how it
 * removes the folders earlier runs left behind.
 *
 * Both live under the system temp directory, never under a checkout. The host refuses to
 * release some browser profiles with no process holding them, and a refused profile under a
 * checkout is a folder the maintainer cannot delete in the Documents folder, where one once made
 * a whole worktree undeletable until a reboot to safe mode. Under the system temp a refused
 * profile costs only disk. The fixture data roots and the server logs are seeded or written
 * again by every run, so nothing but a person after a failed run reads them, which makes them
 * temp files too.
 *
 * Side effect free on purpose, like `fixture-port.mjs`: `fixture-paths.mjs` rewrites the
 * environment when it is imported, and the placement and the pruning are the parts worth testing.
 * See docs/TESTING.md "The visual suite".
 */

import fs from "node:fs";
import path from "node:path";

/** The folder under the system temp that holds every tree's browser profiles. */
export const BROWSER_TEMP_FOLDER = "tabularr-visual-chrome";

/** The folder under the system temp that holds every tree's fixture data roots and server logs. */
export const FIXTURE_TEMP_FOLDER = "tabularr-visual-fixture";

/** The name of one tree's folder starts with this, followed by its fixture port. */
export const TREE_PREFIX = "tree-";

/** The name of one worker slot's folder inside a tree's fixture folder starts with this, followed by the slot. */
export const SLOT_PREFIX = "slot-";

/**
 * How long a tree's folder must sit untouched before another tree's run removes it.
 *
 * A full day, because the folder belongs to a checkout that may simply not have run the suite
 * lately, and removing a live run's profiles is the failure the per-tree folder exists to
 * prevent. Nothing goes wrong while a retired tree's folder waits.
 */
export const RETIRED_TREE_MS = 24 * 60 * 60 * 1000;

/**
 * How long one pruning pass may spend before it leaves the rest to the next run.
 *
 * The folders it reaches are the ones a host may refuse, and Node walks a whole tree before it
 * reports the refusal, so an unbounded pass could hold a run back for minutes.
 */
export const PRUNE_BUDGET_MS = 2_000;

/**
 * The folder that holds every tree's browser profiles.
 *
 * @param {string} systemTemp The host's own temp directory, captured before the suite redirects it.
 * @returns {string}
 */
export function browserTempRootFor(systemTemp) {
    return path.join(systemTemp, BROWSER_TEMP_FOLDER);
}

/**
 * The folder that holds every tree's fixture data roots and server logs.
 *
 * @param {string} systemTemp The host's own temp directory, captured before the suite redirects it.
 * @returns {string}
 */
export function fixtureTempRootFor(systemTemp) {
    return path.join(systemTemp, FIXTURE_TEMP_FOLDER);
}

/**
 * One worker slot's fixture data root inside a tree's fixture folder, which
 * {@link treeTempDirFor} names. Each slot has its own, because its server writes to its own
 * database and config.json.
 *
 * @param {string} treeDir
 * @param {number} slot Playwright's `parallelIndex`, from 0.
 * @returns {string}
 */
export function fixtureSlotDirFor(treeDir, slot) {
    return path.join(treeDir, `${SLOT_PREFIX}${slot}`);
}

/**
 * One tree's folder inside a shared root, keyed by its fixture port.
 *
 * The port is already the tree's identity, derived from the checkout path and distinct per
 * worktree, so two trees running the suite at once never share a folder. The isolation matters
 * because global setup empties the tree's folder at the start of a run, and a shared folder
 * would have one run deleting another run's live profiles.
 *
 * @param {string} root
 * @param {number} port
 * @returns {string}
 */
export function treeTempDirFor(root, port) {
    return path.join(root, `${TREE_PREFIX}${port}`);
}

/**
 * Delete a file or tree if the host will let go of it, and shrug if it will not.
 *
 * Every deletion this suite performs is housekeeping, and every one can be legitimately
 * refused: a browser orphaned by an interrupted run still owns files inside its profile
 * (`EBUSY: resource busy or locked` on `Default/Account Web Data`), and the host temp holds
 * profiles another identity created. A tidy-up that throws would turn "could not clean up"
 * into "the visual suite will not start", which is the worse bug of the two.
 *
 * `maxRetries` is worth setting to 0 for anything speculative, because Node retries per entry,
 * so a deep tree whose files are all refused costs `entries * retries * retryDelay` before it
 * gives up. 165 such trees took seven minutes at the default.
 *
 * @param {string} target
 * @param {number} maxRetries
 * @returns {boolean} Whether it is gone.
 */
export function removeQuietly(target, maxRetries = 3) {
    try {
        fs.rmSync(target, {recursive: true, force: true, maxRetries, retryDelay: 200});

        return true;
    } catch {
        return false;
    }
}

/**
 * The names directly inside a directory, or none at all if it cannot be read.
 *
 * @param {string} directory
 * @returns {string[]}
 */
export function childrenOf(directory) {
    try {
        return fs.readdirSync(directory);
    } catch {
        return [];
    }
}

/**
 * Remove the folders of trees that have not run the suite for a while, best effort.
 *
 * A worktree that is deleted leaves its folder behind with nobody else to clean it, and this
 * is that owner. It skips the calling tree's own folder, which global setup empties instead,
 * and anything not named like a tree folder. A folder the host refuses is counted as kept and
 * the pass goes on to the next one, so a refusal never fails a run.
 *
 * @param {string} root The shared root, {@link browserTempRootFor}.
 * @param {string} own The calling tree's folder name, which is never removed here.
 * @param {{idleMs?: number, budgetMs?: number, now?: number, remove?: (target: string) => unknown}} [options]
 *        `remove` deletes one folder and throws or returns false when it is refused.
 * @returns {number} How many folders went away.
 */
export function pruneTreeDirectories(root, own, options = {}) {
    const now = options.now ?? Date.now();
    const cutoff = now - (options.idleMs ?? RETIRED_TREE_MS);
    const deadline = Date.now() + (options.budgetMs ?? PRUNE_BUDGET_MS);
    // No retries: these are the deletions expected to be refused.
    const remove = options.remove ?? ((target) => removeQuietly(target, 0));
    let removed = 0;

    for (const name of childrenOf(root)) {
        if (name === own || !name.startsWith(TREE_PREFIX) || Date.now() > deadline) {
            continue;
        }

        const target = path.join(root, name);
        try {
            const found = fs.statSync(target);
            if (!found.isDirectory() || found.mtimeMs > cutoff) {
                continue;
            }
            if (remove(target) !== false && !fs.existsSync(target)) {
                removed += 1;
            }
        } catch {
            // Refused, or gone between the listing and the stat. Either way it is not counted.
        }
    }

    return removed;
}
