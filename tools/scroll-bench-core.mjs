/**
 * The pure half of the scroll benchmark: options, the in-page sweep and the statistics.
 *
 * `tools/scroll-bench.mjs` drives the browser and imports this module, which holds nothing
 * that needs one, so `tests/js/scroll-bench-core.test.js` covers it without Playwright.
 */

/** How long a lock file with no process in it yet counts as one another run is writing. */
export const LOCK_WRITE_GRACE_MS = 10000;

/** The sweeps a run makes unless told otherwise: pixels moved a frame, then frames. */
export const DEFAULT_SPEEDS = [[100, 150], [400, 120], [1500, 60]];

export const DEFAULTS = Object.freeze({
    url: "",
    query: "",
    selector: "#media-table-wrapper .virtual-table-shell",
    throttles: [1, 4],
    speeds: DEFAULT_SPEEDS,
    repeats: 1,
    viewport: {width: 1920, height: 1080},
    dpr: 1,
    pointer: true,
    headed: false,
    executable: "",
    label: "",
    out: "",
    budgetP90Ms: null,
    budgetLongTaskMs: null,
    budgetWorkP90Ms: null,
    blankProbe: "shell.gridUnfilled",
    workProbe: "none",
    lock: true,
    readyTimeoutMs: 600000,
    idleMs: 1500,
    help: false,
});

export const USAGE = `Usage: node tools/scroll-bench.mjs --url=<base url> [options]

Loads /media in Chromium, moves the table a fixed distance every frame and reports how long
the frames took. See docs/TABLE_BENCHMARK.md, "Scroll benchmark".

  --url=URL               The app's base url, such as http://127.0.0.1:8321. Required.
  --query=QUERY           The /media query string, without the question mark.
  --throttles=1,4,6       CPU throttle rates, one set of sweeps at each. Default 1,4.
  --speeds=100,400,1500   Pixels a frame. Default 100,400,1500.
  --frames=N              Frames a sweep. Default 150, 120 and 60 for the default speeds, else 120.
  --repeats=N             Sweeps at each speed and throttle, pooled into one result. Default 1.
  --viewport=WxH          Default 1920x1080.
  --dpr=N                 Device pixel ratio. Default 1.
  --no-pointer            Keeps the pointer off the table, so no row is hovered.
  --selector=CSS          The scroll container. Default "${DEFAULTS.selector}".
  --blank-probe=EXPR      How to tell an unfilled viewport: "none", or a JavaScript
                          expression of \`shell\` that returns the unfilled share of the
                          viewport from 0 to 1. Default shell.gridUnfilled, the share of the
                          grid's last frame drawn as placeholders.
  --work-probe=EXPR       A JavaScript expression of \`shell\` that returns an array the page
                          appends each frame's script milliseconds to, such as
                          "shell.gridFrameWork". The sweep empties it first and reports its
                          median, 90th percentile and largest. Default none.
  --executable=PATH       Another Chromium build, such as Brave, instead of Playwright's.
  --headed                Shows the window.
  --label=TEXT            A name for the run, written to every output line.
  --out=FILE              Appends the run to a JSONL file.
  --budget-p90-ms=N       Exit 1 when a sweep's 90th percentile frame is over N ms.
  --budget-long-task-ms=N Exit 1 when a sweep's long tasks add up to more than N ms.
  --budget-work-p90-ms=N  Exit 1 when a sweep's 90th percentile frame work is over N ms.
  --no-lock               Runs at once rather than waiting for another run on this machine
                          to finish. Two runs at the same time slow each other.
`;

/**
 * Parses the command line into options, or returns `{error}` naming the first bad argument.
 *
 * @param {string[]} argv
 * @returns {typeof DEFAULTS | {error: string}}
 */
