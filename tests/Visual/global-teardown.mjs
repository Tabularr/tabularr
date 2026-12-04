/**
 * Leave nothing of this run behind: no process on the fixture port, no runner on the fixture
 * database, no browser profile tree in the host's temp.
 *
 * Playwright cannot do the first two itself. Its `webServer` shutdown is a documented no-op on
 * Windows ("Graceful shutdown is not supported on Windows"), so it kills the process TREE,
 * and the runner the web server spawns is detached and non-inheriting by construction, which
 * is what a process tree is defined not to include. A run that ends without this leaves a
 * `php -S` bound to the port and a runner holding the fixture database, and the next run dies
 * on `is already used` before it has reached a single test.
 *
 * This runs BEFORE Playwright stops the web server. A global teardown's task is registered
 * ahead of the webServer plugin's, and teardowns unwind in reverse. So killing the server
 * here is the run's real shutdown and Playwright's is the formality.
 *
 * The killing itself is `release-fixture-processes.php`, which `pretest:visual` also runs
 * before it resets the database. One reaper, both ends of the run.
 * See docs/TESTING.md "The visual suite".
 */

import {execFile} from "node:child_process";
import path from "node:path";
import {browserTempDir, childrenOf, removeQuietly, restoreSystemTemp, rootDir, visualDatabaseFor, visualPortForSlot, visualSlots} from "./fixture-paths.mjs";

/**
 * How long one slot's reaper may run. It shells out to `netstat` and to PowerShell's
 * `Get-CimInstance`, and a WMI query that never answers would otherwise hold the run forever,
 * because Playwright's globalTimeout has already been spent by the time teardown starts.
 */
const REAPER_TIMEOUT_MS = 60_000;

/**
 * Release one worker slot's server and runner. Each slot has its own port and database, so the
 * slots are released together rather than one after another.
 *
 * @returns {Promise<void>}
 */
function releaseFixtureProcesses(slot) {
    const reaper = path.join(rootDir, "tests", "Visual", "release-fixture-processes.php");

    return new Promise((resolve) => {
        execFile(process.env.VISUAL_PHP || "php", [reaper], {
            cwd: rootDir,
            encoding: "utf8",
            timeout: REAPER_TIMEOUT_MS,
            windowsHide: true,
            env: {
                ...process.env,
                TABULARR_DB_PATH: visualDatabaseFor(slot),
                VISUAL_PORT: String(visualPortForSlot(slot)),
            },
        }, (error, stdout, stderr) => {
            const said = `${stdout ?? ""}${stderr ?? ""}`.trim();
            if (said !== "") {
                process.stdout.write(`${said}
`);
            }
            if (error !== null) {
                // Reported, never thrown: a teardown that fails the run would turn "the tidy-up
                // could not run" into "the suite is red", and the result is already decided.
                const reason = error.killed ? `gave up after ${REAPER_TIMEOUT_MS / 1000}s` : error.message;
                process.stdout.write(`The fixture reaper for port ${visualPortForSlot(slot)} ${error.killed ? reason : `failed: ${reason}`}.
`);
            }
            resolve();
        });
    });
}

function removeRunTempDirectory() {
    // Hand this process's temp back first. It is pointed inside the tree about to go.
    restoreSystemTemp();

    // Per profile, then the directory: a browser that has not finished dying still owns files
    // in one of them, and deleting the tree in one call would let that one keep all the others.
    // Never fatal. The next run's global setup sweeps again, so a missed one costs a run's disk.
    for (const name of childrenOf(browserTempDir)) {
        removeQuietly(path.join(browserTempDir, name));
    }
    removeQuietly(browserTempDir);
}

export default async function globalTeardown() {
    await Promise.all(visualSlots.map(releaseFixtureProcesses));
    removeRunTempDirectory();
}
