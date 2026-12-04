import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {copyTaskPresetJson, openTaskPresetDialog} from "app/task-preset-dialog";
import {copyText} from "app/clipboard";
import {requestJson} from "app/json-request";
import {openTrackPresetDialog} from "app/track-preset-builder";
import {confirmDialog} from "app/confirm";
import {installTaskKeys, TASK_KEYS} from "./support/task-keys-fixture.js";
import {resetEscapeLayersForTests} from "app/escape-layers";
import {toast} from "app/toast";
import {installActionDelegation} from "app/actions";

installActionDelegation();

vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/track-preset-builder", () => ({openTrackPresetDialog: vi.fn()}));
vi.mock("app/confirm", () => ({confirmDialog: vi.fn()}));
vi.mock("app/toast", () => ({toast: {error: vi.fn(), success: vi.fn()}}));
vi.mock("app/clipboard", () => ({copyText: vi.fn()}));

const def = {key: "convert", label: "Convert", category: "convert", icon: "fa-file-video", default_options: {quality: 18}, options_schema: [
    {key: "quality", type: "number", label: "Quality"},
    {key: "dry_run", type: "checkbox", group: "master", section: "mode", label: "Preview changes"},
]};
const catalog = () => ({ok: true, data: {ok: true, data: [def]}});
const name = () => document.querySelector("[data-preset-name]");
const save = () => document.querySelector("[data-preset-save]");
const description = () => document.querySelector("[data-preset-description]");
async function mounted() {
    await vi.waitFor(() => expect(name()).not.toBeNull());
}
function typeName(value) {
    name().value = value;
    name().dispatchEvent(new Event("input", {bubbles: true}));
}
async function cancel() {
    document.querySelector("[data-preset-cancel]")?.click();
    await vi.waitFor(() => expect(name()).toBeNull());
}

beforeEach(() => {
    vi.clearAllMocks();
    confirmDialog.mockResolvedValue(true);
    requestJson.mockResolvedValue(catalog());
});
afterEach(async () => {
    if (name()) {
        await cancel();
    }
    document.body.innerHTML = "";
    resetEscapeLayersForTests();
});