export function parseArgs(argv) {
    const options = {...DEFAULTS, viewport: {...DEFAULTS.viewport}};
    let frames = null;
    let speeds = null;
    for (const arg of argv) {
        const match = /^--([a-z0-9-]+)(?:=(.*))?$/.exec(arg);
        if (!match) return {error: `Unknown argument: ${arg}`};
        const [, name, value = ""] = match;
        const number = Number(value);
        switch (name) {
            case "help": options.help = true; break;
            case "url": options.url = value.replace(/\/+$/, ""); break;
            case "query": options.query = value.replace(/^\?/, ""); break;
            case "selector": options.selector = value; break;
            case "label": options.label = value; break;
            case "out": options.out = value; break;
            case "executable": options.executable = value; break;
            case "blank-probe":
                if (value === "") return {error: "--blank-probe takes none or an expression"};
                options.blankProbe = value;
                break;
            case "work-probe":
                if (value === "") return {error: "--work-probe takes none or an expression"};
                options.workProbe = value;
                break;
            case "no-lock": options.lock = false; break;
            case "headed": options.headed = true; break;
            case "no-pointer": options.pointer = false; break;
            case "throttles": {
                const list = numberList(value);
                if (!list) return {error: `--throttles takes numbers of 1 or more: ${value}`};
                options.throttles = list;
                break;
            }
            case "speeds": {
                const list = numberList(value);
                if (!list) return {error: `--speeds takes pixel counts: ${value}`};
                speeds = list;
                break;
            }
            case "frames":
                if (!Number.isInteger(number) || number < 2) return {error: `--frames takes a whole number of 2 or more: ${value}`};
                frames = number;
                break;
            case "repeats":
                if (!Number.isInteger(number) || number < 1) return {error: `--repeats takes a whole number: ${value}`};
                options.repeats = number;
                break;
            case "dpr":
                if (!(number > 0)) return {error: `--dpr takes a positive number: ${value}`};
                options.dpr = number;
                break;
            case "viewport": {
                const size = /^(\d+)x(\d+)$/.exec(value);
                if (!size) return {error: `--viewport takes WIDTHxHEIGHT: ${value}`};
                options.viewport = {width: Number(size[1]), height: Number(size[2])};
                break;
            }
            case "budget-p90-ms":
                if (!(number > 0)) return {error: `--budget-p90-ms takes a positive number: ${value}`};
                options.budgetP90Ms = number;
                break;
            case "budget-long-task-ms":
                if (!(number >= 0) || value === "") return {error: `--budget-long-task-ms takes a number: ${value}`};
                options.budgetLongTaskMs = number;
                break;
            case "budget-work-p90-ms":
                if (!(number > 0)) return {error: `--budget-work-p90-ms takes a positive number: ${value}`};
                options.budgetWorkP90Ms = number;
                break;
            default:
                return {error: `Unknown option: --${name}`};
        }
    }
    if (speeds) {
        options.speeds = speeds.map((px) => [px, frames ?? 120]);
    } else if (frames) {
        options.speeds = DEFAULT_SPEEDS.map(([px]) => [px, frames]);
    }
    if (!options.help && !options.url) return {error: "--url is required"};
    return options;
}

/**
 * @param {string} value
 * @returns {number[] | null}
 */
function numberList(value) {
    const list = value.split(",").map((part) => Number(part.trim()));
    return list.length > 0 && list.every((n) => Number.isFinite(n) && n >= 1) ? list : null;
}

/**
 * The value at quantile `q` of an ascending list, by the nearest rank below.
 *
 * @param {number[]} sorted
 * @param {number} q
 */
export function quantile(sorted, q) {
    if (sorted.length === 0) return 0;
    return sorted[Math.min(sorted.length - 1, Math.floor(q * sorted.length))];
}

/**
 * Turns frame intervals and long task durations into one sweep's result.
 *
 * @param {number[]} intervals Milliseconds between consecutive animation frames.
 * @param {number[]} longTasks Durations of the long tasks the sweep saw.
 * @param {number[]} [blank] The unfilled share of the viewport at each frame, from 0 to 1.
 * @param {number[]} [work] The page's script time at each frame, from the work probe.
 */
