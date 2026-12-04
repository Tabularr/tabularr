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
 */

import fs from "node:fs";
import path from "node:path";
import {browserTempDir, browserTempRoot, childrenOf, PROFILE_PREFIX, redirectTempToRunDirectory, removeQuietly, systemTempDir} from "./fixture-paths.mjs";

/** Profile directories older than this are certainly not in use by a live run. */
const STALE_PROFILE_MS = 60 * 60 * 1000;

/**
 * How long a tree's directory must sit untouched before another tree may remove it.
 *
 * A full day rather than the hour used for a single profile, because this reaches across
 * trees. The directory belongs to a checkout that may simply not have run the suite lately,
 * and deleting a live run's profiles is the failure this key exists to prevent. Nothing goes
 * wrong while a retired tree's directory waits, so the timer is set where a false positive
 * cannot happen rather than where the disk is reclaimed soonest.
 */
const RETIRED_TREE_MS = 24 * 60 * 60 * 1000;

/**
 * How long the host-temp sweep may spend before giving up until next run.
 *
 * It needs a budget because most of what it finds cannot be deleted at all: the 165 profile
 * directories sitting in `C:\Windows\Temp` were created by other identities and hold an
 * access-denied `the-real-index`, so every one of them is refused after Node has walked its
 * whole tree. Unbudgeted, that sweep took seven minutes with a run waiting behind it and
 * removed nothing. The pile stops growing because of the redirection, not because of this.
 * This only chips at what is already there, and a few per run is a fine rate for that.
 */
const PRUNE_BUDGET_MS = 2_000;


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

/**
 * Remove the directories of trees that have not run the suite for a day.
 *
 * The trees share a parent now, so a worktree that is deleted leaves its profiles behind with
 * nobody to clean them. This is that owner. It skips this tree's own directory, which
 * {@link emptyRunTempDirectory} has already emptied, and it shares the sweep budget's
 * reasoning: these are the deletions expected to be refused, so they get no retries.
 *
 * @returns {number} How many retired tree directories actually went away.
 */
function pruneRetiredTreeDirectories() {
    const cutoff = Date.now() - RETIRED_TREE_MS;
    const deadline = Date.now() + PRUNE_BUDGET_MS;
    const own = path.basename(browserTempDir);
    let removed = 0;

    for (const name of childrenOf(browserTempRoot)) {
        if (name === own || !name.startsWith("tree-") || Date.now() > deadline) {
            continue;
        }

        const target = path.join(browserTempRoot, name);
        try {
            const found = fs.statSync(target);
            if (!found.isDirectory() || found.mtimeMs > cutoff) {
                continue;
            }
        } catch {
            continue;
        }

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

    const retired = pruneRetiredTreeDirectories();
    if (retired > 0) {
        process.stdout.write(`Pruned ${retired} retired tree director${retired === 1 ? "y" : "ies"} from ${browserTempRoot}.\n`);
    }
}
