/**
 * Which task events ask the top bar's health badge to fetch itself again, and which say a run ended.
 *
 * Mirrors: web/assets/js/app/mercure.js
 */

import {describe, expect, it} from "vitest";
import {runEnded, runEndedWithFailures} from "app/mercure";

describe("runEndedWithFailures()", () => {
    it("is true for a run that failed or finished with errors", () => {
        expect(runEndedWithFailures({task_job_id: 7, status: "failed"})).toBe(true);
        expect(runEndedWithFailures({task_job_id: 7, status: "COMPLETED_WITH_ERRORS"})).toBe(true);
    });

    it("is false for a file's failure inside a run, which the run's end follows", () => {
        expect(runEndedWithFailures({task_job_id: 7, media_file_id: 12, status: "failed"})).toBe(false);
    });

    it("is false for a run that is going or finished clean", () => {
        for (const status of ["queued", "running", "completed", "canceled", ""]) {
            expect(runEndedWithFailures({task_job_id: 7, status})).toBe(false);
        }
        expect(runEndedWithFailures(null)).toBe(false);
    });
});

describe("runEnded()", () => {
    it("is true for a run that ended however it ended, which a page waiting on a task draws itself again after", () => {
        for (const status of ["completed", "COMPLETED_WITH_ERRORS", "failed", "canceled"]) {
            expect(runEnded({task_job_id: 7, status})).toBe(true);
        }
    });

    it("is false for a run that is going, and for a file's end inside a run", () => {
        for (const status of ["queued", "starting", "running", ""]) {
            expect(runEnded({task_job_id: 7, status})).toBe(false);
        }
        expect(runEnded({task_job_id: 7, media_file_id: 12, status: "completed"})).toBe(false);
        expect(runEnded(null)).toBe(false);
    });
});