export function summarize(intervals, longTasks, blank = [], work = []) {
    const sorted = [...intervals].sort((a, b) => a - b);
    const workSorted = [...work].sort((a, b) => a - b);
    const round = (n) => Math.round(n * 10) / 10;
    const total = intervals.reduce((sum, n) => sum + n, 0);
    return {
        frames: sorted.length,
        p50: round(quantile(sorted, 0.5)),
        p90: round(quantile(sorted, 0.9)),
        p99: round(quantile(sorted, 0.99)),
        max: round(sorted.length ? sorted[sorted.length - 1] : 0),
        over50: sorted.filter((n) => n > 50).length,
        over100: sorted.filter((n) => n > 100).length,
        fps: total > 0 ? round(1000 * sorted.length / total) : 0,
        longTasks: longTasks.length,
        longTaskMs: Math.round(longTasks.reduce((sum, n) => sum + n, 0)),
        longTaskMax: Math.round(Math.max(0, ...longTasks)),
        blankPct: blank.length ? round(100 * blank.reduce((sum, n) => sum + n, 0) / blank.length) : null,
        workP50: workSorted.length ? round(quantile(workSorted, 0.5)) : null,
        workP90: workSorted.length ? round(quantile(workSorted, 0.9)) : null,
        workMax: workSorted.length ? round(workSorted[workSorted.length - 1]) : null,
    };
}

/**
 * Runs in the page: moves the scroll container `px` pixels every animation frame for
 * `frames` frames, turning back at either end, and returns the raw intervals and long tasks.
 *
 * It uses nothing of the app but the container and the probes. The blank probe reads the frame
 * already drawn, before the next move, so it adds no layout. The work
 * probe names an array the page fills, which the sweep empties first and copies at the end.
 *
 * @param {{selector: string, px: number, frames: number, probe: string, workProbe?: string}} args
 */
export function sweepInPage({selector, px, frames, probe, workProbe = "none"}) {
    const shell = document.querySelector(selector);
    if (!shell) return Promise.resolve({error: `No element matches ${selector}`});
    let measureBlank = null;
    if (probe && probe !== "none") {
        const expression = new Function("shell", `return (${probe});`);
        measureBlank = () => Math.min(1, Math.max(0, Number(expression(shell)) || 0));
    }
    let workList = null;
    if (workProbe && workProbe !== "none") {
        const list = new Function("shell", `return (${workProbe});`)(shell);
        if (!Array.isArray(list)) return Promise.resolve({error: `--work-probe ${workProbe} is not an array on this page`});
        workList = list;
        workList.length = 0;
    }
    const blank = [];
    const longTasks = [];
    const observer = new PerformanceObserver((list) => {
        for (const entry of list.getEntries()) longTasks.push(entry.duration);
    });
    observer.observe({type: "longtask"});
    const intervals = [];
    let direction = 1;
    let turns = 0;
    let moved = 0;
    let last = null;
    return new Promise((resolve) => {
        const step = (now) => {
            if (last !== null) intervals.push(now - last);
            last = now;
            if (measureBlank && moved > 0) blank.push(measureBlank());
            if (moved >= frames) {
                setTimeout(() => {
                    observer.disconnect();
                    const work = workList ? workList.slice(0, frames) : [];
                    resolve({intervals, longTasks, blank, work, turns, scrollHeight: shell.scrollHeight});
                }, 300);
                return;
            }
            const max = shell.scrollHeight - shell.clientHeight;
            let next = shell.scrollTop + direction * px;
            if (next > max || next < 0) {
                direction = -direction;
                turns += 1;
                next = Math.min(max, Math.max(0, shell.scrollTop + direction * px));
            }
            shell.scrollTop = next;
            moved += 1;
            requestAnimationFrame(step);
        };
        requestAnimationFrame(step);
    });
}

/**
 * Whether a sweep result breaks a budget the options set, with the reason.
 *
 * @param {ReturnType<typeof summarize>} result
 * @param {{budgetP90Ms: number | null, budgetLongTaskMs: number | null, budgetWorkP90Ms?: number | null}} options
 * @returns {string | null}
 */
