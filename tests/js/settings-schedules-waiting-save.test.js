/**
 * What the Schedules page does while a request waits behind another in the list's queue, with
 * the shipped htmx: a save pressed twice is sent once, a save whose dialog was closed before
 * it went out is not sent, and refreshes asked for while one waits become that one.
 *
 * Mirrors: web/assets/js/app/settings-schedules.js
 */

import {afterAll, beforeEach, describe, expect, it, vi} from "vitest";
import {installRealHtmx, sent, unanswered} from "./support/real-htmx.js";

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));
const sentNames = () => sent.map((request) => `${request.method} ${request.url}`);
const byId = (id) => /** @type {HTMLElement} */ (document.getElementById(id));

/** Answers every request that waits, round after round, until none is sent any more. */
async function answerAll() {
    for (let round = 0; round < 8; round++) {
        await settle();
        [...unanswered("GET"), ...unanswered("POST")].forEach((request) => request.answer("<p>rows</p>"));
    }
}

/** @type {typeof import("app/settings-schedules")} */
let page;

// The page is set up once, here rather than in a beforeAll, because loading htmx and the page's
// modules cold took longer than a hook's time limit while two whole suites ran at once. The file
// never loads its modules again, so it waits for them here, where loading has no time limit.
installRealHtmx();
// The attributes schedules.php and schedule-modal.php write; SchedulesListSyncTest pins them.
document.body.innerHTML = `<button id="add-schedule-btn"></button>
    <div id="schedules-list" class="settings-schedules-list" data-schedule-list="user" data-live-morph
         hx-get="/settings/schedules/list" hx-trigger="schedule-list-refresh" hx-swap="innerHTML"
         hx-sync="this:queue all"><p>rows</p></div>
    <div id="schedule-modal" hidden><div class="modal-content">
        <button id="close-schedule-modal"></button><button id="cancel-schedule-modal" type="button"></button>
        <span id="schedule-modal-title"></span><span id="schedule-modal-message"></span>
        <form id="schedule-form" hx-post="/settings/schedules/save" hx-target="#schedules-list" hx-swap="innerHTML"
              hx-sync="#schedules-list:queue all">
            <input type="hidden" id="schedule-edit-id" name="id" value="0">
            <input type="hidden" id="schedule-task-key" name="task_key" value="">
            <input type="text" id="schedule-name" name="schedule_name">
            <input type="text" id="schedule-target-paths" name="target_paths">
            <input type="number" id="schedule-interval-value" name="interval_value">
            <input type="time" id="schedule-anchor-time" name="anchor_time">
            <input type="checkbox" id="schedule-enabled"><input type="hidden" id="schedule-enabled-hidden" name="enabled">
            <button id="save-schedule-btn" type="submit">Save</button>
        </form>
    </div></div>`;
window.htmx.process(document.body);
page = await import("app/settings-schedules");
page.initSchedulesPage();

