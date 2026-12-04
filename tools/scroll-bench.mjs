/**
 * Measures how smoothly the /media table scrolls, by moving it a fixed distance every frame.
 *
 *     node tools/scroll-bench.mjs --url=http://127.0.0.1:8321 --query="view=folder" --throttles=1,4,6
 *
 * A fixed distance a frame is a fixed workload, so two runs compare where wheel-driven
 * scrolling does not. docs/TABLE_BENCHMARK.md, "Scroll benchmark", is the guide.
 */
import {execFileSync} from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import {fileURLToPath} from "node:url";
import {chromium} from "@playwright/test";
import {USAGE, acquireLock, budgetBreach, formatLine, pageErrorBreach, parseArgs, summarize, sweepInPage} from "./scroll-bench-core.mjs";

const LONG_LIVED = new Set(["eventsource", "websocket"]);

/**
 * A request open this long counts as long-lived. Playwright reports neither a response nor an
 * end for a shared worker's script, which would otherwise hold every idle wait until it times out.
 */
const STALE_REQUEST_MS = 20000;

/** The lock every run on this machine takes, so two never measure at once. */
const LOCK_FILE = path.join(os.tmpdir(), "tabularr-scroll-bench.lock");

/**
 * Resolves once no request has started or finished for `idleMs`, ignoring streams.
 *
 * @param {{open: Map<object, number>, lastActivity: number}} network
 * @param {number} idleMs
 * @param {number} timeoutMs
 */
async function networkIdle(network, idleMs, timeoutMs) {
    const deadline = Date.now() + timeoutMs;
    while (Date.now() < deadline) {
        const now = Date.now();
        const busy = [...network.open.values()].some((started) => now - started < STALE_REQUEST_MS);
        if (!busy && now - network.lastActivity >= idleMs) return true;
        await new Promise((resolve) => setTimeout(resolve, 100));
    }
    return false;
}

function gitRevision() {
    try {
        return execFileSync("git", ["rev-parse", "--short", "HEAD"], {encoding: "utf8", stdio: ["ignore", "pipe", "ignore"]}).trim();
    } catch {
        return null;
    }
}

