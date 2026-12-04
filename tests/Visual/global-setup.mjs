/**
 * Start the run with a temp directory of its own, and stop the historical pile from growing.
 *
 * The redirection itself happens on import of `fixture-paths.mjs`, because it has to have
 * happened in every worker as well and only the config reaches those. What is left for the
 * run's single setup pass is the housekeeping: an empty run directory, and a best-effort sweep
 * of the Chrome profile directories earlier runs abandoned in the host's temp.
 *
 * Nothing here may fail the run. See {@link removeQuietly}. The deletions are per-entry rather
 * than one recursive delete of the whole tree, so one profile a dying browser still holds does
 * not stop the other twenty from going.
 *
 * The host-temp sweep runs on {@link PRUNE_BUDGET_MS}, because most of what it finds cannot be
 * deleted at all: profiles other identities created hold an access-denied `the-real-index`, and
 * every one is refused only after Node has walked its whole tree. The pile stops growing
 * because of the redirection, and this only chips at what is already there.
 *
 * The folders of other trees that have not run the suite for a day go too, their browser
 * profiles and their fixture data roots, through {@link pruneTreeDirectories}, because a deleted
 * worktree leaves its folders with no other owner.
 */

import fs from "node:fs";
import path from "node:path";
import {browserTempDir, browserTempRoot, childrenOf, fixtureTempRoot, fixtureTreeDir, PROFILE_PREFIX, redirectTempToRunDirectory, removeQuietly, systemTempDir} from "./fixture-paths.mjs";
import {PRUNE_BUDGET_MS, pruneTreeDirectories} from "./fixture-temp.mjs";

/** Profile directories older than this are certainly not in use by a live run. */
const STALE_PROFILE_MS = 60 * 60 * 1000;

/** @returns {number} How many leftovers the host would not let go of. */
function emptyRunTempDirectory() {
    redirectTempToRunDirectory();

    let kept = 0;
    for (const name of childrenOf(browserTempDir)) {
        if (!removeQuietly(path.join(browserTempDir, name))) {
            kept += 1;
        }
    }

    return kept;
}

/** @returns {number} How many stale profile directories actually went away. */
function pruneAbandonedBrowserProfiles() {
    const cutoff = Date.now() - STALE_PROFILE_MS;
    const deadline = Date.now() + PRUNE_BUDGET_MS;
    let removed = 0;

    for (const name of childrenOf(systemTempDir)) {
        if (!name.startsWith(PROFILE_PREFIX) || Date.now() > deadline) {
            continue;
        }

        const target = path.join(systemTempDir, name);
        try {
            const found = fs.statSync(target);
            if (!found.isDirectory() || found.mtimeMs > cutoff) {
                continue;
            }
        } catch {
            continue;
        }

        // No retries: these are the ones expected to be refused.
        if (removeQuietly(target, 0)) {
            removed += 1;
        }
    }

    return removed;
}

export default function globalSetup() {
    const kept = emptyRunTempDirectory();
    if (kept > 0) {
        process.stdout.write(`${kept} browser profile(s) from an earlier run are still locked; leaving them in ${browserTempDir}.\n`);
    }

    const removed = pruneAbandonedBrowserProfiles();
    if (removed > 0) {
        process.stdout.write(`Pruned ${removed} abandoned browser profile director${removed === 1 ? "y" : "ies"} from ${systemTempDir}.\n`);
    }

    for (const [root, own] of [[browserTempRoot, browserTempDir], [fixtureTempRoot, fixtureTreeDir]]) {
        const retired = pruneTreeDirectories(root, path.basename(own));
        if (retired > 0) {
            process.stdout.write(`Pruned ${retired} retired tree director${retired === 1 ? "y" : "ies"} from ${root}.\n`);
        }
    }
}
