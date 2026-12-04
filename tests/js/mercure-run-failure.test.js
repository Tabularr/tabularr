/**
 * Which task events ask the top bar's health badge to fetch itself again.
 *
 * Mirrors: web/assets/js/app/mercure.js
 */

import {describe, expect, it} from "vitest";
import {runEndedWithFailures} from "app/mercure";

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
