/**
 * Where the visual suite keeps its things, and the one process-wide side effect that has to
 * happen in every process the suite starts.
 *
 * Imported by `playwright.config.mjs`, `global-setup.mjs` and `global-teardown.mjs`, and,
 * through the config, by every worker, because Playwright loads the config file in each one.
 * That is exactly what the temp redirection below needs: the browser is launched by the
 * WORKER, and Playwright picks its `playwright_chromiumdev_profile-*` directory with
 * `os.tmpdir()`, which on Windows is `%TEMP%` of the process doing the launching.
 *
 * Redirecting it matters more than it sounds. Leftover profile directories pile up in the host's
 * temp, most of them holding an access-denied `the-real-index` file that nothing in this suite
 * can delete, and a live worker was caught spinning in `fs.rm` retrying one of them during
 * `browser.close()`. A folder of the suite's own, `tabularr-visual-chrome/tree-<port>` under
 * the host's temp, keeps every run's profiles together where the next run can sweep them, and
 * keeps them out of every checkout. `fixture-temp.mjs` says why that last part matters.
 *
 * See docs/TESTING.md "The visual suite".
 */

import {execFileSync} from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import {fileURLToPath} from "node:url";
import {visualPortFor} from "./fixture-port.mjs";
import {browserTempRootFor, fixtureSlotDirFor, fixtureTempRootFor, treeTempDirFor} from "./fixture-temp.mjs";

export const rootDir = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..", "..");

/**
 * The host's real temp, captured before the redirection below replaces it. `global-setup.mjs`
 * prunes abandoned profiles from here, and the browser profiles live in a folder of their own
 * inside it.
 */
export const systemTempDir = process.env.VISUAL_SYSTEM_TEMP || os.tmpdir();

/** Kept in the environment so a child process, the PHP reaper, a worker, sees the same one. */
process.env.VISUAL_SYSTEM_TEMP = systemTempDir;

/** Where every tree's browser profiles live, `tabularr-visual-chrome` under the host's temp. */
export const browserTempRoot = browserTempRootFor(systemTempDir);

/**
 * The port this tree's fixture server binds. Derived from the checkout path, so two worktrees
 * running the suite at once never share one. See `fixture-port.mjs` for why that matters more
 * than it used to.
 *
 * Still overridable, because any port in the range is an ordinary unreserved port on Windows and
 * an outbound connection (or a service like spoolsv) can be holding it as an ephemeral bind. The
 * failure is "An attempt was made to access a socket in a way forbidden by its access
 * permissions", and `VISUAL_PORT=8834 npm run test:visual` gets past it without editing a file.
 *
 * Published back into the environment because it has exactly ONE owner and every other
 * participant is told: the PHP reaper, the fixture server wrapper, the teardown. Nothing else
 * derives it, and nothing else has a default to fall back to.
 */
export const visualPort = Number(process.env.VISUAL_PORT || visualPortFor(rootDir));
process.env.VISUAL_PORT = String(visualPort);

/** Where every tree's fixture data roots and server logs live, `tabularr-visual-fixture` under the host's temp. */
export const fixtureTempRoot = fixtureTempRootFor(systemTempDir);

/**
 * This tree's fixture folder, keyed by its fixture port like its browser profiles, which holds a
 * folder for each worker slot. Every run seeds the slots again, and global setup removes the
 * folders of trees that have not run for a day.
 */
export const fixtureTreeDir = treeTempDirFor(fixtureTempRoot, visualPort);

/** The worker count when `VISUAL_WORKERS` names none. */
const DEFAULT_WORKERS = 12;

/** The ceiling, which keeps the last worker's port inside the span `fixture-port.mjs` reserves. */
const MAX_WORKERS = 16;

/**
 * How many Playwright workers the run starts, each with its own fixture server and data root.
 *
 * One server per worker because `php -S` answers one request at a time and cannot fork on
 * Windows, and a busy one truncates the `/media` document. One data root per worker because
 * some tests write to the fixture database, and a write is visible to every page another worker
 * photographs while it lasts. `VISUAL_WORKERS=1` restores the single-server run.
 */
export const visualWorkerCount = Math.min(MAX_WORKERS, Math.max(1, Math.trunc(Number(process.env.VISUAL_WORKERS || DEFAULT_WORKERS)) || 1));
process.env.VISUAL_WORKERS = String(visualWorkerCount);

/** Every worker slot, `0` to `visualWorkerCount - 1`, which is Playwright's `parallelIndex`. */
export const visualSlots = Array.from({length: visualWorkerCount}, (_, slot) => slot);

/**
 * The TABULARR_DATA_DIR of one worker slot's fixture server, which `playwright.config.mjs` hands
 * to the server through the environment, as it hands the port, and which `fixture-server.mjs`
 * seeds before it starts PHP.
 * The app data root is TABULARR_DATA_DIR or `<app>/data`, and nothing else.
 */
export function visualFixtureDirFor(slot) {
    return fixtureSlotDirFor(fixtureTreeDir, slot);
}

export function visualDatabaseFor(slot) {
    return path.join(visualFixtureDirFor(slot), "tabularr.db");
}

/** Worker slot 0's data root, the one a single-server caller such as the style fingerprint uses. */
export const visualFixtureDir = visualFixtureDirFor(0);

export const visualDatabase = visualDatabaseFor(0);

