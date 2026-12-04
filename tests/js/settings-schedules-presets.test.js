import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {createComboBox, getCombobox} from "app/combobox";
import {requestJson} from "app/json-request";
import {openTaskPresetDialog} from "app/task-preset-dialog";
import {installTaskKeys, TASK_KEYS} from "./support/task-keys-fixture.js";
import {pickTask, scheduleDialogHtml} from "./support/task-picker-fixture.js";

vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/task-preset-dialog", () => ({openTaskPresetDialog: vi.fn()}));
vi.mock("app/toast", () => ({toast: {success: vi.fn(), error: vi.fn()}}));

// The module reads #schedule-modal once, when it loads.
document.body.innerHTML = '<div id="schedule-modal"></div>';
const schedules = await import("app/settings-schedules");

const presetOptions = [
    {value: "0", label: "Task defaults"},
    {value: "61", label: "English Subtitles Default (Edit Tracks)", taskKey: TASK_KEYS.editTracks},
    {value: "7", label: "Old name (Convert)", taskKey: "convert"},
];
function mountDialog() {
    document.body.innerHTML = scheduleDialogHtml(presetOptions);
    createComboBox({container: document.getElementById("schedule-preset-combo"), options: presetOptions, selectedValue: "", registryId: "schedule-preset-combo"});
    schedules.initSchedulesPage();
    schedules.openScheduleModal(null);
}

/** @param {string} taskKey */
const choose = (taskKey) => pickTask("schedule-kind-picker", taskKey);
const button = (id) => /** @type {HTMLButtonElement} */ (document.getElementById(id));
const presetValue = () => getCombobox("schedule-preset-combo").getValue();
const publishedLabels = () => JSON.parse(document.getElementById("schedule-preset-combo").getAttribute("data-combo")).options.map((option) => option.label);

beforeEach(() => {
    vi.clearAllMocks();
    installTaskKeys();
});

afterEach(() => {
    getCombobox("schedule-preset-combo")?.destroy();
    document.body.innerHTML = "";
});

describe("schedule dialog preset buttons", () => {
    it("offers New with a task and Edit with exactly one preset", () => {
        mountDialog();
        expect([button("schedule-preset-new").disabled, button("schedule-preset-edit").disabled]).toEqual([true, true]);

        choose("convert");
        expect([button("schedule-preset-new").disabled, button("schedule-preset-edit").disabled]).toEqual([false, true]);

        getCombobox("schedule-preset-combo").setValue("7");
        expect(button("schedule-preset-edit").disabled).toBe(false);

        getCombobox("schedule-preset-combo").setValue("0");
        expect(button("schedule-preset-edit").disabled).toBe(true);
    });

    it("selects a new preset under the name the server saved, without a reload", async () => {
        mountDialog();
        choose("convert");
        openTaskPresetDialog.mockResolvedValue(90);
        requestJson.mockResolvedValue({ok: true, data: {data: {presets: [{id: 90, task_key: "convert", preset_name: "Nightly"}]}}});

        await schedules.newSchedulePreset();

        expect(openTaskPresetDialog).toHaveBeenCalledWith("convert");
        expect(requestJson).toHaveBeenCalledWith("/ui/tasks/presets?task_key=convert");
        expect(presetValue()).toBe("90");
        expect(publishedLabels()).toContain("Nightly (Convert)");
        expect(button("schedule-preset-edit").disabled).toBe(false);
        expect(document.getElementById("schedule-preset-order").hidden).toBe(true);
    });

    it("adds a new Edit Tracks preset after the ones already in order", async () => {
        mountDialog();
        choose(TASK_KEYS.editTracks);
        getCombobox("schedule-preset-combo").setValue(["61"]);
        openTaskPresetDialog.mockResolvedValue(91);
        requestJson.mockResolvedValue({ok: true, data: {data: {presets: [{id: 91, task_key: TASK_KEYS.editTracks, preset_name: "Forced last"}]}}});

        await schedules.newSchedulePreset();

        expect(presetValue()).toEqual(["61", "91"]);
        expect(document.getElementById("schedule-preset-order").hidden).toBe(false);
        expect(Array.from(document.querySelectorAll("#schedule-preset-order [data-preset-id]")).map((item) => item.dataset.presetId)).toEqual(["61", "91"]);
    });

    it("keeps an edited preset selected under its new name", async () => {
        mountDialog();
        choose("convert");
        getCombobox("schedule-preset-combo").setValue("7");
        openTaskPresetDialog.mockResolvedValue(7);
        requestJson.mockResolvedValue({ok: true, data: {data: {presets: [{id: 7, task_key: "convert", preset_name: "New name"}]}}});

        await schedules.editSchedulePreset();

        expect(openTaskPresetDialog).toHaveBeenCalledWith("convert", "7");
        expect(presetValue()).toBe("7");
        expect(publishedLabels()).toContain("New name (Convert)");
        expect(publishedLabels()).not.toContain("Old name (Convert)");
    });

    it("leaves the field alone when the editor is dismissed", async () => {
        mountDialog();
        choose("convert");
        getCombobox("schedule-preset-combo").setValue("7");
        openTaskPresetDialog.mockResolvedValue(undefined);

        await schedules.editSchedulePreset();

        expect(requestJson).not.toHaveBeenCalled();
        expect(presetValue()).toBe("7");
    });
});
