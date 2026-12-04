import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {createComboBox, getCombobox} from "app/combobox";
import {installTaskKeys, TASK_KEYS} from "./support/task-keys-fixture.js";
import {pickTask, scheduleDialogHtml} from "./support/task-picker-fixture.js";

afterEach(() => {
    ["schedule-preset-combo", "schedule-unit-combo"].forEach((id) => getCombobox(id)?.destroy());
    document.body.innerHTML = "";
});

/** Renders the dialog with its preset field, starts the page and returns the module. */
async function mountDialog(presetOptions = [{value: "0", label: "Task Defaults"}]) {
    document.body.innerHTML = scheduleDialogHtml(presetOptions);
    createComboBox({container: document.getElementById("schedule-preset-combo"), options: presetOptions, selectedValue: "", registryId: "schedule-preset-combo"});
    createComboBox({container: document.getElementById("schedule-unit-combo"), options: [{value: "days", label: "days"}], selectedValue: "days", registryId: "schedule-unit-combo"});
    const schedules = await import("app/settings-schedules");
    schedules.initSchedulesPage();
    return schedules;
}

/** @param {string} id */
const el = (id) => /** @type {HTMLElement} */ (document.getElementById(id));
/** @param {string} selector */
const click = (selector) => /** @type {HTMLElement} */ (document.querySelector(selector)).click();
const shown = (...ids) => ids.map((id) => !el(id).hidden);
const header = () => [el("schedule-modal-title").textContent, el("schedule-modal-subtitle").hidden ? "" : el("schedule-modal-subtitle").textContent];
const markIcon = () => el("schedule-modal-mark").querySelector("i")?.className;
const taskKey = () => /** @type {HTMLInputElement} */ (el("schedule-task-key")).value;
const name = () => /** @type {HTMLInputElement} */ (el("schedule-name"));

/**
 * A schedule row of the list, as `schedule-list.php` writes its data.
 * @param {Record<string, string>} data
 */
function scheduleRow(data) {
    const row = document.createElement("tr");
    Object.entries(data).forEach(([key, value]) => {
        row.dataset[key] = value;
    });
    return row;
}

