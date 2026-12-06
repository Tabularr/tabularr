/**
 * `pretest:visual`. Builds the help pages, and releases what an earlier run of this tree left on
 * each worker slot's port and database, so Playwright finds every port free.
 *
 * Each slot's server seeds its own data root before it starts, in `fixture-server.mjs`, so a run
 * started without this step still serves the fixture. The ports and data roots have exactly ONE
 * owner (`fixture-paths.mjs`), and PHP cannot read a `.mjs`, so each slot's port and database are
 * computed here and handed down in the environment, where the reaper simply reads them. The help
 * pages are built into `help/` at the checkout's root, the program folder every slot's server
 * reads them from.
 */

import {spawn, spawnSync} from "node:child_process";
import path from "node:path";
import {rootDir, visualDatabaseFor, visualPortForSlot, visualSlots} from "./fixture-paths.mjs";

/**
 * How long the help build or one slot's reaper may run. The reaper's `netstat` and
 * `Get-CimInstance` calls have no limit of their own, and this runs before Playwright starts, so
 * no Playwright timeout covers it.
 */
const STEP_TIMEOUT_MS = 120_000;

/**
 * Builds the help pages the way a package does, so the Help page lists real pages. Without
 * them the page shows the build command and logs a missing folder on every visit.
 */
function buildHelp() {
    const built = spawnSync(
        process.env.VISUAL_PHP || "php",
        [path.join(rootDir, "tools", "build-help.php"), `--out=${path.join(rootDir, "help")}`],
        {cwd: rootDir, stdio: "inherit", timeout: STEP_TIMEOUT_MS, windowsHide: true},
    );
    if (built.error) {
        process.stderr.write(`Could not run the help build: ${built.error.message}
`);
    }

    return built.status ?? 1;
}

/** Stops a server or runner an earlier run of this tree left on the slot's port or database. */
function release(slot) {
    return new Promise((resolve) => {
        const child = spawn(
            process.env.VISUAL_PHP || "php",
            [path.join(rootDir, "tests", "Visual", "release-fixture-processes.php")],
            {
                cwd: rootDir,
                stdio: "inherit",
                timeout: STEP_TIMEOUT_MS,
                windowsHide: true,
                env: {
                    ...process.env,
                    VISUAL_PORT: String(visualPortForSlot(slot)),
                    TABULARR_DB_PATH: visualDatabaseFor(slot),
                },
            },
        );
        child.on("error", (error) => {
            process.stderr.write(`Could not run the visual fixture reaper for slot ${slot}: ${error.message}
`);
            resolve(1);
        });
        child.on("exit", (code, signal) => {
            if (signal !== null) {
                process.stderr.write(`The visual fixture reaper for slot ${slot} was stopped after ${STEP_TIMEOUT_MS / 1000}s.
`);
            }
            resolve(code ?? 1);
        });
    });
}

const helpStatus = buildHelp();
if (helpStatus !== 0) {
    process.exit(helpStatus);
}

const statuses = await Promise.all(visualSlots.map(release));

process.exit(statuses.find((status) => status !== 0) ?? 0);
