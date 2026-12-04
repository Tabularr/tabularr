/**
 * The visual suite's `php -S`, with its access log filtered off its stderr.
 *
 * Playwright's `webServer.stderr` is all-or-nothing, and neither setting was any good on its
 * own. `"ignore"` is what the suite ran with for a long time, and it swallowed the two lines
 * that matter. "Failed to listen on 127.0.0.1:<port>" and any boot fatal. leaving a failed
 * start indistinguishable from a slow one: the run sat at the readiness poll for its full
 * 120s saying nothing at all. `"pipe"` says both, and buries them under a few hundred KB of
 * access lines, because PHP's built-in server logs every request to stderr and a full pass
 * makes tens of thousands of them.
 *
 * So the access log is separated from everything else here rather than chosen between:
 * ordinary 1xx-3xx request lines go only to `var/visual-server.log` (`visual-server-<slot>.log`
 * for worker slots past 0), and every other line.
 * The startup banner, a failed bind, a PHP warning, a 4xx/5xx response. Is forwarded live to
 * the reporter. The whole stream is on disk either way, so a run that still ends up puzzling
 * has the unabridged copy.
 *
 * See docs/TESTING.md "The visual suite".
 */

import {spawn} from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import {rootDir, systemTempDir, visualPortForSlot, visualServerLogFor} from "./fixture-paths.mjs";

// The worker slot this server answers, told by `playwright.config.mjs` through the environment.
const slot = Number(process.env.VISUAL_SLOT || 0);
const port = visualPortForSlot(slot);
const logPath = visualServerLogFor(slot);

/**
 * One request, served and logged. Three shapes come out of PHP's built-in server:
 * `[date] 127.0.0.1:54321 [200]: GET /path`, and the bare `Accepted` / `Closing` pair that
 * brackets it. The status is captured rather than matched, because a 4xx or 5xx line is the
 * opposite of noise. It is usually the reason the run is failing.
 */
const REQUEST_LINE = /^\[[^\]]+]\s+(?:\d{1,3}(?:\.\d{1,3}){3}|\[[\da-f:]+]):\d+\s+(?:\[(\d{3})]:|Accepted|Closing)/i;

function isNoise(line) {
    const match = REQUEST_LINE.exec(line);
    if (match === null) {
        return false;
    }

    return match[1] === undefined || Number(match[1]) < 400;
}

fs.mkdirSync(path.dirname(logPath), {recursive: true});
const log = fs.createWriteStream(logPath, {flags: "w"});

// ABSOLUTE document root and router, for two unrelated reasons. `-t web` resolved against the
// wrong working directory serves the MAIN checkout while every other part of the run points at
// this one. A failure that looks like nothing at all. And it is the only way the tree ends up
// in the process's command line, which is what lets the reaper prove a `php -S` on this port is
// this tree's before it kills it.
const documentRoot = path.join(rootDir, "web");

// The memory and the opcode cache of the app's own server. Under a development php.ini the
// built-in server has the 128 MB default and no opcode cache for the command line, so every
// request compiled its classes again and peaked near 120 MB, and a page that needed a little
// more ended in "Allowed memory size exhausted", which failed pictures that had nothing to do
// with the page and, in a worktree, failed every test. `.claude/launch.json` gives the preview
// 1 GB, and production's php.ini turns the cache on.
const php = spawn(
    process.env.VISUAL_PHP || "php",
    [
        "-d", "memory_limit=1G",
        "-d", "opcache.enable_cli=1",
        "-S", `127.0.0.1:${port}`, "-t", documentRoot, path.join(documentRoot, "router.php"),
    ],
    {
        cwd: rootDir,
        stdio: ["ignore", "inherit", "pipe"],
        // Hand PHP the HOST's temp back. `fixture-paths.mjs` points TEMP at a per-run directory
        // for the BROWSER's profile, and that directory is deleted at teardown, while WebKernel
        // puts the application's PHP session store under `sys_get_temp_dir()`. Inheriting the
        // redirect would quietly move the sessions of the app under test inside a tree the run
        // itself removes. The browser is what needed the redirection; nothing else does.
        env: {...process.env, TEMP: systemTempDir, TMP: systemTempDir, TMPDIR: systemTempDir},
    },
);

let pending = "";
php.stderr.setEncoding("utf8");
php.stderr.on("data", (chunk) => {
    log.write(chunk);
    pending += chunk;

    // Split on the newline, keep the tail: a chunk boundary lands mid-line often enough that
    // testing chunks instead of lines would let an access line through and truncate a real one.
    const lines = pending.split("\n");
    pending = lines.pop() ?? "";
    for (const line of lines) {
        if (line.trim() !== "" && !isNoise(line)) {
            process.stderr.write(`${line}\n`);
        }
    }
});

php.on("error", (error) => {
    process.stderr.write(`Could not start the visual fixture server: ${error.message}\n`);
    process.exit(1);
});

php.on("exit", (code, signal) => {
    if (pending.trim() !== "" && !isNoise(pending)) {
        process.stderr.write(`${pending}\n`);
    }
    log.end();
    // A signaled exit still has to be a non-zero code, or Playwright reads the server as
    // having stopped cleanly and reports nothing about why the run lost its server.
    process.exit(code ?? (signal ? 1 : 0));
});

for (const signal of ["SIGINT", "SIGTERM", "SIGHUP"]) {
    process.on(signal, () => {
        php.kill();
    });
}