describe("Add Schedule on the task picker", () => {
    beforeEach(() => installTaskKeys());

    it("opens on the task types with the form, Save and Back hidden", async () => {
        const schedules = await mountDialog();
        schedules.openScheduleModal(null);

        expect(el("schedule-kind-picker").hidden).toBe(false);
        expect(shown("schedule-form", "save-schedule-btn", "schedule-back", "schedule-change-task")).toEqual([false, false, false, false]);
        expect(header()).toEqual(["Add Schedule", ""]);
        expect(markIcon()).toBe("fa-solid fa-clock");
    });

    it("names the type and its count on its tasks, with its icon and Back", async () => {
        const schedules = await mountDialog();
        schedules.openScheduleModal(null);
        click('.kind-card[data-kind="system"]');

        expect(header()).toEqual(["Add Schedule", "System · 2 tasks"]);
        expect(markIcon()).toBe("fa-solid fa-server");
        expect(shown("schedule-back", "schedule-form")).toEqual([true, false]);
    });

    it("opens the form on the chosen task, named after it and selected", async () => {
        const schedules = await mountDialog();
        schedules.openScheduleModal(null);
        pickTask("schedule-kind-picker", "scan");

        expect(taskKey()).toBe("scan");
        expect(name().value).toBe("Scan & Update");
        expect(document.activeElement).toBe(name());
        expect([name().selectionStart, name().selectionEnd]).toEqual([0, "Scan & Update".length]);
        expect(header()).toEqual(["Add Schedule", "Scan & Update · System"]);
        expect(markIcon()).toBe("fa-solid fa-bolt");
        expect(shown("schedule-form", "save-schedule-btn", "schedule-back", "schedule-change-task")).toEqual([true, true, true, false]);
    });

    it("goes Back to the task, and a new choice renames only a name it wrote", async () => {
        const schedules = await mountDialog();
        schedules.openScheduleModal(null);
        pickTask("schedule-kind-picker", "convert");

        click("#schedule-back");
        expect(el("schedule-form").hidden).toBe(true);
        expect(document.activeElement).toBe(document.querySelector('[data-kind-picker-page="convert"] [data-service="convert"]'));

        click('[data-kind-picker-page="convert"] [data-service="remux"]');
        expect(name().value).toBe("Remux");

        name().value = "Weekly remux";
        click("#schedule-back");
        click('[data-kind-picker-page="convert"] [data-service="convert"]');
        expect([taskKey(), name().value]).toEqual(["convert", "Weekly remux"]);
    });

    it("skips the tasks page for a type of one task, and Back returns to the types", async () => {
        const schedules = await mountDialog();
        schedules.openScheduleModal(null);
        click('.kind-card[data-kind="edit"]');

        expect(taskKey()).toBe(TASK_KEYS.editTracks);
        click("#schedule-back");
        expect(document.activeElement).toBe(document.querySelector('.kind-card[data-kind="edit"]'));
        expect(shown("schedule-back")).toEqual([false]);
    });

    it("opens a user schedule's edit on its form with Change Task", async () => {
        const schedules = await mountDialog();
        schedules.openScheduleModal(scheduleRow({schedId: "4", schedName: "Nightly", schedTaskKey: "scan", schedIsSystem: "0"}));

        expect(el("schedule-kind-picker").hidden).toBe(true);
        expect(header()).toEqual(["Edit Schedule", "Scan & Update · System"]);
        expect(shown("schedule-form", "schedule-back", "schedule-change-task")).toEqual([true, false, true]);
        expect(taskKey()).toBe("scan");
    });

    it("keeps the task when Back leaves the types Change Task opened", async () => {
        const schedules = await mountDialog();
        schedules.openScheduleModal(scheduleRow({schedId: "4", schedName: "Nightly", schedTaskKey: "scan", schedIsSystem: "0"}));
        click("#schedule-change-task");

        expect(header()).toEqual(["Edit Schedule", "Choose the new task. Back keeps Scan & Update."]);
        expect(shown("schedule-back", "schedule-form")).toEqual([true, false]);

        click("#schedule-back");
        expect(el("schedule-kind-picker").hidden).toBe(true);
        expect([taskKey(), header()[1]]).toEqual(["scan", "Scan & Update · System"]);
        expect(shown("schedule-change-task")).toEqual([true]);
    });

    it("changes an edit's task and keeps its name", async () => {
        const schedules = await mountDialog();
        schedules.openScheduleModal(scheduleRow({schedId: "4", schedName: "Nightly", schedTaskKey: "scan", schedIsSystem: "0"}));
        click("#schedule-change-task");
        pickTask("schedule-kind-picker", "remux");

        expect([taskKey(), name().value]).toEqual(["remux", "Nightly"]);
        expect(header()).toEqual(["Edit Schedule", "Remux · Convert"]);
    });

    it("names a task the picker no longer offers from its row, in the header and in Back", async () => {
        const schedules = await mountDialog();
        schedules.openScheduleModal(scheduleRow({schedId: "5", schedName: "Weekly retime", schedTaskKey: "retime", schedTaskLabel: "Retime Subtitle Files", schedIsSystem: "0"}));

        expect(header()).toEqual(["Edit Schedule", "Retime Subtitle Files"]);

        click("#schedule-change-task");
        expect(header()).toEqual(["Edit Schedule", "Choose the new task. Back keeps Retime Subtitle Files."]);

        click("#schedule-back");
        expect([taskKey(), header()[1]]).toEqual(["retime", "Retime Subtitle Files"]);
    });

    it("offers no Change Task on a system schedule, whose task is locked", async () => {
        const schedules = await mountDialog();
        schedules.openScheduleModal(scheduleRow({schedId: "1", schedName: "Back Up Database", schedTaskKey: "backup", schedIsSystem: "1"}));

        expect(header()).toEqual(["Edit System Schedule", "Back Up Database · System"]);
        expect(shown("schedule-back", "schedule-change-task")).toEqual([false, false]);
    });

    it("keeps the Edit Tracks precedence list synchronized after multi-select changes", async () => {
        const presetOptions = [
            {value: "0", label: "None"},
            {value: "61", label: "English Subtitles Default", taskKey: TASK_KEYS.editTracks},
            {value: "60", label: "Forced subtitles default", taskKey: TASK_KEYS.editTracks},
            {value: "7", label: "Another task preset", taskKey: "4c0462e8"},
        ];
        const schedules = await mountDialog(presetOptions);
        schedules.openScheduleModal(null);
        pickTask("schedule-kind-picker", TASK_KEYS.editTracks);
        getCombobox("schedule-preset-combo").setValue(["61", "60"]);

        expect(Array.from(document.querySelectorAll("#schedule-preset-order [data-preset-id]")).map((item) => item.dataset.presetId))
            .toEqual(["61", "60"]);
    });
});

