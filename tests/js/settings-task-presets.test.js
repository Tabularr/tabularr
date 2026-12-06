import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {installActionDelegation} from "app/actions";
import {confirmAsk} from "app/confirm";
import {requestJson} from "app/json-request";
import {copyTaskPresetJson, openTaskPresetDialog} from "app/task-preset-dialog";
import {toast} from "app/toast";
import {installTaskKeys, TASK_KEYS} from "./support/task-keys-fixture.js";
import {taskPickerHtml} from "./support/task-picker-fixture.js";

vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/confirm", () => ({confirmAsk: vi.fn()}));
vi.mock("app/task-preset-dialog", () => ({openTaskPresetDialog: vi.fn(), copyTaskPresetJson: vi.fn()}));
vi.mock("app/toast", () => ({toast: {success: vi.fn(), error: vi.fn()}}));

const page = await import("app/settings-task-presets");
installActionDelegation();

function row(id, name, taskKey) {
    const tr = document.createElement("tr");
    tr.className = "task-presets-row";
    Object.assign(tr.dataset, {presetId: String(id), presetName: name, taskKey});
    return tr;
}

let triggered = [];

beforeEach(() => {
    vi.clearAllMocks();
    installTaskKeys();
    triggered = [];
    window.htmx = {trigger: (element, name) => triggered.push([element.id, name])};
    document.body.innerHTML = '<div id="task-presets-list"></div>';
    confirmAsk.mockResolvedValue({confirmed: true, inputValue: ""});
});

afterEach(() => {
    document.body.innerHTML = "";
    delete window.htmx;
});

describe("task preset row actions", () => {
    it("edits through the shared preset dialog and refreshes the list after a save", async () => {
        openTaskPresetDialog.mockResolvedValue(4);

        await page.handlePresetAction(row(4, "Nightly", "convert"), "edit");

        expect(openTaskPresetDialog).toHaveBeenCalledWith("convert", 4);
        expect(toast.success).toHaveBeenCalledWith("Preset saved.");
        expect(triggered).toEqual([["task-presets-list", "task-presets-refresh"]]);
    });

    it("leaves the list alone when the editor is dismissed", async () => {
        openTaskPresetDialog.mockResolvedValue(undefined);

        await page.handlePresetAction(row(4, "Nightly", "convert"), "edit");

        expect(triggered).toEqual([]);
    });

    it("renames from a field that opens on the current name and reports a refusal in the dialog", async () => {
        const renamed = page.renamePreset(4, "Nightly");
        const options = confirmAsk.mock.calls[0][0];
        expect(options.input).toEqual({label: "Preset Name", value: "Nightly"});
        expect(options.okLabel).toBe("Rename");

        requestJson.mockResolvedValue({ok: false, message: 'A preset named "Taken" already exists for Convert.'});
        await expect(options.task.submit("r", {inputValue: " Taken "})).resolves.toEqual({ok: false, error: 'A preset named "Taken" already exists for Convert.'});
        expect(requestJson).toHaveBeenLastCalledWith("/ui/tasks/presets/rename", {json: {preset_id: 4, preset_name: "Taken"}});
        await expect(options.task.submit("r", {inputValue: "  "})).resolves.toEqual({ok: false, error: "A preset needs a name."});
        await expect(renamed).resolves.toBe(true);
    });

    it("copies a preset and offers the copy's name for a rename at once", async () => {
        requestJson.mockResolvedValue({ok: true, data: {ok: true, data: {preset_id: 12, preset_name: "Nightly (Copy)"}}});

        await page.duplicatePreset(4, "convert");

        expect(requestJson).toHaveBeenCalledWith("/ui/tasks/presets/duplicate", {json: {preset_id: 4}});
        expect(confirmAsk.mock.calls[0][0].input.value).toBe("Nightly (Copy)");
        requestJson.mockResolvedValue({ok: true});
        await confirmAsk.mock.calls[0][0].task.submit("r", {inputValue: "Weekly"});
        expect(requestJson).toHaveBeenLastCalledWith("/ui/tasks/presets/rename", {json: {preset_id: 12, preset_name: "Weekly"}});
        expect(triggered).toHaveLength(2);
    });

    it("copies an Edit Tracks preset through its recipe builder's route", async () => {
        requestJson.mockResolvedValue({ok: true, data: {ok: true, data: {preset_id: 13, preset_name: "Tracks (Copy)"}}});
        confirmAsk.mockResolvedValue({confirmed: false, inputValue: ""});

        await page.duplicatePreset(5, TASK_KEYS.editTracks);

        expect(requestJson).toHaveBeenCalledWith("/partials/ctx-dialog/edit-tracks/presets/5/duplicate", {json: {}});
        expect(triggered).toHaveLength(1);
    });

    it("shows a failed copy as an error and asks for no name", async () => {
        requestJson.mockResolvedValue({ok: false, message: "Preset not found."});

        await page.duplicatePreset(4, "convert");

        expect(toast.error).toHaveBeenCalledWith("Preset not found.");
        expect(confirmAsk).not.toHaveBeenCalled();
    });

    it("copies a preset's JSON from its kebab and leaves the list alone", async () => {
        await page.handlePresetAction(row(4, "Nightly", "convert"), "copy-json");

        expect(copyTaskPresetJson).toHaveBeenCalledWith(4);
        expect(triggered).toEqual([]);
    });

    it("deletes after a confirmation and keeps the refusal that names every user", async () => {
        const refusal = '"Nightly" is used by the schedule "Weekly sweep" and the trigger "Sonarr imports". Choose another preset in them first.';
        const deleted = page.deletePreset(4, "Nightly");
        const options = confirmAsk.mock.calls[0][0];
        expect(options.okLabel).toBe("Delete");
        expect(options.message).toContain("“\u2068Nightly\u2069”");

        requestJson.mockResolvedValue({ok: false, message: refusal});
        await expect(options.task.submit("r", {})).resolves.toEqual({ok: false, error: refusal});
        expect(requestJson).toHaveBeenCalledWith("/ui/tasks/presets/delete", {json: {preset_id: 4}});
        await expect(deleted).resolves.toBe(true);
    });
});

