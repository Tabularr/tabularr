/**
 * A job a button on the Trash page queued: Restore File Version, Restore Backup Copy or Empty Trash,
 * and the purge a confirm dialog queues and follows.
 *
 * Mirrors: web/assets/js/app/restore-job.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/mercure-stream", () => ({isMercureLive: vi.fn(() => true), onMercureOpen: vi.fn()}));

import {requestJson} from "app/json-request";
import {isMercureLive} from "app/mercure-stream";
import {followJob, followJobProgress, followRestoreJob, queuedJobAnswer, resetRestoreJobsForTests, restoreJobId, whenFollowedJobEnds} from "app/restore-job";

/** @param {object} payload */
function taskEvent(payload) {
    window.dispatchEvent(new CustomEvent("task-progress-event", {detail: JSON.stringify(payload)}));
}

/** @param {string} status @param {string|null} errorMessage @param {string|null} latestLogLine */
function jobRead(status, errorMessage = null, latestLogLine = null) {
    return {ok: true, status: 200, data: {ok: true, data: {job: {id: 7, status, errorMessage, latestLogLine}}}};
}

describe("restore-job", () => {
    beforeEach(() => {
        vi.useFakeTimers();
        requestJson.mockResolvedValue(jobRead("running"));
    });

    afterEach(() => {
        resetRestoreJobsForTests();
        vi.useRealTimers();
        vi.clearAllMocks();
    });

    it("reads the job id from a restore answer", () => {
        const answer = (responseText) => ({detail: {xhr: {responseText}}});
        expect(restoreJobId(answer('{"ok":true,"data":{"job_id":7}}'))).toBe("7");
        expect(restoreJobId(answer('{"ok":true,"data":{}}'))).toBe("");
        expect(restoreJobId(answer("<html>Bad Gateway</html>"))).toBe("");
        expect(restoreJobId(undefined)).toBe("");
    });

    it("reports a completed job once, from its task event", async () => {
        const done = vi.fn();
        followRestoreJob("7", done);
        await vi.runOnlyPendingTimersAsync();

        taskEvent({task_job_id: 8, status: "completed"});
        taskEvent({task_job_id: 7, status: "running"});
        expect(done).not.toHaveBeenCalled();

        taskEvent({task_job_id: 7, status: "completed"});
        taskEvent({task_job_id: 7, status: "completed"});
        expect(done).toHaveBeenCalledExactlyOnceWith({success: true, message: "File restored."});
    });

    it("passes each progress line of a running job to the follower that asked for them, and none after it ends", async () => {
        const done = vi.fn();
        const progress = vi.fn();
        followJob("7", done, progress);
        await vi.runOnlyPendingTimersAsync();

        taskEvent({task_job_id: 7, status: "running", message: "Looking for new orders of 1 of 2 series…"});
        taskEvent({task_job_id: 8, status: "running", message: "Another job."});
        taskEvent({task_job_id: 7, status: "running", message: ""});
        expect(progress.mock.calls).toEqual([["Looking for new orders of 1 of 2 series…"]]);

        taskEvent({task_job_id: 7, status: "completed", message: "Done."});
        taskEvent({task_job_id: 7, status: "running", message: "Late."});
        expect(progress).toHaveBeenCalledTimes(1);
        expect(done).toHaveBeenCalledExactlyOnceWith({status: "completed", message: "Done."});
    });

    it("reports a failed job with the reason its event carries", () => {
        const done = vi.fn();
        followRestoreJob("7", done);

        taskEvent({job_id: "7", status: "failed", message: "The original file is no longer available."});

        expect(done).toHaveBeenCalledExactlyOnceWith({success: false, message: "The original file is no longer available."});
    });

    it("reads the job while the event stream is down", async () => {
        isMercureLive.mockReturnValueOnce(false);
        const done = vi.fn();
        followRestoreJob("7", done);
        await vi.waitFor(() => expect(requestJson).toHaveBeenCalledWith("/ui/tasks/7", {cache: "no-store"}));
        expect(done).not.toHaveBeenCalled();

        requestJson.mockResolvedValue(jobRead("failed", "Restore File Version cannot run: the library is read only."));
        await vi.advanceTimersByTimeAsync(5000);

        expect(done).toHaveBeenCalledExactlyOnceWith({success: false, message: "Restore File Version cannot run: the library is read only."});
    });

    it("hands any job's end to its follower with the status and closing sentence", () => {
        const done = vi.fn();
        followJob("7", done);

        taskEvent({task_job_id: 7, status: "completed_with_errors", message: "2 files stay in the trash, because E:/Films/.trash did not answer."});

        expect(done).toHaveBeenCalledExactlyOnceWith({status: "completed_with_errors", message: "2 files stay in the trash, because E:/Films/.trash did not answer."});
    });

    it("reads a finished job's closing sentence from its last log line while the stream is down", async () => {
        isMercureLive.mockReturnValueOnce(false);
        requestJson.mockResolvedValue(jobRead("completed", null, "Deleted 3 files from the trash."));
        const done = vi.fn();
        followJob("7", done);

        await vi.waitFor(() => expect(done).toHaveBeenCalledExactlyOnceWith({status: "completed", message: "Deleted 3 files from the trash."}));
    });

    it("ends a job the server no longer knows", async () => {
        requestJson.mockResolvedValue({ok: false, status: 404, data: null});
        const done = vi.fn();
        followJob("7", done);

        await vi.waitFor(() => expect(done).toHaveBeenCalledExactlyOnceWith({status: "failed", message: "The job is gone."}));
    });

    it("reads the queued job from a purge request's answer", () => {
        expect(queuedJobAnswer({ok: true, data: {job_id: 31}}, "lost")).toEqual({ok: true, jobId: "31"});
        expect(queuedJobAnswer({ok: true}, "lost")).toEqual({ok: true});
        expect(queuedJobAnswer({ok: false, error: "A removal of libraries is held."}, "lost")).toEqual({ok: false, error: "A removal of libraries is held."});
        expect(queuedJobAnswer(null, "lost")).toEqual({ok: false, error: "lost"});
    });

    it("waits for a job whose dialog closed before it ended, and says where it shows", async () => {
        const then = vi.fn();
        const closedEarly = vi.fn();

        whenFollowedJobEnds({jobId: "31", jobEnd: null}, then, closedEarly);
        expect(closedEarly).toHaveBeenCalledOnce();
        expect(then).not.toHaveBeenCalled();

        taskEvent({task_job_id: "31", status: "completed", message: "Purged."});
        await vi.waitFor(() => expect(then).toHaveBeenCalledOnce());
    });

    it("goes on at once when the dialog saw the job end or queued none", () => {
        const then = vi.fn();
        const closedEarly = vi.fn();

        whenFollowedJobEnds({jobId: "32", jobEnd: {status: "completed", message: ""}}, then, closedEarly);
        whenFollowedJobEnds({}, then, closedEarly);

        expect(then).toHaveBeenCalledTimes(2);
        expect(closedEarly).not.toHaveBeenCalled();
    });

    it("follows a running job's progress from its task events", () => {
        const onProgress = vi.fn();
        const stop = followJobProgress("41", onProgress);

        taskEvent({task_job_id: "41", status: "running", percent: 40, message: "Removed 800 of 2,000 files."});
        taskEvent({task_job_id: "42", status: "running", percent: 90, message: "Another job."});
        taskEvent({task_job_id: "41", status: "completed", percent: 100, message: "Purged."});
        stop();
        taskEvent({task_job_id: "41", status: "running", percent: 50, message: "After the stop."});

        expect(onProgress.mock.calls).toEqual([[{percent: 40, message: "Removed 800 of 2,000 files."}]]);
    });

    it("reads a running job's progress while the event stream is down", async () => {
        isMercureLive.mockReturnValueOnce(false);
        requestJson.mockResolvedValue({ok: true, status: 200, data: {ok: true, data: {job: {id: 41, status: "running", percent: 61, latestLogLine: "Removed 436,000 of 600,000 files."}}}});
        const onProgress = vi.fn();
        const stop = followJobProgress("41", onProgress);

        await vi.advanceTimersByTimeAsync(5000);
        stop();

        expect(requestJson).toHaveBeenCalledWith("/ui/tasks/41", {cache: "no-store"});
        expect(onProgress).toHaveBeenCalledWith({percent: 61, message: "Removed 436,000 of 600,000 files."});
    });
});
