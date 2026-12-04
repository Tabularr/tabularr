/**
 * The schedule list's refresh and its row actions run one at a time, with the shipped htmx.
 *
 * Every answer waits until the test releases it, so the server's answers can arrive in the
 * worst order: a refresh read before a toggle answers after it.
 *
 * Mirrors: web/assets/js/app/settings-schedules.js
 */

import {afterAll, beforeAll, describe, expect, it} from "vitest";
import {getCombobox} from "app/combobox";
import {installRealHtmx, sent, unanswered} from "./support/real-htmx.js";

/** The list's rows as schedule-list.php writes them, with the one schedule on or off. */
function rows(enabled) {
    const combo = JSON.stringify({ariaLabel: "Actions for Nightly backup", options: [{value: "toggle", label: enabled ? "Disable" : "Enable"}]});
    return `<table><tbody><tr id="sched-row-1" class="sched-row" data-sched-id="1" data-sched-name="Nightly backup" data-sched-enabled="${enabled ? "1" : "0"}">
        <td class="sched-state">${enabled ? "On" : "Off"}</td>
        <td><div id="sched-dropdown-1" class="sched-actions-combo" data-sched-combo='${combo}'></div></td>
    </tr></tbody></table>`;
}

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));
const state = () => document.querySelector("#schedules-list .sched-state")?.textContent;

describe("the schedule list's refresh and row actions", () => {
    beforeAll(() => installRealHtmx());

    afterAll(() => {
        getCombobox("sched-dropdown-1")?.destroy();
        delete window.htmx;
        document.body.innerHTML = "";
    });

    it("shows a toggle's answer after a refresh read before it, however the answers arrive", async () => {
        // The attributes schedules.php gives the list; SchedulesListSyncTest pins them there.
        document.body.innerHTML = `<button id="add-schedule-btn"></button>
            <div id="schedules-list" class="settings-schedules-list" data-schedule-list="user" data-live-morph
                 hx-get="/settings/schedules/list" hx-trigger="schedule-list-refresh" hx-swap="innerHTML"
                 hx-sync="this:queue all">${rows(true)}</div>
            <div id="schedule-modal"><button id="close-schedule-modal"></button><button id="cancel-schedule-modal"></button></div>`;
        const list = /** @type {HTMLElement} */ (document.getElementById("schedules-list"));
        window.htmx.process(document.body);
        const {initSchedulesPage} = await import("app/settings-schedules");
        initSchedulesPage();

        window.htmx.trigger(list, "schedule-list-refresh");
        await settle();
        getCombobox("sched-dropdown-1")?.setValue("toggle");
        await settle();

        // The server turned the schedule off. Its answer to the toggle comes first if the
        // toggle went out, and the refresh, read before the toggle, comes last.
        unanswered("POST").forEach((request) => request.answer(rows(false)));
        await settle();
        unanswered("GET").forEach((request) => request.answer(rows(true)));
        await settle();
        unanswered("POST").forEach((request) => request.answer(rows(false)));
        await settle();

        expect(sent.map((request) => `${request.method} ${request.url}`)).toEqual([
            "GET /settings/schedules/list",
            "POST /settings/schedules/toggle",
        ]);
        expect(state()).toBe("Off");
    });
});