export function budgetBreach(result, options) {
    if (options.budgetP90Ms !== null && result.p90 > options.budgetP90Ms) {
        return `p90 ${result.p90} ms is over ${options.budgetP90Ms} ms`;
    }
    if (options.budgetLongTaskMs !== null && result.longTaskMs > options.budgetLongTaskMs) {
        return `long tasks ${result.longTaskMs} ms are over ${options.budgetLongTaskMs} ms`;
    }
    const workBudget = options.budgetWorkP90Ms ?? null;
    if (workBudget !== null) {
        if (result.workP90 === null || result.workP90 === undefined) return "no frame work was measured; pass --work-probe";
        if (result.workP90 > workBudget) return `frame work p90 ${result.workP90} ms is over ${workBudget} ms`;
    }
    return null;
}

/**
 * Whether the page threw while it was measured. A grid that throws partway through a frame
 * draws less and measures cheaper, so a run with page errors is no measurement.
 *
 * @param {string[]} pageErrors
 * @returns {string | null}
 */
export function pageErrorBreach(pageErrors) {
    return pageErrors.length > 0 ? `${pageErrors.length} page errors, the first: ${pageErrors[0]}` : null;
}

/**
 * One aligned line of the printed report.
 *
 * @param {{throttle: number, px: number}} sweep
 * @param {ReturnType<typeof summarize> & {requests: number}} result
 */
export function formatLine(sweep, result) {
    return [
        `x${sweep.throttle}`.padEnd(4),
        `${sweep.px}px/f`.padStart(8),
        `p50 ${result.p50}`.padEnd(10),
        `p90 ${result.p90}`.padEnd(10),
        `p99 ${result.p99}`.padEnd(10),
        `max ${result.max}`.padEnd(11),
        `>50 ${result.over50}`.padEnd(7),
        `fps ${result.fps}`.padEnd(9),
        `long ${result.longTaskMs}/${result.longTaskMax}`.padEnd(14),
        `blank ${result.blankPct ?? "-"}%`.padEnd(12),
        `req ${result.requests}`.padEnd(8),
        `work ${result.workP50 ?? "-"}/${result.workP90 ?? "-"}/${result.workMax ?? "-"}`,
    ].join(" ");
}

/**
 * Takes the machine-wide lock file, waiting while another live run holds it, so two runs
 * never measure at the same time. A lock whose process has gone is taken over. A lock with
 * no process in it yet is one another run is writing, and is waited on until it is
 * `LOCK_WRITE_GRACE_MS` old.
 *
 * @param {string} file
 * @param {{fs: typeof import("node:fs"), pid: number, isAlive: (pid: number) => boolean, wait: (ms: number) => Promise<void>, onWait?: (holder: number) => void, timeoutMs?: number, now?: () => number}} io
 * @returns {Promise<() => void>} a function that releases the lock
 */
export async function acquireLock(file, io) {
    const now = io.now ?? (() => Date.now());
    const deadline = now() + (io.timeoutMs ?? 3600000);
    let told = false;
    for (;;) {
        try {
            const fd = io.fs.openSync(file, "wx");
            io.fs.writeSync(fd, String(io.pid));
            io.fs.closeSync(fd);
            return () => {
                try {
                    if (io.fs.readFileSync(file, "utf8").trim() === String(io.pid)) io.fs.unlinkSync(file);
                } catch {
                    // Already gone.
                }
            };
        } catch (error) {
            if (/** @type {{code?: string}} */ (error).code !== "EEXIST") throw error;
        }
        let text = "";
        let age = 0;
        try {
            text = io.fs.readFileSync(file, "utf8").trim();
            age = now() - io.fs.statSync(file).mtimeMs;
        } catch {
            continue;
        }
        const holder = Number(text);
        const written = text !== "" && Number.isInteger(holder) && holder > 0;
        if (written ? !io.isAlive(holder) : age >= LOCK_WRITE_GRACE_MS) {
            try {
                // Another waiter may have taken the stale lock over since it was read, and
                // its lock is not this one to remove.
                if (io.fs.readFileSync(file, "utf8").trim() === text) io.fs.unlinkSync(file);
            } catch {
                // Another run took it over first.
            }
            continue;
        }
        if (now() > deadline) throw new Error(`Another scroll benchmark, process ${written ? holder : "unknown"}, still holds ${file}`);
        if (!told) {
            io.onWait?.(written ? holder : 0);
            told = true;
        }
        await io.wait(2000);
    }
}
