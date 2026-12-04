/**
 * `pretest:visual`. Reseed one fixture data root per worker slot, each told its own port.
 *
 * A thin wrapper around `prepare-fixture.php`, and it exists because the fixture ports and data
 * roots have exactly ONE owner (`fixture-paths.mjs`), and PHP cannot read a `.mjs`. A second
 * implementation of the derivation in PHP would be a second opinion about which port is ours,
 * and a second chance to kill another checkout's fixture server, which is the failure this whole
 * arrangement exists to prevent. So each slot's port and directory are computed here and handed
 * down in the environment, where `prepare-fixture.php` and the reaper it calls simply read them.
 *
 * The slots seed concurrently. Each one owns its database, its config.json and its port, so
 * nothing is shared between them. The help pages are built once before them, into `help/` at
 * the checkout's root, the program folder every slot's server reads them from.
 */

import {spawn, spawnSync} from "node:child_process";
import path from "node:path";
import {rootDir, visualFixtureDirFor, visualPortForSlot, visualSlots} from "./fixture-paths.mjs";

/**
 * How long one slot's seeder may run. A seed takes under a second, and it starts with the same
 * reaper the teardown runs, whose `netstat` and `Get-CimInstance` calls have no limit of their
 * own. This runs before Playwright starts, so no Playwright timeout covers it.
 */
const SEED_TIMEOUT_MS = 120_000;

/**
 * Builds the help pages the way a package does, so the Help page lists real pages. Without
 * them the page shows the build command and logs a missing folder on every visit.
 */
function buildHelp() {
    const built = spawnSync(
        process.env.VISUAL_PHP || "php",
        [path.join(rootDir, "tools", "build-help.php"), `--out=${path.join(rootDir, "help")}`],
        {cwd: rootDir, stdio: "inherit", timeout: SEED_TIMEOUT_MS, windowsHide: true},
    );
    if (built.error) {
        process.stderr.write(`Could not run the help build: ${built.error.message}
`);
    }

    return built.status ?? 1;
}

function seed(slot) {
    return new Promise((resolve) => {
        const child = spawn(
            process.env.VISUAL_PHP || "php",
            [path.join(rootDir, "tests", "Visual", "prepare-fixture.php")],
            {
                cwd: rootDir,
                stdio: "inherit",
                timeout: SEED_TIMEOUT_MS,
                windowsHide: true,
                env: {
                    ...process.env,
                    VISUAL_PORT: String(visualPortForSlot(slot)),
                    VISUAL_FIXTURE_DIR: visualFixtureDirFor(slot),
                },
            },
        );
        child.on("error", (error) => {
            process.stderr.write(`Could not run the visual fixture seeder for slot ${slot}: ${error.message}\n`);
            resolve(1);
        });
        child.on("exit", (code, signal) => {
            if (signal !== null) {
                process.stderr.write(`The visual fixture seeder for slot ${slot} was stopped after ${SEED_TIMEOUT_MS / 1000}s.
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

const statuses = await Promise.all(visualSlots.map(seed));

process.exit(statuses.find((status) => status !== 0) ?? 0);
