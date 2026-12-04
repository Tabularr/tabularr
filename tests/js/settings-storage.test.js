import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {installTaskKeys, TASK_KEYS} from "./support/task-keys-fixture.js";

vi.mock("app/mercure-stream", () => ({isMercureLive: vi.fn(), onMercureOpen: vi.fn()}));

let storage;
let stream;
let refresh;
let windowListeners;
let bodyListeners;

function progress(payload) {
    window.dispatchEvent(new CustomEvent("task-progress-event", {detail: payload}));
}

function job(status = "running", taskKey = TASK_KEYS.measureFolderSizes) {
    return {ok: true, json: async () => ({data: {job: {taskKey, status}}})};
}

describe("directory measurement completion", () => {
    beforeEach(async () => {
        installTaskKeys();
        vi.useFakeTimers();
        vi.resetModules();
        document.body.innerHTML = '<section id="storage"><div id="status-measure-status"></div>'
            + '<button hx-post="/settings/task-config/measure-folder-sizes">Measure now</button></section>';
        refresh = vi.fn();
        document.body.addEventListener("storage-measured", refresh);
        windowListeners = vi.spyOn(window, "addEventListener");
        bodyListeners = vi.spyOn(document.body, "addEventListener");
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue(job()));
        storage = await import("app/settings-storage");
        stream = await import("app/mercure-stream");
        stream.isMercureLive.mockReturnValue(true);
        storage.initStorageMeasurement();
    });

    afterEach(() => {
        for (const [type, listener] of windowListeners.mock.calls) {
            window.removeEventListener(type, listener);
        }
        for (const [type, listener] of bodyListeners.mock.calls) {
            document.body.removeEventListener(type, listener);
        }
        document.body.removeEventListener("storage-measured", refresh);
        document.body.innerHTML = "";
        vi.clearAllTimers();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
        vi.clearAllMocks();
    });

    it("refreshes after completion and ignores running or unrelated tasks", () => {
        progress({task_key: TASK_KEYS.measureFolderSizes, task_job_id: 91, status: "running"});
        progress({task_key: "e40c0c9c", task_job_id: 92, status: "completed"});
        progress("invalid JSON");
        expect(refresh).not.toHaveBeenCalled();
        progress(JSON.stringify({task_key: TASK_KEYS.measureFolderSizes, task_job_id: 91, status: "completed"}));
        expect(refresh).toHaveBeenCalledTimes(1);
    });

    it("refreshes after file cleanup and deduplicates its terminal events", () => {
        const payload = {task_key: TASK_KEYS.fileCleanup, task_job_id: 91, status: "completed_with_errors"};
        progress(payload);
        progress(payload);
        expect(refresh).toHaveBeenCalledTimes(1);
    });

    it("keeps the button busy until the measurement finishes", async () => {
        storage.watchDirectoryMeasurement(91);
        await vi.advanceTimersByTimeAsync(0);
        const button = document.querySelector("button");
        expect(button.disabled).toBe(true);
        expect(document.getElementById("status-measure-status").textContent).toContain("Measuring directory sizes.");
        progress({task_key: TASK_KEYS.measureFolderSizes, task_job_id: 91, status: "completed"});
        expect(button.disabled).toBe(false);
        expect(document.getElementById("status-measure-status").textContent).toContain("Directory sizes updated.");
        expect(refresh).toHaveBeenCalledTimes(1);
    });

    it("handles a task that finishes before its launch response arrives", () => {
        progress({task_key: TASK_KEYS.measureFolderSizes, task_job_id: 91, status: "completed"});
        storage.watchDirectoryMeasurement(91);
        expect(document.querySelector("button").disabled).toBe(false);
        expect(refresh).toHaveBeenCalledTimes(1);
        expect(fetch).not.toHaveBeenCalled();
    });

    it("reconciles once on launch without polling while push is live", async () => {
        storage.watchDirectoryMeasurement(91);
        await vi.advanceTimersByTimeAsync(20000);
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it("refreshes through the fallback when push is unavailable and stops polling", async () => {
        stream.isMercureLive.mockReturnValue(false);
        storage.watchDirectoryMeasurement(91);
        await vi.advanceTimersByTimeAsync(0);
        fetch.mockResolvedValue(job("completed"));
        await vi.advanceTimersByTimeAsync(5000);
        expect(refresh).toHaveBeenCalledTimes(1);
        expect(document.querySelector("button").disabled).toBe(false);
        await vi.advanceTimersByTimeAsync(20000);
        expect(fetch).toHaveBeenCalledTimes(2);
    });

    it("reconciles after reconnecting so a lost terminal event does not leave stale sizes", async () => {
        storage.watchDirectoryMeasurement(91);
        await vi.advanceTimersByTimeAsync(0);
        fetch.mockResolvedValue(job("completed"));
        stream.onMercureOpen.mock.calls[0][0]();
        await vi.advanceTimersByTimeAsync(0);
        expect(refresh).toHaveBeenCalledTimes(1);
    });

    it.each(["failed", "canceled"])("reports %s without claiming sizes were updated", async (status) => {
        fetch.mockResolvedValue(job(status));
        storage.watchDirectoryMeasurement(91);
        await vi.advanceTimersByTimeAsync(0);
        expect(refresh).not.toHaveBeenCalled();
        expect(document.getElementById("status-measure-status").textContent).toContain("measurement failed");
        expect(document.querySelector("button").disabled).toBe(false);
    });

    it("reports a missing job and rearms the button", async () => {
        fetch.mockResolvedValue({ok: false, status: 404});
        storage.watchDirectoryMeasurement(91);
        await vi.advanceTimersByTimeAsync(0);
        expect(document.querySelector("button").disabled).toBe(false);
        expect(refresh).not.toHaveBeenCalled();
    });

    it("writes the same completion feedback on the trash page", async () => {
        document.getElementById("status-measure-status").id = "trash-measure-status";
        fetch.mockResolvedValue(job("completed"));
        storage.watchDirectoryMeasurement(91);
        await vi.advanceTimersByTimeAsync(0);
        expect(document.getElementById("trash-measure-status").textContent).toContain("Directory sizes updated.");
    });
});