/** @param {ReturnType<typeof parseArgs>} options */
async function run(options) {
    const network = {open: new Map(), lastActivity: Date.now(), requests: 0};
    const browser = await chromium.launch({
        headless: !options.headed,
        ...(options.executable ? {executablePath: options.executable} : {channel: "chromium"}),
    });
    const context = await browser.newContext({viewport: options.viewport, deviceScaleFactor: options.dpr});
    const page = await context.newPage();
    const pageErrors = [];
    page.on("pageerror", (error) => pageErrors.push(String(error)));
    page.on("request", (request) => {
        if (LONG_LIVED.has(request.resourceType())) return;
        network.open.set(request, Date.now());
        network.requests += 1;
        network.lastActivity = Date.now();
    });
    const settle = (request) => {
        if (LONG_LIVED.has(request.resourceType())) return;
        network.open.delete(request);
        network.lastActivity = Date.now();
    };
    page.on("requestfinished", settle);
    page.on("requestfailed", settle);
    const cdp = await context.newCDPSession(page);

    const url = `${options.url}/media${options.query ? "?" + options.query : ""}`;
    const started = Date.now();
    await page.goto(url, {waitUntil: "commit", timeout: options.readyTimeoutMs});
    if (/\/login\b/.test(new URL(page.url()).pathname)) {
        await browser.close();
        throw new Error(`${options.url} asks for a sign-in. Run against a server that admits this machine without one.`);
    }
    await page.waitForFunction((selector) => {
        const shell = document.querySelector(selector);
        return shell !== null && shell.scrollHeight > shell.clientHeight;
    }, options.selector, {timeout: options.readyTimeoutMs, polling: 100});
    const loadMs = Date.now() - started;
    await networkIdle(network, options.idleMs, options.readyTimeoutMs);
    const settledMs = Date.now() - started;

    const environment = await page.evaluate((selector) => {
        const shell = document.querySelector(selector);
        return {
            userAgent: navigator.userAgent,
            scrollHeight: shell.scrollHeight,
            clientHeight: shell.clientHeight,
            domNodes: document.getElementsByTagName("*").length,
            totalRows: document.querySelector("[data-total-rows]")?.getAttribute("data-total-rows") ?? null,
        };
    }, options.selector);

    if (options.pointer) {
        const box = await page.evaluate((selector) => {
            const rect = document.querySelector(selector).getBoundingClientRect();
            return {x: rect.left + rect.width * 0.45, y: rect.top + rect.height * 0.5};
        }, options.selector);
        await page.mouse.move(box.x, box.y);
    }

    const meta = {
        kind: "meta", label: options.label, date: new Date().toISOString(), revision: gitRevision(), url,
        viewport: options.viewport, dpr: options.dpr, pointer: options.pointer, blankProbe: options.blankProbe, workProbe: options.workProbe, executable: options.executable || null,
        loadMs, settledMs, ...environment,
    };
    console.log(`${url}\nloaded ${loadMs} ms, settled ${settledMs} ms, ${environment.totalRows ?? "?"} rows, ${environment.domNodes} elements, scroll height ${environment.scrollHeight} px`);

    const lines = [meta];
    const breaches = [];
    for (const throttle of options.throttles) {
        for (const [px, frames] of options.speeds) {
            const intervals = [];
            const longTasks = [];
            const blank = [];
            const work = [];
            let requests = 0;
            let turns = 0;
            for (let repeat = 0; repeat < options.repeats; repeat++) {
                await cdp.send("Emulation.setCPUThrottlingRate", {rate: 1});
                await page.evaluate((selector) => { document.querySelector(selector).scrollTop = 0; }, options.selector);
                await networkIdle(network, options.idleMs, 60000);
                await cdp.send("Emulation.setCPUThrottlingRate", {rate: throttle});
                const before = network.requests;
                const raw = await page.evaluate(sweepInPage, {selector: options.selector, px, frames, probe: options.blankProbe, workProbe: options.workProbe});
                if (raw.error) throw new Error(raw.error);
                requests += network.requests - before;
                turns += raw.turns;
                intervals.push(...raw.intervals);
                longTasks.push(...raw.longTasks);
                blank.push(...raw.blank);
                work.push(...raw.work);
            }
            await cdp.send("Emulation.setCPUThrottlingRate", {rate: 1});
            const result = {...summarize(intervals, longTasks, blank, work), requests, turns};
            const sweep = {throttle, px};
            console.log(formatLine(sweep, result));
            const breach = budgetBreach(result, options);
            if (breach) breaches.push(`x${throttle} ${px}px/f: ${breach}`);
            lines.push({kind: "sweep", label: options.label, ...sweep, framesAsked: frames, repeats: options.repeats, ...result});
        }
    }
    lines.push({kind: "end", label: options.label, pageErrors: pageErrors.length, firstPageError: pageErrors[0] ?? null});
    const errorBreach = pageErrorBreach(pageErrors);
    if (errorBreach) breaches.push(errorBreach);
    await browser.close();

    if (options.out) {
        fs.mkdirSync(path.dirname(path.resolve(options.out)), {recursive: true});
        fs.appendFileSync(options.out, lines.map((line) => JSON.stringify(line)).join("\n") + "\n");
    }
    for (const breach of breaches) console.log(`Over budget: ${breach}`);
    return breaches.length > 0 ? 1 : 0;
}

const isCli = process.argv[1] !== undefined
    && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url);
if (isCli) {
    const options = parseArgs(process.argv.slice(2));
    if ("error" in options) {
        console.error(`${options.error}\n\n${USAGE}`);
        process.exit(3);
    }
    if (options.help) {
        console.log(USAGE);
        process.exit(0);
    }
    const isAlive = (pid) => {
        try {
            process.kill(pid, 0);
            return true;
        } catch (error) {
            return error?.code === "EPERM";
        }
    };
    const locked = options.lock
        ? acquireLock(LOCK_FILE, {
            fs, pid: process.pid, isAlive,
            wait: (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
            onWait: (holder) => console.log(`Waiting for another scroll benchmark to finish, process ${holder || "starting"}.`),
        })
        : Promise.resolve(() => {});
    locked.then((release) => {
        process.on("exit", release);
        return run(options);
    }).then((code) => process.exit(code), (error) => {
        console.error(String(error?.stack ?? error));
        process.exit(3);
    });
}
