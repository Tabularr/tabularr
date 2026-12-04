import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import {describe, expect, it} from "vitest";
import {
    DEFAULT_SPEEDS,
    acquireLock,
    LOCK_WRITE_GRACE_MS,
    pageErrorBreach,
    budgetBreach,
    parseArgs,
    quantile,
    summarize,
} from "../../tools/scroll-bench-core.mjs";

describe("parseArgs", () => {
    it("requires a url and keeps the defaults", () => {
        expect(parseArgs([])).toEqual({error: "--url is required"});
        const options = parseArgs(["--url=http://127.0.0.1:8321/"]);
        expect(options.url).toBe("http://127.0.0.1:8321");
        expect(options.throttles).toEqual([1, 4]);
        expect(options.speeds).toEqual(DEFAULT_SPEEDS);
        expect(options.viewport).toEqual({width: 1920, height: 1080});
        expect(options.pointer).toBe(true);
        expect(options.blankProbe).toBe("shell.gridUnfilled");
        expect(options.workProbe).toBe("none");
        expect(options.lock).toBe(true);
    });

    it("reads every option", () => {
        const options = parseArgs([
            "--url=http://x", "--query=?view=folder&sort=filename", "--throttles=1,4,6", "--speeds=200,800",
            "--frames=30", "--repeats=3", "--viewport=1536x710", "--dpr=1.25", "--no-pointer",
            "--label=master", "--out=runs/a.jsonl", "--budget-p90-ms=17", "--budget-long-task-ms=0",
            "--blank-probe=window.grid.unfilled()", "--work-probe=shell.gridFrameWork",
            "--budget-work-p90-ms=4", "--no-lock",
        ]);
        expect(options).toMatchObject({
            query: "view=folder&sort=filename", throttles: [1, 4, 6], speeds: [[200, 30], [800, 30]],
            repeats: 3, viewport: {width: 1536, height: 710}, dpr: 1.25, pointer: false,
            label: "master", out: "runs/a.jsonl", budgetP90Ms: 17, budgetLongTaskMs: 0,
            blankProbe: "window.grid.unfilled()", workProbe: "shell.gridFrameWork",
            budgetWorkP90Ms: 4, lock: false,
        });
    });

    it("applies --frames to the default speeds", () => {
        expect(parseArgs(["--url=http://x", "--frames=10"]).speeds).toEqual([[100, 10], [400, 10], [1500, 10]]);
    });

    it("names the argument it refuses", () => {
        expect(parseArgs(["--url=http://x", "--throttles=0"]).error).toContain("--throttles");
        expect(parseArgs(["--url=http://x", "--viewport=big"]).error).toContain("--viewport");
        expect(parseArgs(["--url=http://x", "--frames=1"]).error).toContain("--frames");
        expect(parseArgs(["--url=http://x", "--budget-long-task-ms="]).error).toContain("--budget-long-task-ms");
        expect(parseArgs(["--url=http://x", "--blank-probe="]).error).toContain("--blank-probe");
        expect(parseArgs(["--url=http://x", "--work-probe="]).error).toContain("--work-probe");
        expect(parseArgs(["--url=http://x", "--budget-work-p90-ms=0"]).error).toContain("--budget-work-p90-ms");
        expect(parseArgs(["--url=http://x", "--shade=red"]).error).toBe("Unknown option: --shade");
        expect(parseArgs(["http://x"]).error).toBe("Unknown argument: http://x");
    });

    it("needs no url for help", () => {
        expect(parseArgs(["--help"]).help).toBe(true);
    });
});

describe("quantile", () => {
    it("takes the nearest rank below", () => {
        const sorted = Array.from({length: 10}, (_, i) => i + 1);
        expect(quantile(sorted, 0.5)).toBe(6);
        expect(quantile(sorted, 0.9)).toBe(10);
        expect(quantile(sorted, 0)).toBe(1);
        expect(quantile([], 0.5)).toBe(0);
    });
});

describe("summarize", () => {
    it("reports percentiles, slow frames, the frame rate and long tasks", () => {
        const intervals = [...Array(18).fill(16.7), 60, 120];
        const result = summarize(intervals, [60, 120]);
        expect(result).toMatchObject({
            frames: 20, p50: 16.7, p90: 60, p99: 120, max: 120, over50: 2, over100: 1,
            longTasks: 2, longTaskMs: 180, longTaskMax: 120,
        });
        expect(result.fps).toBeCloseTo(20000 / (18 * 16.7 + 180), 1);
    });

    it("reports zeros for an empty sweep", () => {
        expect(summarize([], [])).toMatchObject({frames: 0, p90: 0, max: 0, fps: 0, longTaskMs: 0, longTaskMax: 0, blankPct: null});
    });

    it("averages the unfilled share of the viewport", () => {
        expect(summarize([16.7, 16.7], [], [0, 0.4, 1, 0.2]).blankPct).toBe(40);
    });

    it("reports the frame work percentiles, or none without a probe", () => {
        const work = [1, 1, 1, 1, 2, 2, 2, 2, 3, 9];
        expect(summarize([16.7], [], [], work)).toMatchObject({workP50: 2, workP90: 9, workMax: 9});
        expect(summarize([16.7], [])).toMatchObject({workP50: null, workP90: null, workMax: null});
    });
});