describe("new preset dialog", () => {
    function mountNewDialog() {
        document.body.insertAdjacentHTML("beforeend", `
            <div id="task-preset-new-modal" hidden>
                <div id="task-preset-new-mark"><span class="modal-title-icon"><i class="fa-solid fa-bookmark"></i></span></div>
                <h2 id="task-preset-new-modal-title">New Preset</h2>
                <p id="task-preset-new-subtitle" hidden></p>
                ${taskPickerHtml("task-preset-new-picker", "New Preset")}
                <button id="task-preset-new-back" type="button" data-action="task-presets.back-new" hidden></button>
            </div>`);
        page.initTaskPresetsPage();
    }

    /** @param {string} id */
    const el = (id) => /** @type {HTMLElement} */ (document.getElementById(id));
    /** @param {string} selector */
    const click = (selector) => /** @type {HTMLElement} */ (document.querySelector(selector)).click();
    const subtitle = () => (el("task-preset-new-subtitle").hidden ? "" : el("task-preset-new-subtitle").textContent);
    const markIcon = () => el("task-preset-new-mark").querySelector("i")?.className;

    it("opens on the task types with the search focused and no Back", () => {
        mountNewDialog();
        page.openNewPresetModal();

        expect(el("task-preset-new-modal").hidden).toBe(false);
        expect(el("task-preset-new-picker").hidden).toBe(false);
        expect(document.activeElement).toBe(document.querySelector("#task-preset-new-picker [data-kind-picker-search]"));
        expect([el("task-preset-new-back").hidden, subtitle(), markIcon()]).toEqual([true, "", "fa-solid fa-bookmark"]);
    });

    it("names a type and its count on its tasks, and Back returns to the types", () => {
        mountNewDialog();
        page.openNewPresetModal();
        click('.kind-card[data-kind="convert"]');

        expect([el("task-preset-new-back").hidden, subtitle(), markIcon()]).toEqual([false, "Convert · 2 tasks", "fa-solid fa-rotate"]);

        click("#task-preset-new-back");
        expect([el("task-preset-new-back").hidden, subtitle(), markIcon()]).toEqual([true, "", "fa-solid fa-bookmark"]);
        expect(document.activeElement).toBe(document.querySelector('.kind-card[data-kind="convert"]'));
    });

    it("closes on a task and opens its editor, refreshing the list after a save", async () => {
        mountNewDialog();
        page.openNewPresetModal();
        openTaskPresetDialog.mockResolvedValue(30);
        click('.kind-card[data-kind="convert"]');
        click('[data-kind-picker-page="convert"] [data-service="remux"]');

        expect(el("task-preset-new-modal").hidden).toBe(true);
        expect(openTaskPresetDialog).toHaveBeenCalledWith("remux", null, {onBack: expect.any(Function)});
        await vi.waitFor(() => expect(triggered).toEqual([["task-presets-list", "task-presets-refresh"]]));
        expect(toast.success).toHaveBeenCalledWith("Preset saved.");
    });

    it("reopens on the task's type with the task focused when the editor goes Back", async () => {
        mountNewDialog();
        page.openNewPresetModal();
        openTaskPresetDialog.mockImplementation(async (_taskKey, _presetId, options) => {
            options.onBack();
            return undefined;
        });
        click('.kind-card[data-kind="convert"]');
        click('[data-kind-picker-page="convert"] [data-service="remux"]');

        await vi.waitFor(() => expect(el("task-preset-new-modal").hidden).toBe(false));
        expect(document.activeElement).toBe(document.querySelector('[data-kind-picker-page="convert"] [data-service="remux"]'));
        expect(subtitle()).toBe("Convert · 2 tasks");
        expect(triggered).toEqual([]);
    });

    it("opens the editor at once for a type of one task", () => {
        mountNewDialog();
        page.openNewPresetModal();
        openTaskPresetDialog.mockResolvedValue(undefined);
        click('.kind-card[data-kind="edit"]');

        expect(openTaskPresetDialog).toHaveBeenCalledWith(TASK_KEYS.editTracks, null, {onBack: expect.any(Function)});
    });
});