describe("the Schedules page while a request waits in the list's queue", () => {
    beforeEach(async () => {
        await answerAll();
        sent.length = 0;
        byId("cancel-schedule-modal").click();
    });

    afterAll(() => {
        delete window.htmx;
        document.body.innerHTML = "";
    });

    it("sends a save once when Save is pressed again while the save waits behind a refresh", async () => {
        page.openScheduleModal(null);
        /** @type {HTMLInputElement} */ (byId("schedule-name")).value = "Nightly";
        window.htmx.trigger(byId("schedules-list"), "schedule-list-refresh");
        await settle();

        byId("save-schedule-btn").click();
        byId("save-schedule-btn").click();
        await answerAll();

        expect(sentNames()).toEqual(["GET /settings/schedules/list", "POST /settings/schedules/save"]);
    });

    it("takes the next save once the one before it was answered", async () => {
        page.openScheduleModal(null);
        byId("save-schedule-btn").click();
        await answerAll();
        page.openScheduleModal(null);
        byId("save-schedule-btn").click();
        await answerAll();

        expect(sentNames()).toEqual(["POST /settings/schedules/save", "POST /settings/schedules/save"]);
    });

    it("does not send a save whose dialog was closed while the save waited", async () => {
        page.openScheduleModal(null);
        window.htmx.trigger(byId("schedules-list"), "schedule-list-refresh");
        await settle();

        byId("save-schedule-btn").click();
        byId("cancel-schedule-modal").click();
        await answerAll();

        expect(sentNames()).toEqual(["GET /settings/schedules/list"]);
    });

    it("does not send a save into a dialog opened again while the save waited, and takes that dialog's own save", async () => {
        page.openScheduleModal(null);
        window.htmx.trigger(byId("schedules-list"), "schedule-list-refresh");
        await settle();

        byId("save-schedule-btn").click();
        byId("cancel-schedule-modal").click();
        page.openScheduleModal(null);
        await answerAll();

        expect(sentNames()).toEqual(["GET /settings/schedules/list"]);
        expect(byId("schedule-modal").hidden).toBe(false);

        byId("save-schedule-btn").click();
        await answerAll();
        expect(sentNames()).toEqual(["GET /settings/schedules/list", "POST /settings/schedules/save"]);
    });

    it("sends the save of a dialog opened again, and not the save that waited when the first dialog closed", async () => {
        page.openScheduleModal(null);
        /** @type {HTMLInputElement} */ (byId("schedule-name")).value = "First";
        window.htmx.trigger(byId("schedules-list"), "schedule-list-refresh");
        await settle();

        byId("save-schedule-btn").click();
        byId("cancel-schedule-modal").click();
        page.openScheduleModal(null);
        /** @type {HTMLInputElement} */ (byId("schedule-name")).value = "Second";
        byId("save-schedule-btn").click();
        await answerAll();

        expect(sentNames()).toEqual(["GET /settings/schedules/list", "POST /settings/schedules/save"]);
        expect(sent[1].body).toContain("schedule_name=Second");
    });

    it("reads the list once more, not once for each job, when many jobs change while a refresh is on its way", async () => {
        for (let job = 1; job <= 10; job++) {
            window.dispatchEvent(new CustomEvent("task-progress-event", {detail: {task_job_id: job, status: "running"}}));
        }
        await answerAll();

        expect(sentNames()).toEqual(["GET /settings/schedules/list", "GET /settings/schedules/list"]);
    });

    it("asks again when a refresh it asked for never left the queue", async () => {
        const list = byId("schedules-list");
        window.htmx.trigger(list, "schedule-list-refresh");
        await settle();
        window.dispatchEvent(new CustomEvent("task-progress-event", {detail: {task_job_id: 31, status: "running"}}));
        // HTMX forgets the queue when the list is read again with other attributes.
        list.setAttribute("data-read-again", "1");
        window.htmx.process(list);
        await answerAll();
        expect(sentNames()).toEqual(["GET /settings/schedules/list"]);

        const now = Date.now();
        vi.spyOn(Date, "now").mockReturnValue(now + 10001);
        window.dispatchEvent(new CustomEvent("task-progress-event", {detail: {task_job_id: 31, status: "completed"}}));
        vi.restoreAllMocks();
        await answerAll();

        expect(sentNames()).toEqual(["GET /settings/schedules/list", "GET /settings/schedules/list"]);
    });

    it("reads the list again for a job that changes after the waiting refresh went out", async () => {
        window.dispatchEvent(new CustomEvent("task-progress-event", {detail: {task_job_id: 21, status: "running"}}));
        await answerAll();
        window.dispatchEvent(new CustomEvent("task-progress-event", {detail: {task_job_id: 21, status: "completed"}}));
        await answerAll();

        expect(sentNames()).toEqual(["GET /settings/schedules/list", "GET /settings/schedules/list"]);
    });
});