describe("budgetBreach", () => {
    const result = summarize([16.7, 16.7, 16.7, 16.7, 16.7, 16.7, 16.7, 16.7, 16.7, 33.4], [55]);

    it("passes with no budget", () => {
        expect(budgetBreach(result, {budgetP90Ms: null, budgetLongTaskMs: null})).toBeNull();
    });

    it("names the frame budget a sweep breaks", () => {
        expect(budgetBreach(result, {budgetP90Ms: 17, budgetLongTaskMs: null})).toBe("p90 33.4 ms is over 17 ms");
    });

    it("names the long task budget a sweep breaks", () => {
        expect(budgetBreach(result, {budgetP90Ms: 40, budgetLongTaskMs: 0})).toBe("long tasks 55 ms are over 0 ms");
    });

    it("names the frame work budget a sweep breaks, and a missing probe", () => {
        const worked = summarize([16.7], [], [], [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]);
        expect(budgetBreach(worked, {budgetP90Ms: null, budgetLongTaskMs: null, budgetWorkP90Ms: 4})).toBe("frame work p90 10 ms is over 4 ms");
        expect(budgetBreach(worked, {budgetP90Ms: null, budgetLongTaskMs: null, budgetWorkP90Ms: 12})).toBeNull();
        expect(budgetBreach(result, {budgetP90Ms: null, budgetLongTaskMs: null, budgetWorkP90Ms: 4})).toContain("--work-probe");
    });
});

describe("acquireLock", () => {
    const io = (pid, alive) => ({fs, pid, isAlive: (holder) => alive.has(holder), wait: () => Promise.resolve()});

    it("takes a free lock and releases only its own", async () => {
        const file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), "bench-lock-")), "lock");
        const release = await acquireLock(file, io(11, new Set()));
        expect(fs.readFileSync(file, "utf8")).toBe("11");
        fs.writeFileSync(file, "12");
        release();
        expect(fs.existsSync(file)).toBe(true);
        fs.writeFileSync(file, "11");
        release();
        expect(fs.existsSync(file)).toBe(false);
    });

    it("takes over a lock whose process has gone", async () => {
        const file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), "bench-lock-")), "lock");
        fs.writeFileSync(file, "999999");
        await acquireLock(file, io(11, new Set()));
        expect(fs.readFileSync(file, "utf8")).toBe("11");
    });

    it("waits while a live process holds it, and gives up at the deadline", async () => {
        const file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), "bench-lock-")), "lock");
        fs.writeFileSync(file, "12");
        const waited = [];
        let waits = 0;
        const held = {
            ...io(11, new Set([12])), timeoutMs: -1,
            onWait: (holder) => waited.push(holder),
            wait: () => { waits += 1; return Promise.resolve(); },
        };
        await expect(acquireLock(file, held)).rejects.toThrow("process 12");
        expect(waits).toBe(0);
        const freed = {
            ...io(11, new Set([12])),
            onWait: (holder) => waited.push(holder),
            wait: () => { fs.unlinkSync(file); return Promise.resolve(); },
        };
        await acquireLock(file, freed);
        expect(waited).toEqual([12]);
        expect(fs.readFileSync(file, "utf8")).toBe("11");
    });

    it("waits on a lock another run has made but not written its process into yet", async () => {
        const file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), "bench-lock-")), "lock");
        fs.writeFileSync(file, "");
        let waits = 0;
        const fresh = {
            ...io(11, new Set()), timeoutMs: 60000,
            wait: () => {
                waits += 1;
                // The other run writes its process number, then finishes.
                fs.writeFileSync(file, "12");
                return Promise.resolve();
            },
        };
        const alive = new Set([12]);
        const release = await acquireLock(file, {...fresh, isAlive: (holder) => alive.delete(holder)});
        expect(waits).toBe(2);
        expect(fs.readFileSync(file, "utf8")).toBe("11");
        release();
    });

    it("takes over an empty lock once it is older than the grace", async () => {
        const file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), "bench-lock-")), "lock");
        fs.writeFileSync(file, "");
        const later = {...io(11, new Set()), now: () => Date.now() + LOCK_WRITE_GRACE_MS + 1000};
        await acquireLock(file, later);
        expect(fs.readFileSync(file, "utf8")).toBe("11");
    });
});

describe("pageErrorBreach", () => {
    it("fails a run whose page threw, naming the first error", () => {
        expect(pageErrorBreach([])).toBeNull();
        expect(pageErrorBreach(["TypeError: x", "TypeError: y"])).toBe("2 page errors, the first: TypeError: x");
    });
});