describe("schedule row menus", () => {
    /** The rows as schedule-list.php renders them, each kebab named in its own configuration. */
    const rows = (first) => {
        const combo = (ariaLabel) => JSON.stringify({ariaLabel, icon: "fa-solid fa-ellipsis-vertical", options: [{value: "edit", label: "Edit"}]});
        return `<table><tbody>
                <tr id="sched-row-1" class="sched-row" data-sched-id="1" data-sched-name="${first}">
                    <td class="data-table__actions"><div id="sched-dropdown-1" class="sched-actions-combo" data-sched-combo='${combo("Actions for " + first)}'></div></td>
                </tr>
                <tr id="sched-row-2" class="sched-row" data-sched-id="2" data-sched-name="">
                    <td class="data-table__actions"><div id="sched-dropdown-2" class="sched-actions-combo" data-sched-combo='${combo("Actions")}'></div></td>
                </tr>
            </tbody></table>`;
    };
    const mountList = (first) => {
        document.body.innerHTML = `
            <button id="add-schedule-btn"></button>
            <div id="schedules-list" data-live-morph>${rows(first)}</div>
            <div id="schedule-modal"><button id="close-schedule-modal"></button><button id="cancel-schedule-modal"></button></div>`;
    };
    const nameOf = (id) => document.querySelector(`#${id} .combobox-input`)?.getAttribute("aria-label");

    it("names each icon-only menu after the schedule it acts on", async () => {
        mountList("Nightly backup");

        const {initSchedulesPage} = await import("app/settings-schedules");
        initSchedulesPage();

        expect(nameOf("sched-dropdown-1")).toBe("Actions for Nightly backup");
        expect(nameOf("sched-dropdown-2")).toBe("Actions");

        ["sched-dropdown-1", "sched-dropdown-2"].forEach((id) => getCombobox(id)?.destroy());
    });

    it("names a renamed schedule's menu after its new name once a refresh patches the list", async () => {
        mountList("Nightly backup");
        const {initSchedulesPage} = await import("app/settings-schedules");
        const {patchLiveRegion} = await import("app/live-morph");
        initSchedulesPage();
        const list = /** @type {HTMLElement} */ (document.getElementById("schedules-list"));
        const kept = document.querySelector("#sched-dropdown-2");

        patchLiveRegion(list, rows("Morning backup"));
        list.dispatchEvent(new CustomEvent("htmx:afterSwap", {bubbles: true, detail: {target: list}}));

        expect(nameOf("sched-dropdown-1")).toBe("Actions for Morning backup");
        expect(document.querySelector("#sched-dropdown-2")).toBe(kept);
        expect(nameOf("sched-dropdown-2")).toBe("Actions");

        ["sched-dropdown-1", "sched-dropdown-2"].forEach((id) => getCombobox(id)?.destroy());
    });
});


describe("automatic schedule cadence", () => {
    it("locks the derived interval and preserves a fixed edit when modes change", async () => {
        document.body.innerHTML = `<input id="schedule-interval-value" value="4" data-minimum-interval-minutes="15">
            <input id="schedule-anchor-time" value="04:15"><div id="schedule-unit-combo"></div>
            <p id="schedule-automatic-derivation"></p>`;
        createComboBox({container: document.getElementById("schedule-unit-combo"), options: [{value: "hours", label: "hours"}, {value: "days", label: "days"}], selectedValue: "hours", registryId: "schedule-unit-combo"});
        const {syncIntervalMode} = await import("app/settings-schedules");
        syncIntervalMode("fixed");
        document.getElementById("schedule-interval-value").value = "4";
        getCombobox("schedule-unit-combo").setValue("hours", true);
        syncIntervalMode("automatic");
        expect(document.getElementById("schedule-interval-value").disabled).toBe(true);
        expect(getCombobox("schedule-unit-combo").getValue()).toBe("days");
        expect(document.getElementById("schedule-anchor-time").disabled).toBe(false);
        expect(document.getElementById("schedule-anchor-time").value).toBe("04:15");
        expect(document.getElementById("schedule-automatic-derivation").hidden).toBe(false);
        syncIntervalMode("fixed");
        expect(document.getElementById("schedule-interval-value").value).toBe("4");
        expect(document.getElementById("schedule-interval-value").disabled).toBe(false);
        expect(getCombobox("schedule-unit-combo").getValue()).toBe("hours");
    });
});