/**
 * The TCP ports another process has bound without listening on, which `php -S` cannot take.
 *
 * Windows' print spooler binds thousands of these (9,457 counted on 2026-10-01), and a plain
 * `netstat -ano` does not list them. Only `-q` does. The bind fails with "An attempt was made
 * to access a socket in a way forbidden by its access permissions". A LISTENING port is left
 * out on purpose, because a fixture server an earlier run left behind is one, and the reaper
 * frees that port rather than the run walking past it.
 *
 * @returns {Set<number>}
 */
function portsBoundWithoutListening() {
    if (process.platform !== "win32") {
        return new Set();
    }

    let table;
    try {
        table = execFileSync("netstat", ["-anoq", "-p", "TCP"], {encoding: "utf8", timeout: 10_000, windowsHide: true});
    } catch {
        return new Set();
    }

    const bound = new Set();
    for (const line of table.split("\n")) {
        const found = /^\s*TCP\s+\S+:(\d+)\s+\S+\s+BOUND\b/i.exec(line);
        if (found !== null) {
            bound.add(Number(found[1]));
        }
    }

    return bound;
}

/**
 * The port of every worker slot. Slot 0 is the tree's own port, and each later slot takes the
 * next port up that no other process has bound.
 *
 * Decided once, in the first process that loads this module, and published like the port
 * itself, so the runner, every worker and the teardown agree on the list.
 *
 * @returns {number[]}
 */
function decideSlotPorts() {
    const published = (process.env.VISUAL_SLOT_PORTS ?? "").split(",").filter((port) => port !== "").map(Number);
    if (published.length >= visualWorkerCount && published[0] === visualPort) {
        return published.slice(0, visualWorkerCount);
    }

    const bound = visualWorkerCount > 1 ? portsBoundWithoutListening() : new Set();
    const ports = [visualPort];
    for (let candidate = visualPort + 1; ports.length < visualWorkerCount; candidate++) {
        if (!bound.has(candidate)) {
            ports.push(candidate);
        }
    }

    return ports;
}

const visualSlotPorts = decideSlotPorts();
process.env.VISUAL_SLOT_PORTS = visualSlotPorts.join(",");

export function visualPortForSlot(slot) {
    return visualSlotPorts[slot];
}

export function visualBaseUrlFor(slot) {
    return `http://127.0.0.1:${visualPortForSlot(slot)}`;
}

/** Where one slot's fixture server writes its full stderr, access log included, beside its data. */
export function visualServerLogFor(slot) {
    return path.join(visualFixtureDirFor(slot), "server.log");
}

/**
 * This tree's own folder inside the shared root, keyed by its fixture port, so two worktrees
 * running the suite at once never share one. See {@link treeTempDirFor}.
 */
export const browserTempDir = treeTempDirFor(browserTempRoot, visualPort);

/** Point this process's temp at the per-run directory, creating it if this is the first. */
export function redirectTempToRunDirectory() {
    fs.mkdirSync(browserTempDir, {recursive: true});
    process.env.TEMP = browserTempDir;
    process.env.TMP = browserTempDir;
    process.env.TMPDIR = browserTempDir;
}

export {childrenOf, removeQuietly} from "./fixture-temp.mjs";

/** Hand this process's temp back, so a teardown can delete the run directory it was using. */
export function restoreSystemTemp() {
    process.env.TEMP = systemTempDir;
    process.env.TMP = systemTempDir;
    process.env.TMPDIR = systemTempDir;
}

/** The name Playwright gives every throwaway Chrome profile it creates for a browser. */
export const PROFILE_PREFIX = "playwright_chromiumdev_profile-";

/**
 * How long the run may spend deleting one browser profile directory before it gives up.
 *
 * It is a ceiling on the refusal, not a budget for the ordinary case. A profile the host
 * releases goes in under a second.
 */
const PROFILE_REMOVAL_BUDGET_MS = 3_000;

/** Whether a deletion target is one of those profile directories. */
function isBrowserProfile(target) {
    return typeof target === "string" && path.basename(target).startsWith(PROFILE_PREFIX);
}

/**
 * Bound the deletion `browser.close()` performs on the throwaway Chrome profile.
 *
 * Playwright removes that tree with `fs.promises.rm(dir, {maxRetries: 10})`, and Node retries
 * per entry on a rising delay. The retries suit a file a dying Chrome still holds for a
 * moment. They cannot win here, because the host refuses these directories with no process
 * holding them, so every entry exhausts every retry and the tree stands. 744,235 ms for one
 * 170-entry profile, against 11 ms with the retries off, measured 2026-09-16.
 *
 * A refusal is no longer an error, and what is left behind is what `global-setup.mjs` sweeps
 * on the budget documented there.
 *
 * The patch is on the module because the call sits inside `browser.close()` and takes no
 * options from this side. It is narrowed to these directories by name, so no other deletion
 * in a worker loses its retries or its error.
 *
 * See docs/TESTING.md "The visual suite".
 */
export function capBrowserProfileRemoval() {
    if (fs.promises.rm.name === "removeBrowserProfileWithinBudget") {
        return;
    }

    const remove = fs.promises.rm.bind(fs.promises);
    fs.promises.rm = async function removeBrowserProfileWithinBudget(target, options) {
        if (!isBrowserProfile(target)) {
            return remove(target, options);
        }

        const attempt = remove(target, {...options, maxRetries: 0, retryDelay: 0}).catch(() => undefined);
        let timer;
        const budget = new Promise((resolve) => {
            timer = setTimeout(resolve, PROFILE_REMOVAL_BUDGET_MS);
            timer.unref();
        });

        await Promise.race([attempt, budget]);
        clearTimeout(timer);

        return undefined;
    };
}

redirectTempToRunDirectory();
capBrowserProfileRemoval();