describe("task preset dialog", () => {
    it("creates a preset without opening Run Task and returns its id", async () => {
        const opener = document.createElement("button");
        document.body.appendChild(opener);
        opener.focus();
        const result = openTaskPresetDialog("convert");
        await mounted();
        expect(requestJson).toHaveBeenCalledWith("/ui/media/task-definitions");
        expect(save().disabled).toBe(true);
        expect(document.querySelector("[data-task-preset-dialog]").textContent).toContain("Files are chosen when the task runs.");
        typeName("Nightly");
        document.querySelector('[data-run-mode-value="dry"]').click();
        requestJson.mockResolvedValue({ok: true, data: {ok: true, data: {preset_id: 42}}});
        save().click();
        expect(save().getAttribute("aria-busy")).toBe("true");
        expect(document.querySelector("[data-task-preset-dialog] .modal-body").inert).toBe(true);
        await expect(result).resolves.toBe(42);
        expect(requestJson).toHaveBeenLastCalledWith("/ui/tasks/presets/create", {json: {
            task_key: "convert", preset_name: "Nightly", description: "", options: {quality: 18, dry_run: true}, _csrf: "test-csrf",
        }});
        expect(document.activeElement).toBe(opener);
    });

    it("saves an existing preset's name and options together", async () => {
        requestJson.mockResolvedValueOnce(catalog()).mockResolvedValueOnce({ok: true, data: {data: {presets: [
            {id: 9, task_key: "convert", preset_name: "Old", description: "For films.", options: {quality: 22}},
        ]}}});
        const result = openTaskPresetDialog("convert", 9);
        await mounted();
        expect(name().value).toBe("Old");
        expect(description().value).toBe("For films.");
        expect(document.querySelector('[data-option-key="quality"]').value).toBe("22");
        typeName("Renamed");
        description().value = " For films and shows. ";
        description().dispatchEvent(new Event("input", {bubbles: true}));
        requestJson.mockResolvedValue({ok: true, data: {ok: true, data: {preset_id: 9}}});
        save().click();
        await expect(result).resolves.toBe(9);
        expect(requestJson.mock.calls.at(-1)).toEqual(["/ui/tasks/presets/save", {json: {
            task_key: "convert", preset_name: "Renamed", description: "For films and shows.", preset_id: 9,
            options: {quality: 22, dry_run: false}, _csrf: "test-csrf",
        }}]);
    });

    it("opens a built-in read-only, and Duplicate opens the copy for editing", async () => {
        const builtIn = {id: 4, task_key: "convert", preset_name: "Standard", description: "Repairs only.", is_built_in: true, options: {quality: 20}};
        const copy = {id: 12, task_key: "convert", preset_name: "Standard (Copy)", description: "Repairs only.", options: {quality: 20}};
        requestJson.mockResolvedValueOnce(catalog()).mockResolvedValueOnce({ok: true, data: {data: {presets: [builtIn]}}});
        const result = openTaskPresetDialog("convert", 4);
        await mounted();
        expect(document.querySelector(".modal-title").textContent).toBe("Built-in Preset");
        expect(name().readOnly).toBe(true);
        expect(description().readOnly).toBe(true);
        const panels = [...document.querySelectorAll("[data-option-panel]")];
        expect(panels.length > 0 && panels.every((panel) => panel.inert)).toBe(true);
        expect(document.querySelector("[data-preset-cancel]").textContent).toBe("Close");
        expect(save().textContent).toBe("Duplicate");
        expect(save().disabled).toBe(false);
        expect([...document.querySelectorAll("[data-run-mode-value]")].map((button) => button.disabled)).toEqual([true, true]);

        requestJson
            .mockResolvedValueOnce({ok: true, data: {ok: true, data: {preset_id: 12, preset_name: "Standard (Copy)"}}})
            .mockResolvedValueOnce(catalog())
            .mockResolvedValueOnce({ok: true, data: {data: {presets: [builtIn, copy]}}});
        save().click();
        await vi.waitFor(() => expect(name()?.value).toBe("Standard (Copy)"));
        expect(requestJson).toHaveBeenCalledWith("/ui/tasks/presets/duplicate", {json: {preset_id: 4, _csrf: "test-csrf"}});
        expect(name().readOnly).toBe(false);
        expect(save().textContent).toBe("Save");

        await cancel();
        await expect(result).resolves.toBe(12);
    });

    it("names a missing option on Save in place of holding the button, and shows the task's notices", async () => {
        requestJson.mockResolvedValue({ok: true, data: {ok: true, data: [{
            ...def, requires_one_of: ["quality"], notice: {type: "info", message: "Every file keeps audio."},
            default_options: {quality: null},
        }]}});
        const result = openTaskPresetDialog("convert");
        await mounted();
        expect([...document.querySelectorAll("[data-task-preset-dialog] .callout")].map((el) => el.textContent)).toEqual([
            "This task changes nothing until one of its options is set.", "Every file keeps audio.",
        ]);
        typeName("Nightly");
        expect(save().disabled).toBe(false);
        requestJson.mockClear();
        save().click();
        expect(requestJson).not.toHaveBeenCalled();
        expect(document.querySelector("[data-preset-status]").textContent).toBe("Set Quality first.");
        const quality = document.querySelector('[data-option-key="quality"]');
        expect(document.activeElement).toBe(quality);
        quality.value = "20";
        quality.dispatchEvent(new Event("input", {bubbles: true}));
        expect(document.querySelector("[data-preset-status]").textContent).toBe("");
        await cancel();
        await expect(result).resolves.toBeUndefined();
    });

    it("keeps a refused name and all edits available for correction", async () => {
        const result = openTaskPresetDialog("convert");
        await mounted();
        typeName("Taken");
        requestJson.mockResolvedValue({ok: false, message: "That name is taken."});
        save().click();
        await vi.waitFor(() => expect(document.querySelector("[data-preset-status]").textContent).toBe("That name is taken."));
        expect(name().value).toBe("Taken");
        expect(save().disabled).toBe(false);
        await cancel();
        await expect(result).resolves.toBeUndefined();
    });

    it("keeps the dialog open when discard is refused", async () => {
        const result = openTaskPresetDialog("convert");
        await mounted();
        typeName("Changed");
        confirmDialog.mockResolvedValueOnce(false);
        document.querySelector(".modal-close").click();
        await vi.waitFor(() => expect(confirmDialog).toHaveBeenCalledOnce());
        expect(confirmDialog.mock.calls[0][0].message).toBe("Closing discards your unsaved preset changes.");
        expect(name().value).toBe("Changed");
        await cancel();
        await expect(result).resolves.toBeUndefined();
    });

    it("dismisses only its layer on Escape before competing document handlers", async () => {
        const result = openTaskPresetDialog("convert");
        await mounted();
        const capture = vi.fn();
        const bubble = vi.fn();
        document.addEventListener("keydown", capture, true);
        document.addEventListener("keydown", bubble);
        name().dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}));
        await expect(result).resolves.toBeUndefined();
        expect(capture).not.toHaveBeenCalled();
        expect(bubble).not.toHaveBeenCalled();
        document.removeEventListener("keydown", capture, true);
        document.removeEventListener("keydown", bubble);
    });

    it("refuses an unknown task, a failed catalog and a preset owned by another task", async () => {
        await expect(openTaskPresetDialog("missing")).resolves.toBeUndefined();
        requestJson.mockResolvedValueOnce({ok: false, message: "Offline"});
        await expect(openTaskPresetDialog("convert")).resolves.toBeUndefined();
        expect(toast.error).toHaveBeenLastCalledWith("Offline");
        requestJson.mockResolvedValueOnce(catalog()).mockResolvedValueOnce({ok: true, data: {data: {presets: [
            {id: 9, task_key: "other", preset_name: "Wrong"},
        ]}}});
        await expect(openTaskPresetDialog("convert", 9)).resolves.toBeUndefined();
        expect(toast.error).toHaveBeenLastCalledWith("This preset is unavailable for the task.");
        expect(name()).toBeNull();
    });

    it("hands Edit Tracks to its recipe editor and returns its result", async () => {
        installTaskKeys();
        openTrackPresetDialog.mockResolvedValue(7);
        await expect(openTaskPresetDialog(TASK_KEYS.editTracks, 7)).resolves.toBe(7);
        expect(openTrackPresetDialog).toHaveBeenCalledWith(7, {});
        expect(requestJson).not.toHaveBeenCalled();
    });

    it("passes Back on to the recipe editor of Edit Tracks", async () => {
        installTaskKeys();
        const onBack = vi.fn();
        openTrackPresetDialog.mockResolvedValue(undefined);
        await openTaskPresetDialog(TASK_KEYS.editTracks, null, {onBack});
        expect(openTrackPresetDialog).toHaveBeenCalledWith(0, {onBack});
    });

    it("names its task and type under the title, with the task's icon", async () => {
        const result = openTaskPresetDialog("convert");
        await mounted();
        const header = document.querySelector("[data-task-preset-dialog] .modal-header");
        expect(header.querySelector(".modal-title").textContent).toBe("New Preset");
        expect(header.querySelector(".modal-header__subtitle").textContent).toBe("Convert \u00B7 Convert");
        expect(header.querySelector(".kind-picker-logo i").className).toBe("fa-solid fa-file-video");
        await cancel();
        await expect(result).resolves.toBeUndefined();
    });

    it("offers Back only when its opener asks, and Back closes before handing back", async () => {
        let result = openTaskPresetDialog("convert");
        await mounted();
        expect(document.querySelector("[data-preset-back]")).toBeNull();
        await cancel();
        await result;

        const onBack = vi.fn();
        result = openTaskPresetDialog("convert", null, {onBack});
        await mounted();
        typeName("Unsaved");
        document.querySelector("[data-preset-back]").click();
        await expect(result).resolves.toBeUndefined();
        expect(confirmDialog).toHaveBeenCalledOnce();
        expect(confirmDialog.mock.calls[0][0].message).toBe("Going back discards your unsaved preset changes.");
        expect(onBack).toHaveBeenCalledOnce();
    });

    it("stays open and does not go Back when the discard is refused", async () => {
        const onBack = vi.fn();
        const result = openTaskPresetDialog("convert", null, {onBack});
        await mounted();
        typeName("Unsaved");
        confirmDialog.mockResolvedValueOnce(false);
        document.querySelector("[data-preset-back]").click();
        await vi.waitFor(() => expect(confirmDialog).toHaveBeenCalledOnce());
        expect(name()).not.toBeNull();
        expect(onBack).not.toHaveBeenCalled();
        await cancel();
        await expect(result).resolves.toBeUndefined();
    });

    it("offers Copy JSON for a saved preset and copies the export", async () => {
        requestJson.mockResolvedValueOnce(catalog()).mockResolvedValueOnce({ok: true, data: {data: {presets: [
            {id: 9, task_key: "convert", preset_name: "Old", description: "", options: {quality: 22}},
        ]}}});
        openTaskPresetDialog("convert", 9);
        await mounted();
        const exported = '{"format":"task-preset","version":1}';
        requestJson.mockResolvedValue({ok: true, data: {ok: true, data: {json: exported}}});
        copyText.mockResolvedValue(true);

        document.querySelector('[data-action="task-preset.copy-json"]').click();

        await vi.waitFor(() => expect(toast.success).toHaveBeenCalledWith("Preset JSON copied to the clipboard."));
        expect(requestJson).toHaveBeenLastCalledWith("/ui/tasks/presets/export?preset_id=9");
        expect(copyText).toHaveBeenCalledWith(exported);
    });

    it("offers no Copy JSON for a preset not yet saved", async () => {
        openTaskPresetDialog("convert");
        await mounted();

        expect(document.querySelector('[data-action="task-preset.copy-json"]')).toBeNull();
    });

    it("reports a failed export and a refused clipboard as errors", async () => {
        requestJson.mockResolvedValue({ok: false, message: "Preset not found."});
        await expect(copyTaskPresetJson(5)).resolves.toBe(false);
        expect(toast.error).toHaveBeenLastCalledWith("Preset not found.");
        expect(copyText).not.toHaveBeenCalled();

        requestJson.mockResolvedValue({ok: true, data: {ok: true, data: {json: "{}"}}});
        copyText.mockResolvedValue(false);
        await expect(copyTaskPresetJson(5)).resolves.toBe(false);
        expect(toast.error).toHaveBeenLastCalledWith("Could not copy the preset JSON to the clipboard.");
        expect(toast.success).not.toHaveBeenCalled();
    });
});