describe("import preset dialog", () => {
    function mountImportDialog() {
        document.body.insertAdjacentHTML("beforeend", `
            <div id="task-preset-import-modal" hidden>
                <textarea id="task-preset-import-json"></textarea>
                <div id="task-preset-import-preview"></div>
                <span id="task-preset-import-message"></span>
                <button id="task-preset-import-save" type="button" data-action="task-presets.import-save" disabled>Import</button>
            </div>`);
        page.initTaskPresetsPage();
    }

    /** @param {string} id */
    const el = (id) => /** @type {any} */ (document.getElementById(id));

    /** Swaps a preview in as htmx does, then settles it. @param {string} html */
    function preview(html) {
        el("task-preset-import-preview").innerHTML = html;
        el("task-preset-import-preview").dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
    }

    /** @param {string} text */
    function paste(text) {
        el("task-preset-import-json").value = text;
        el("task-preset-import-json").dispatchEvent(new Event("input", {bubbles: true}));
    }

    it("opens empty with Import off and the text focused", () => {
        mountImportDialog();
        el("task-preset-import-json").value = "left over";
        el("task-preset-import-preview").innerHTML = '<div data-import-ready="1"></div>';
        document.body.insertAdjacentHTML("beforeend", '<button id="opener" data-action="task-presets.import"></button>');

        el("opener").click();

        expect(el("task-preset-import-modal").hidden).toBe(false);
        expect(el("task-preset-import-json").value).toBe("");
        expect(el("task-preset-import-preview").innerHTML).toBe("");
        expect(el("task-preset-import-save").disabled).toBe(true);
        expect(document.activeElement).toBe(el("task-preset-import-json"));
    });

    it("enables Import only while the preview on screen can be saved", () => {
        mountImportDialog();
        page.openImportModal();

        paste("{}");
        preview('<div data-import-ready="1"></div>');
        expect(el("task-preset-import-save").disabled).toBe(false);

        paste("{} ");
        expect(el("task-preset-import-save").disabled).toBe(true);

        preview('<div class="callout" data-import-ready="0"></div>');
        expect(el("task-preset-import-save").disabled).toBe(true);
    });

    it("saves the text, closes, names the preset and refreshes the list", async () => {
        mountImportDialog();
        page.openImportModal();
        paste('{"format":"task-preset"}');
        preview('<div data-import-ready="1"></div>');
        requestJson.mockResolvedValue({ok: true, data: {ok: true, data: {preset_id: 41, preset_name: "Standard Fix (2)", problems: []}}});

        await page.importPreset();

        expect(requestJson).toHaveBeenCalledWith("/settings/task-presets/import", {json: {preset_json: '{"format":"task-preset"}'}});
        expect(el("task-preset-import-modal").hidden).toBe(true);
        expect(toast.success).toHaveBeenCalledWith("Imported the preset as “\u2068Standard Fix (2)\u2069”.");
        expect(triggered).toEqual([["task-presets-list", "task-presets-refresh"]]);
    });

    it("keeps the dialog open with the refusal when the import fails", async () => {
        mountImportDialog();
        page.openImportModal();
        paste("{}");
        preview('<div data-import-ready="1"></div>');
        requestJson.mockResolvedValue({ok: false, message: "This app has no task with the key deadbeef."});

        await page.importPreset();

        expect(el("task-preset-import-modal").hidden).toBe(false);
        expect(el("task-preset-import-message").textContent).toBe("This app has no task with the key deadbeef.");
        expect(el("task-preset-import-save").disabled).toBe(false);
        expect(triggered).toEqual([]);
    });

    it("saves nothing while Import is off", async () => {
        mountImportDialog();
        page.openImportModal();

        await page.importPreset();

        expect(requestJson).not.toHaveBeenCalled();
    });
});
