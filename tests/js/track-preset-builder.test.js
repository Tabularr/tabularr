/**
 * Mirrors: web/assets/js/app/track-preset-builder.js
 */
import {afterEach, describe, expect, it, vi} from "vitest";
import {installActionDelegation} from "app/actions";
import {getCombobox} from "app/combobox";
import {confirmDialog} from "app/confirm";
import {dropDrafts, holdDraft} from "app/track-editor-drafts";
import {toast} from "app/toast";
import {enterTrackTemplates} from "app/track-preset-templates";
import {handEditsByStreamOrder} from "app/track-editor-state";
import {
    INPUT_PAUSE_MS,
    applyTrackPresetToTracks,
    closeTrackPresetBuilder,
    heldTrackPresetBuilder,
    inlineBuilderIsDirty,
    openTrackPresetBuilder,
    openTrackPresetDialog,
    openUnsavedTrackPreset,
    reopenTrackPresetBuilder,
    syncBuilderMenuState,
} from "app/track-preset-builder";

vi.mock("app/track-preset-templates", async (original) => ({
    ...await original(),
    enterTrackTemplates: vi.fn(async () => {}),
}));

vi.mock("app/track-editor-state", async (original) => ({
    ...await original(),
    handEditsByStreamOrder: vi.fn(() => ({})),
}));

vi.mock("app/confirm", () => ({
    confirmAsk: vi.fn(async () => ({confirmed: true, inputValue: "Renamed preset"})),
    confirmDialog: vi.fn(async () => true),
}));

const originalFetch = globalThis.fetch;

function mountEditTracks() {
    document.body.insertAdjacentHTML("beforeend", `
        <div id="ctx-dialog-anchor">
            <div class="modal-backdrop">
                <div class="modal-content et-modal" id="edit-tracks-root">
                    <button id="et-preset-menu-toggle"></button>
                    <script type="application/json" data-et-files>${JSON.stringify([
                        {mediaFileId: "11", supported: true, tracks: []},
                        {mediaFileId: "12", supported: false, tracks: []},
                        {mediaFileId: "13", supported: true, tracks: []},
                    ])}</script>
                </div>
            </div>
            <div id="et-builder-view" hidden></div>
        </div>`);
}

/** Whether the builder stands in Edit Tracks' place, with Edit Tracks unseen and out of reach. */
function replacesEditTracks() {
    const backdrop = document.querySelector(".et-modal").closest(".modal-backdrop");
    const replaced = backdrop.classList.contains("is-replaced");
    expect(backdrop.hasAttribute("inert")).toBe(replaced);
    expect(backdrop.hidden).toBe(false);
    expect(document.getElementById("et-builder-view").hidden).toBe(!replaced);
    return replaced;
}

function builderHtml(id, extra = "") {
    return `<section id="track-preset-builder" data-preset-id="${id}">
        <div id="track-preset-selector" data-combo='${JSON.stringify({
            value: String(id),
            options: [{value: "0", label: "New Preset"}, {value: "7", label: "Older preset"}],
        })}'></div>
        <input id="track-preset-name" value="Zulu preset">
        <input id="track-preset-description" value="">
        <form id="track-preset-form">
            <input type="radio" name="audio[default][mode]" value="position" checked>
            <div class="token-field tpb-tokens" id="tpb-audio-keep-languages" data-tpb-tokens='${JSON.stringify({type: "language", kind: "audio", name: "audio[keep][languages]", values: ["tl", "en"]})}'></div>
        </form>
        <div id="track-preset-builder-status"></div>
        <button data-track-preset-save></button>
        <button data-track-preset-save-close></button>
        <button data-track-preset-back></button>
        ${extra}
    </section>`;
}

/** The Export and Import views and the menu entries that open them, as builder.php draws them. */
const IO_HTML = `
    <button data-track-preset-action="new"></button>
    <button data-track-preset-action="export"></button>
    <button data-track-preset-action="import"></button>
    <div class="tpb-io" data-tpb-view="export"><textarea id="track-builder-export-textarea" readonly></textarea></div>
    <div class="tpb-io" data-tpb-view="import">
        <input type="file" id="track-builder-import-file" data-most-bytes="2097152" hidden>
        <span id="track-builder-import-file-name"></span>
        <textarea id="track-builder-import-textarea"></textarea>
        <div id="track-builder-import-status"></div>
    </div>
    <button data-track-preset-action="view-default"></button>
    <button data-track-preset-action="import-preset"></button>`;

/** Clicks the builder control that runs `action`. */
function act(action) {
    document.querySelector(`#track-preset-builder [data-track-preset-action="${action}"]`).click();
}

/** Opens the import view and pastes `text` into it. */
function pasteImport(text) {
    act("import");
    document.getElementById("track-builder-import-textarea").value = text;
}

/** Opens the standalone builder on preset `id`, with its footer Close and close button. */
async function openStandalone(id = 5) {
    document.body.insertAdjacentHTML("beforeend", '<div id="ctx-dialog-anchor"></div>');
    globalThis.fetch = vi.fn().mockResolvedValueOnce({
        ok: true,
        text: async () => `<div id="track-preset-builder-modal" class="modal-backdrop" data-track-preset-backdrop>${builderHtml(id, "<button data-track-preset-close>Close</button>")}</div>`,
    });
    await openTrackPresetBuilder(id);
}

/** Types into the name field as a person does. */
function typeName(value) {
    const name = document.getElementById("track-preset-name");
    name.value = value;
    name.dispatchEvent(new Event("input", {bubbles: true}));
}

/** Types into the description field as a person does. */
function typeDescription(value) {
    const description = document.getElementById("track-preset-description");
    description.value = value;
    description.dispatchEvent(new Event("input", {bubbles: true}));
}

/** Lets the awaited confirm and the close after it settle. */
async function settle() {
    for (let i = 0; i < 5; i++) {
        await Promise.resolve();
    }
}

/** Waits until Save preset reads the edit just made, which it does one tick later. */
async function saveEnabled() {
    await vi.waitFor(() => expect(document.querySelector("#track-preset-builder [data-track-preset-save]")?.disabled).toBe(false));
}

afterEach(() => {
    vi.mocked(confirmDialog).mockClear();
    getCombobox("track-preset-selector")?.destroy();
    globalThis.fetch = originalFetch;
    document.getElementById("ctx-dialog-anchor")?.remove();
});

describe("track preset builder shell", () => {
    it("returns the saved id and closes when opened as a task preset dialog", async () => {
        document.body.insertAdjacentHTML("beforeend", '<div id="ctx-dialog-anchor"></div>');
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => `<div id="track-preset-builder-modal">${builderHtml(0)}</div>`})
            .mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {preset_id: 42}})});
        const result = openTrackPresetDialog();
        await vi.waitFor(() => expect(document.querySelector("[data-track-preset-save]")).not.toBeNull());
        document.querySelector("[data-track-preset-save]").click();
        await expect(result).resolves.toBe(42);
        expect(document.getElementById("track-preset-builder-modal")).toBeNull();
    });

    it("returns nothing when the recipe dialog closes or cannot open", async () => {
        const missingAnchor = openTrackPresetDialog();
        await expect(missingAnchor).resolves.toBeUndefined();
        document.body.insertAdjacentHTML("beforeend", '<div id="ctx-dialog-anchor"></div>');
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: false});
        await expect(openTrackPresetDialog()).resolves.toBeUndefined();
        globalThis.fetch.mockResolvedValueOnce({ok: true, text: async () => `<div id="track-preset-builder-modal">${builderHtml(5)}</div>`});
        const result = openTrackPresetDialog(5);
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder")).not.toBeNull());
        closeTrackPresetBuilder();
        await expect(result).resolves.toBeUndefined();
    });

    it("draws Back for an opener that asks, which closes and hands back after a discard", async () => {
        document.body.insertAdjacentHTML("beforeend", '<div id="ctx-dialog-anchor"></div>');
        const footer = '<div class="modal-footer" data-tpb-view="default"><button data-track-preset-close>Close</button></div>';
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => `<div id="track-preset-builder-modal">${builderHtml(0, footer)}</div>`})
            .mockResolvedValueOnce({ok: true, text: async () => `<div id="track-preset-builder-modal">${builderHtml(7, footer)}</div>`});
        const onBack = vi.fn();
        const result = openTrackPresetDialog(0, {onBack});
        await vi.waitFor(() => expect(getCombobox("track-preset-selector")).not.toBeNull());
        expect(document.querySelectorAll("[data-track-preset-dialog-back]")).toHaveLength(1);

        getCombobox("track-preset-selector").setValue("7");
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder")?.dataset.presetId).toBe("7"));
        expect(document.querySelectorAll("[data-track-preset-dialog-back]")).toHaveLength(1);

        typeName("Unsaved");
        document.querySelector("[data-track-preset-dialog-back]").click();
        await expect(result).resolves.toBeUndefined();
        expect(confirmDialog).toHaveBeenCalledOnce();
        expect(onBack).toHaveBeenCalledOnce();
        expect(document.getElementById("track-preset-builder-modal")).toBeNull();
    });

    it("draws Back when Run Task's Edit Presets opens it, which closes it and returns to Edit Presets", async () => {
        installActionDelegation();
        document.body.insertAdjacentHTML("beforeend", '<div id="ctx-dialog-anchor"></div>'
            + '<button type="button" id="run-task-edit-presets" data-action="track-preset-builder.open">Edit Presets</button>');
        const footer = '<div class="modal-footer" data-tpb-view="default"><button data-track-preset-close>Close</button></div>';
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => `<div id="track-preset-builder-modal">${builderHtml(0, footer)}</div>`});
        const opener = document.getElementById("run-task-edit-presets");
        opener.click();
        await vi.waitFor(() => expect(document.querySelectorAll("[data-track-preset-dialog-back]")).toHaveLength(1));

        document.querySelector("[data-track-preset-dialog-back]").click();
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder-modal")).toBeNull());
        expect(document.activeElement).toBe(opener);
    });

    it("draws no Back when the opener does not ask", async () => {
        document.body.insertAdjacentHTML("beforeend", '<div id="ctx-dialog-anchor"></div>');
        const footer = '<div class="modal-footer" data-tpb-view="default"><button data-track-preset-close>Close</button></div>';
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => `<div id="track-preset-builder-modal">${builderHtml(5, footer)}</div>`});
        const result = openTrackPresetDialog(5);
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder")).not.toBeNull());
        expect(document.querySelector("[data-track-preset-dialog-back]")).toBeNull();
        closeTrackPresetBuilder();
        await expect(result).resolves.toBeUndefined();
    });

    it("keeps the dialog result pending while its preset picker changes recipes", async () => {
        document.body.insertAdjacentHTML("beforeend", '<div id="ctx-dialog-anchor"></div>');
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => `<div id="track-preset-builder-modal">${builderHtml(5)}</div>`})
            .mockResolvedValueOnce({ok: true, text: async () => `<div id="track-preset-builder-modal">${builderHtml(7)}</div>`})
            .mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {preset_id: 7}})});
        const result = openTrackPresetDialog(5);
        const settled = vi.fn();
        void result.then(settled);
        await vi.waitFor(() => expect(getCombobox("track-preset-selector")).not.toBeNull());
        getCombobox("track-preset-selector").setValue("7");
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder")?.dataset.presetId).toBe("7"));
        expect(settled).not.toHaveBeenCalled();
        typeName("Updated recipe");
        await saveEnabled();
        document.querySelector("[data-track-preset-save]").click();
        await expect(result).resolves.toBe(7);
    });

    it("only enables existing-preset actions for a saved builder", () => {
        const root = document.createElement("section");
        root.id = "track-preset-builder";
        root.innerHTML = `
            <button data-track-preset-action="new"></button>
            <button data-track-preset-action="duplicate"></button>
            <button data-track-preset-action="rename"></button>
            <button data-track-preset-action="delete"></button>`;

        document.body.appendChild(root);
        syncBuilderMenuState(root);
        expect(root.querySelector('[data-track-preset-action="new"]')?.disabled).toBe(false);
        expect(root.querySelector('[data-track-preset-action="duplicate"]')?.disabled).toBe(true);

        root.dataset.presetId = "42";
        syncBuilderMenuState(root);
        expect(root.querySelector('[data-track-preset-action="duplicate"]')?.disabled).toBe(false);
        expect(root.querySelector('[data-track-preset-action="rename"]')?.disabled).toBe(false);
        expect(root.querySelector('[data-track-preset-action="delete"]')?.disabled).toBe(false);
        root.remove();
    });

    it("initializes the inserted preset picker as the shared combobox", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn().mockResolvedValue({ok: true, text: async () => builderHtml(0)});

        await openTrackPresetBuilder();

        expect(globalThis.fetch.mock.calls[0][0]).toBe("/partials/ctx-dialog/edit-tracks/preset-builder");
        expect(new URLSearchParams(String(globalThis.fetch.mock.calls[0][1]?.body)).get("file_ids")).toBe("11,13");
        expect(document.querySelector("#track-preset-selector .combobox")).not.toBeNull();
        expect(getCombobox("track-preset-selector")?.getValue()).toBe("0");
        expect(replacesEditTracks()).toBe(true);
    });

    it("asks for the result with the hand edits of Edit Tracks in the request's body, so it shows what Apply writes", async () => {
        mountEditTracks();
        // A track order moved by hand on 194 files, which made an address of 58 KB, past what the server reads.
        const edits = Object.fromEntries(Array.from({length: 194}, (_, index) => [300000 + index, Object.fromEntries(Array.from({length: 8}, (__, track) => [track, {order: 7 - track}]))]));
        vi.mocked(handEditsByStreamOrder).mockReturnValue(edits);
        globalThis.fetch = vi.fn().mockResolvedValue({ok: true, text: async () => builderHtml(0)});

        await openTrackPresetBuilder();

        vi.mocked(handEditsByStreamOrder).mockReturnValue({});
        const [url, request] = globalThis.fetch.mock.calls[0];
        expect(url).toBe("/partials/ctx-dialog/edit-tracks/preset-builder");
        expect(request?.method).toBe("POST");
        expect(new URLSearchParams(String(request?.body)).get("hand_edits")).toBe(JSON.stringify(edits));
    });

    it("posts the settings form with the name, and lists a new preset once it is saved", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(0)})
            .mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {preset_id: 42}})});

        await openTrackPresetBuilder();
        const root = document.querySelector("#track-preset-builder");
        root.querySelector("[data-track-preset-save]").click();
        await vi.waitFor(() => expect(root.dataset.presetId).toBe("42"));

        const [url, request] = globalThis.fetch.mock.calls[1];
        expect(url).toBe("/partials/ctx-dialog/edit-tracks/presets");
        expect(request.method).toBe("POST");
        expect(request.body.get("preset_name")).toBe("Zulu preset");
        expect(request.body.get("audio[default][mode]")).toBe("position");
        expect(request.body.get("audio[keep][languages]")).toBe("tl,en");

        const selector = getCombobox("track-preset-selector");
        expect(selector?.getOptions()).toEqual([
            {value: "0", label: "New Preset"},
            {value: "7", label: "Older preset"},
            {value: "42", label: "Zulu preset", description: "", presetDescription: "menu"},
        ]);
        expect(selector?.getValue()).toBe("42");
        expect(request.body.get("preset_description")).toBe("");
    });

    it("saves over the open preset and announces it by name", async () => {
        mountEditTracks();
        const saved = vi.fn();
        document.addEventListener("track-preset-saved", saved);
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(5)})
            .mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {preset_id: 5}})});

        await openTrackPresetBuilder(5);
        typeName("Zulu preset 2");
        await saveEnabled();
        document.querySelector("#track-preset-builder [data-track-preset-save]").click();
        await vi.waitFor(() => expect(saved).toHaveBeenCalledTimes(1));

        expect(globalThis.fetch.mock.calls[1][0]).toBe("/partials/ctx-dialog/edit-tracks/presets/5");
        expect(saved.mock.calls[0][0].detail).toEqual({settings_saved: true, draft_key: "", preset_id: 5, preset_name: "Zulu preset 2", removes_tracks: false, description: ""});
        document.removeEventListener("track-preset-saved", saved);
    });

    it("holds Save preset on a saved preset until an edit, and again once the edit is saved", async () => {
        await openStandalone(5);
        const save = document.querySelector("#track-preset-builder [data-track-preset-save]");
        expect(save.disabled).toBe(true);

        typeName("Edited");
        await saveEnabled();
        typeName("Zulu preset");
        await vi.waitFor(() => expect(save.disabled).toBe(true));

        typeName("Edited");
        await saveEnabled();
        globalThis.fetch.mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {preset_id: 5}})});
        save.click();
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder-status")?.textContent).toBe("Preset saved."));
        expect(save.disabled).toBe(true);
    });

    it("leaves Save preset enabled on a new preset, which is something to save already", async () => {
        await openStandalone(0);
        expect(document.querySelector("#track-preset-builder [data-track-preset-save]").disabled).toBe(false);
        expect(document.querySelector("#track-preset-builder [data-track-preset-save-close]").disabled).toBe(false);
    });

    it("holds Save & Close with Save until an edit", async () => {
        await openStandalone(5);
        const saveClose = document.querySelector("#track-preset-builder [data-track-preset-save-close]");
        expect(saveClose.disabled).toBe(true);

        typeName("Edited");
        await vi.waitFor(() => expect(saveClose.disabled).toBe(false));
    });

    it("saves and closes the standalone builder on Save & Close, without asking", async () => {
        await openStandalone(5);
        typeName("Edited");
        await saveEnabled();
        globalThis.fetch.mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {preset_id: 5}})});

        document.querySelector("#track-preset-builder [data-track-preset-save-close]").click();
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder-modal")).toBeNull());

        expect(confirmDialog).not.toHaveBeenCalled();
    });

    it("stays open with the edit and says why when Save & Close cannot save", async () => {
        await openStandalone(5);
        typeName("Edited");
        await saveEnabled();
        globalThis.fetch.mockResolvedValueOnce({ok: false, status: 500, json: async () => ({ok: false, error: "Disk full."})});

        document.querySelector("#track-preset-builder [data-track-preset-save-close]").click();
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder-status")?.textContent).toBe("Disk full."));
        await settle();

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(document.getElementById("track-preset-builder-modal")).not.toBeNull();
    });

    it("stays open after a save and says so in its status line rather than a toast", async () => {
        await openStandalone(5);
        const success = vi.spyOn(toast, "success");
        globalThis.fetch.mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {preset_id: 5}})});

        typeName("Edited");
        await saveEnabled();
        document.querySelector("[data-track-preset-save]").click();
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder-status")?.textContent).toBe("Preset saved."));

        expect(document.getElementById("track-preset-builder-modal")).not.toBeNull();
        expect(success).not.toHaveBeenCalled();
        success.mockRestore();
    });

    it("closes after a save without asking, and asks again after a further edit", async () => {
        await openStandalone(5);
        typeName("Edited");
        await saveEnabled();
        globalThis.fetch.mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {preset_id: 5}})});
        document.querySelector("[data-track-preset-save]").click();
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder-status")?.textContent).toBe("Preset saved."));

        typeName("Edited again");
        expect(document.getElementById("track-preset-builder-status")?.textContent).toBe("");
        vi.mocked(confirmDialog).mockResolvedValueOnce(false);
        document.querySelector("#track-preset-builder [data-track-preset-close]").click();
        await settle();

        expect(confirmDialog).toHaveBeenCalledTimes(1);
        expect(document.getElementById("track-preset-builder-modal")).not.toBeNull();

        typeName("Edited");
        document.querySelector("#track-preset-builder [data-track-preset-close]").click();
        await settle();

        expect(confirmDialog).toHaveBeenCalledTimes(1);
        expect(document.getElementById("track-preset-builder-modal")).toBeNull();
    });

    it("asks before Escape or a backdrop click discards an unsaved edit in the standalone builder", async () => {
        await openStandalone(5);
        typeName("Edited but not saved");
        const pageEscape = vi.fn();
        document.addEventListener("keydown", pageEscape);
        vi.mocked(confirmDialog).mockResolvedValue(false);

        document.getElementById("track-preset-name").dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        document.getElementById("track-preset-builder-modal").click();
        await settle();

        expect(pageEscape).not.toHaveBeenCalled();
        expect(confirmDialog).toHaveBeenCalledTimes(2);
        expect(document.getElementById("track-preset-builder-modal")).not.toBeNull();
        document.removeEventListener("keydown", pageEscape);
        vi.mocked(confirmDialog).mockResolvedValue(true);
    });

    it("asks before the picker, New preset or Duplicate replaces an unsaved edit", async () => {
        document.body.insertAdjacentHTML("beforeend", '<div id="ctx-dialog-anchor"></div>');
        globalThis.fetch = vi.fn().mockResolvedValueOnce({
            ok: true,
            text: async () => `<div id="track-preset-builder-modal" class="modal-backdrop" data-track-preset-backdrop>${builderHtml(5,
                '<button data-track-preset-action="new">New Preset</button><button data-track-preset-action="duplicate">Duplicate preset</button>')}</div>`,
        });
        await openTrackPresetBuilder(5);
        typeName("Edited but not saved");
        vi.mocked(confirmDialog).mockResolvedValue(false);

        getCombobox("track-preset-selector").setValue("7");
        await settle();
        document.querySelector('[data-track-preset-action="new"]').click();
        await settle();
        document.querySelector('[data-track-preset-action="duplicate"]').click();
        await settle();

        expect(vi.mocked(confirmDialog).mock.calls.map(([options]) => options.message)).toEqual([
            "Switching presets discards your unsaved tracks preset changes.",
            "Starting a new preset discards your unsaved tracks preset changes.",
            "Duplicating copies the saved preset and discards your unsaved tracks preset changes.",
        ]);
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        expect(getCombobox("track-preset-selector").getValue()).toBe("5");
        expect(document.getElementById("track-preset-name").value).toBe("Edited but not saved");

        vi.mocked(confirmDialog).mockResolvedValue(true);
        globalThis.fetch.mockResolvedValueOnce({ok: true, text: async () => `<div id="track-preset-builder-modal" class="modal-backdrop" data-track-preset-backdrop>${builderHtml(7)}</div>`});
        getCombobox("track-preset-selector").setValue("7");
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder")?.dataset.presetId).toBe("7"));
        expect(globalThis.fetch.mock.calls[1][0]).toBe("/partials/ctx-dialog/edit-tracks/preset-builder?preset_id=7&standalone=1");
    });

    it("replaces a clean builder without asking", async () => {
        document.body.insertAdjacentHTML("beforeend", '<div id="ctx-dialog-anchor"></div>');
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => `<div id="track-preset-builder-modal" class="modal-backdrop" data-track-preset-backdrop>${builderHtml(5, '<button data-track-preset-action="new">New Preset</button>')}</div>`})
            .mockResolvedValueOnce({ok: true, text: async () => `<div id="track-preset-builder-modal" class="modal-backdrop" data-track-preset-backdrop>${builderHtml(0)}</div>`});
        await openTrackPresetBuilder(5);

        document.querySelector('[data-track-preset-action="new"]').click();
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder")?.dataset.presetId).toBe("0"));

        expect(confirmDialog).not.toHaveBeenCalled();
    });

    it("refuses to save without a name", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => builderHtml(0)});

        await openTrackPresetBuilder();
        document.getElementById("track-preset-name").value = "  ";
        document.querySelector("#track-preset-builder [data-track-preset-save]").click();

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        expect(document.getElementById("track-preset-builder-status")?.textContent).toContain("Enter a preset name.");
    });

    it("renames through the rename endpoint, which leaves the settings alone", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(5, '<button data-track-preset-action="rename"></button>')})
            .mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {preset_id: 5}})});

        await openTrackPresetBuilder(5);
        document.querySelector('[data-track-preset-action="rename"]').click();
        await vi.waitFor(() => expect(globalThis.fetch).toHaveBeenCalledTimes(2));

        const [url, request] = globalThis.fetch.mock.calls[1];
        expect(url).toBe("/partials/ctx-dialog/edit-tracks/presets/5/rename");
        expect(request.method).toBe("POST");
        expect(JSON.parse(request.body)).toMatchObject({preset_name: "Renamed preset"});
        await vi.waitFor(() => expect(document.getElementById("track-preset-name")?.value).toBe("Renamed preset"));
    });

    it("keeps unsaved changes while the person goes back to the tracks", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => builderHtml(5)});

        await openTrackPresetBuilder(5);
        document.getElementById("track-preset-name").value = "Edited but not saved";
        document.querySelector("[data-track-preset-back]").click();

        expect(replacesEditTracks()).toBe(false);

        await openTrackPresetBuilder(5);

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        expect(document.getElementById("et-builder-view")?.hidden).toBe(false);
        expect(document.getElementById("track-preset-name")?.value).toBe("Edited but not saved");
    });

    it("saves and goes back to the tracks on Save & Close inside Edit tracks", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => builderHtml(5)});
        await openTrackPresetBuilder(5);
        typeName("Edited");
        globalThis.fetch.mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {preset_id: 5}})});

        const saveClose = document.querySelector("#track-preset-builder [data-track-preset-save-close]");
        await vi.waitFor(() => expect(saveClose.disabled).toBe(false));
        saveClose.click();
        await vi.waitFor(() => expect(document.getElementById("et-builder-view")?.hidden).toBe(true));

        expect(replacesEditTracks()).toBe(false);
    });

    it("goes back to the tracks on Escape instead of closing Edit tracks", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => builderHtml(5)});
        const pageEscape = vi.fn();
        document.addEventListener("keydown", pageEscape);

        await openTrackPresetBuilder(5);
        document.getElementById("track-preset-name").dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));

        expect(document.getElementById("et-builder-view")?.hidden).toBe(true);
        expect(pageEscape).not.toHaveBeenCalled();
        document.removeEventListener("keydown", pageEscape);
    });

    it("goes back to the tracks from its close button and its backdrop, and keeps the edit unasked", async () => {
        mountEditTracks();
        const dialog = `<div class="modal-backdrop" data-track-preset-backdrop>${builderHtml(5, "<button data-track-preset-close></button>")}</div>`;
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => dialog});
        await openTrackPresetBuilder(5);
        typeName("Edited");

        document.querySelector("[data-track-preset-close]").click();
        await settle();
        expect(replacesEditTracks()).toBe(false);

        await openTrackPresetBuilder(5);
        expect(replacesEditTracks()).toBe(true);
        document.querySelector("[data-track-preset-backdrop]").click();
        await settle();
        expect(replacesEditTracks()).toBe(false);
        expect(confirmDialog).not.toHaveBeenCalled();
        expect(document.getElementById("track-preset-name").value).toBe("Edited");
    });

    it("gives focus back to the preset menu's button, whose item opened it", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => builderHtml(5)});
        await openTrackPresetBuilder(5);
        document.querySelector("[data-track-preset-back]").click();

        expect(document.activeElement?.id).toBe("et-preset-menu-toggle");
    });

    it("shows an unsaved new preset again on New Preset, rather than asking to drop it", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => builderHtml(0)});
        await openTrackPresetBuilder();
        typeName("Half done");
        document.querySelector("[data-track-preset-back]").click();

        await openTrackPresetBuilder();

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(globalThis.fetch).toHaveBeenCalledOnce();
        expect(document.getElementById("track-preset-name").value).toBe("Half done");
    });

    it("stays in Edit Tracks' place until the next preset comes, and goes back when it cannot", async () => {
        mountEditTracks();
        let answer;
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(5)})
            .mockReturnValueOnce(new Promise((resolve) => { answer = resolve; }));
        await openTrackPresetBuilder(5);
        getCombobox("track-preset-selector").setValue("7");
        await settle();
        expect(replacesEditTracks()).toBe(true);
        expect(document.getElementById("track-preset-builder").inert).toBe(true);

        answer({ok: false});
        await vi.waitFor(() => expect(replacesEditTracks()).toBe(false));
        expect(document.getElementById("track-preset-builder")).toBeNull();
    });

    it("keeps the reason of a failed save through a redraw that settles after it, until an edit", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => builderHtml(5)})
            .mockResolvedValueOnce({ok: false, status: 500, json: async () => ({ok: false, error: "The disk is full."})});
        await openTrackPresetBuilder(5);
        typeName("Edited");
        await saveEnabled();
        document.querySelector("[data-track-preset-save-close]").click();
        const status = document.getElementById("track-preset-builder-status");
        await vi.waitFor(() => expect(status.textContent).toContain("The disk is full."));

        document.getElementById("track-preset-form").dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
        expect(status.textContent).toContain("The disk is full.");
        expect(replacesEditTracks()).toBe(true);
        expect(document.getElementById("track-preset-name").value).toBe("Edited");
        expect(document.querySelector("[data-track-preset-save]").disabled).toBe(false);

        typeName("Edited again");
        expect(status.textContent).toBe("");
    });

    it("shows the result in place of the settings, and the settings again with a track type", async () => {
        mountEditTracks();
        const body = `<div class="tpb-body" data-checked="audio"><input type="radio" class="tpb-nav-radio" value="text"></div>
            <button data-track-preset-result aria-pressed="false"></button>`;
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => builderHtml(5, body)});
        await openTrackPresetBuilder(5);
        const toggle = document.querySelector("[data-track-preset-result]");

        toggle.click();
        expect(document.querySelector(".tpb-body").hasAttribute("data-result")).toBe(true);
        expect(toggle.getAttribute("aria-pressed")).toBe("true");

        document.querySelector(".tpb-nav-radio").click();
        expect(document.querySelector(".tpb-body").hasAttribute("data-result")).toBe(false);
        expect(toggle.getAttribute("aria-pressed")).toBe("false");
    });

    it("gives a reload what it needs to open the builder again, and opens it so", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => builderHtml(5)});
        await openTrackPresetBuilder(5);
        expect(heldTrackPresetBuilder()).toMatchObject({presetId: 5, shown: true, dirty: false});
        typeName("Edited");
        typeDescription("Half written");
        document.querySelector("[data-track-preset-back]").click();
        const held = heldTrackPresetBuilder();
        expect(held).toMatchObject({presetId: 5, name: "Edited", description: "Half written", shown: false, dirty: true});
        expect(held.fields).toContainEqual(["audio[default][mode]", "position"]);

        getCombobox("track-preset-selector")?.destroy();
        document.getElementById("ctx-dialog-anchor").remove();
        mountEditTracks();
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => builderHtml(5)});
        await reopenTrackPresetBuilder({...held, shown: true});

        const [url, request] = globalThis.fetch.mock.calls[0];
        expect(url).toBe("/partials/ctx-dialog/edit-tracks/preset-builder/reopen");
        expect(request.body.get("_preset_id")).toBe("5");
        expect(request.body.get("_name")).toBe("Edited");
        expect(request.body.get("_description")).toBe("Half written");
        expect(request.body.get("_file_ids")).toBe("11,13");
        expect(request.body.get("audio[default][mode]")).toBe("position");
        expect(inlineBuilderIsDirty()).toBe(true);
        expect(replacesEditTracks()).toBe(true);
    });

    it("keeps nothing for a reload of a builder out of sight with nothing unsaved", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => builderHtml(5)});
        await openTrackPresetBuilder(5);
        document.querySelector("[data-track-preset-back]").click();

        expect(heldTrackPresetBuilder()).toBeNull();
    });

    it("loads a different preset rather than reshowing the one left open", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(5)})
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(7)});

        await openTrackPresetBuilder(5);
        closeTrackPresetBuilder();
        await openTrackPresetBuilder(7);

        expect(globalThis.fetch.mock.calls[1][0]).toBe("/partials/ctx-dialog/edit-tracks/preset-builder");
        expect(Object.fromEntries(new URLSearchParams(String(globalThis.fetch.mock.calls[1][1]?.body)))).toMatchObject({preset_id: "7", file_ids: "11,13"});
        expect(document.getElementById("track-preset-builder")?.dataset.presetId).toBe("7");
    });

    it("opens as its own dialog outside Edit tracks", async () => {
        document.body.insertAdjacentHTML("beforeend", '<div id="ctx-dialog-anchor"></div>');
        globalThis.fetch = vi.fn().mockResolvedValueOnce({
            ok: true,
            text: async () => `<div id="track-preset-builder-modal">${builderHtml(0)}</div>`,
        });

        await openTrackPresetBuilder();

        expect(globalThis.fetch.mock.calls[0][0]).toBe("/partials/ctx-dialog/edit-tracks/preset-builder?standalone=1");
        expect(document.getElementById("track-preset-builder-modal")).not.toBeNull();
        closeTrackPresetBuilder();
        expect(document.getElementById("track-preset-builder-modal")).toBeNull();
    });

    it("applies the form's recipe to the tracks of Edit tracks without saving, and goes back to them", async () => {
        mountEditTracks();
        const recipe = {version: 2, audio: {default: {mode: "position", position: 1}}};
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(42, "<button data-track-preset-apply></button>")})
            .mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {recipe}})});
        const applied = vi.fn();
        document.addEventListener("track-preset-apply-draft", applied);

        await openTrackPresetBuilder(42);
        await applyTrackPresetToTracks(document.getElementById("track-preset-builder"));
        document.removeEventListener("track-preset-apply-draft", applied);

        const [url, init] = globalThis.fetch.mock.calls[1];
        expect(url).toBe("/partials/ctx-dialog/edit-tracks/preset-builder/recipe");
        expect(init.body.get("audio[keep][languages]")).toBe("tl,en");
        expect(applied).toHaveBeenCalledTimes(1);
        expect(init.body.get("_preset_id")).toBe("42");
        expect(applied.mock.calls[0][0].detail).toEqual({recipe, presetId: 42, draftKey: "", matchesSaved: false, removesTracks: false});
        expect(document.getElementById("et-builder-view")?.hidden).toBe(true);
        expect(replacesEditTracks()).toBe(false);
    });

    it("asks before another preset takes the place of an unsaved edit kept inside Edit Tracks", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn(async (url, request) => ({ok: true, text: async () => builderHtml(`${url}&${request?.body ?? ""}`.includes("preset_id=7") ? 7 : 42)}));
        await openTrackPresetBuilder(42);
        document.getElementById("track-preset-name").value = "Edited";
        closeTrackPresetBuilder();

        vi.mocked(confirmDialog).mockResolvedValueOnce(false);
        await openTrackPresetBuilder(7);
        expect(document.getElementById("track-preset-builder")?.dataset.presetId).toBe("42");
        expect(document.getElementById("track-preset-name").value).toBe("Edited");

        vi.mocked(confirmDialog).mockResolvedValueOnce(true);
        await openTrackPresetBuilder(7);
        expect(document.getElementById("track-preset-builder")?.dataset.presetId).toBe("7");
    });

    it("applies a preset that was never saved under a key, which its first save names", async () => {
        mountEditTracks();
        const recipe = {version: 2};
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(0, "<button data-track-preset-apply></button>")})
            .mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {recipe, matches_saved: false}})})
            .mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {preset_id: 42}})});
        const applied = vi.fn();
        const saved = vi.fn();
        document.addEventListener("track-preset-apply-draft", applied);
        document.addEventListener("track-preset-saved", saved);

        await openTrackPresetBuilder();
        const root = document.getElementById("track-preset-builder");
        await applyTrackPresetToTracks(root);
        const key = applied.mock.calls[0][0].detail.draftKey;
        expect(key).toMatch(/^unsaved:\d+$/);
        root.querySelector("[data-track-preset-save]").click();
        await vi.waitFor(() => expect(saved).toHaveBeenCalled());
        document.removeEventListener("track-preset-apply-draft", applied);
        document.removeEventListener("track-preset-saved", saved);

        expect(saved.mock.calls[0][0].detail).toMatchObject({preset_id: 42, settings_saved: true, draft_key: key});
        expect(root.dataset.draftKey).toBeUndefined();
    });

    it("opens a preset that was never saved from its recipe, with its edits kept apart from a save", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn(async () => ({ok: true, text: async () => builderHtml(0)}));

        await openUnsavedTrackPreset("unsaved:9", {version: 2});

        expect(globalThis.fetch.mock.calls[0][0]).toBe("/partials/ctx-dialog/edit-tracks/preset-builder/import");
        expect(JSON.parse(globalThis.fetch.mock.calls[0][1].body)).toMatchObject({name: "Unsaved Preset", recipe: {version: 2}, standalone: false, file_ids: "11,13"});
        expect(document.getElementById("track-preset-builder")?.dataset.draftKey).toBe("unsaved:9");
        expect(inlineBuilderIsDirty()).toBe(true);

        // The form it was applied from is still kept, so it is shown as it was left.
        closeTrackPresetBuilder();
        await openUnsavedTrackPreset("unsaved:9", {version: 2});
        expect(globalThis.fetch).toHaveBeenCalledOnce();
        expect(document.getElementById("et-builder-view")?.hidden).toBe(false);
    });

    it("marks the preset the tracks use an unsaved version of, in the picker and its list", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn(async () => ({ok: true, text: async () => builderHtml(7)}));
        holdDraft("7", {version: 2});
        await openTrackPresetBuilder(7);

        // The builder opens on the version the tracks use, as an edit that is not saved.
        expect(globalThis.fetch.mock.calls[0][0]).toBe("/partials/ctx-dialog/edit-tracks/preset-builder/import");
        expect(JSON.parse(globalThis.fetch.mock.calls[0][1].body)).toMatchObject({preset_id: 7, recipe: {version: 2}});
        expect(inlineBuilderIsDirty()).toBe(true);
        const selector = getCombobox("track-preset-selector");
        const mark = document.querySelector("#track-preset-selector .combobox-mark");

        expect(selector.getOptions().find((option) => option.value === "7").mark).toBe("Modified");
        expect([mark.hidden, mark.textContent]).toEqual([false, "Modified"]);

        dropDrafts(() => true);
        expect(selector.getOptions().find((option) => option.value === "7").badge).toBeUndefined();
        expect(mark.hidden).toBe(true);
    });

    it("marks nothing outside Edit Tracks, where no tracks use a draft", async () => {
        document.body.insertAdjacentHTML("beforeend", '<div id="ctx-dialog-anchor"></div>');
        globalThis.fetch = vi.fn(async () => ({ok: true, text: async () => `<div id="track-preset-builder-modal">${builderHtml(7)}</div>`}));
        holdDraft("7", {version: 2});

        await openTrackPresetBuilder(7);

        expect(globalThis.fetch.mock.calls[0][0]).toContain("preset-builder?preset_id=7&standalone=1");
        expect(document.querySelector("#track-preset-selector .combobox-mark").hidden).toBe(true);
        expect(getCombobox("track-preset-selector").getOptions().some((option) => option.badge)).toBe(false);
        dropDrafts(() => true);
        closeTrackPresetBuilder();
    });

    it("announces a duplicate and a deletion, so Edit Tracks lists what is stored", async () => {
        mountEditTracks();
        const extra = '<button data-track-preset-action="duplicate"></button><button data-track-preset-action="delete"></button>';
        globalThis.fetch = vi.fn(async (url, init = {}) => {
            if (String(url).endsWith("/duplicate")) {
                return {ok: true, json: async () => ({ok: true, data: {preset_id: 43, preset_name: "Zulu preset copy"}})};
            }
            return init.method === "DELETE"
                ? {ok: true, json: async () => ({ok: true})}
                : {ok: true, text: async () => builderHtml(`${url}&${init?.body ?? ""}`.includes("43") ? 43 : 42, extra)};
        });
        const saved = vi.fn();
        const deleted = vi.fn();
        document.addEventListener("track-preset-saved", saved);
        document.addEventListener("track-preset-deleted", deleted);

        await openTrackPresetBuilder(42);
        document.querySelector('[data-track-preset-action="duplicate"]').click();
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder")?.dataset.presetId).toBe("43"));
        document.querySelector('[data-track-preset-action="delete"]').click();
        await vi.waitFor(() => expect(deleted).toHaveBeenCalled());
        document.removeEventListener("track-preset-saved", saved);
        document.removeEventListener("track-preset-deleted", deleted);

        expect(saved.mock.calls[0][0].detail).toEqual({preset_id: 43, preset_name: "Zulu preset copy", settings_saved: false, draft_key: "", removes_tracks: false});
        expect(deleted.mock.calls[0][0].detail).toEqual({preset_id: 43});
    });

    it("stays in the builder and says why when the recipe is refused", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(42)})
            .mockResolvedValueOnce({ok: false, status: 400, json: async () => ({ok: false, error: "audio.names.template is not valid."})});
        const applied = vi.fn();
        document.addEventListener("track-preset-apply-draft", applied);

        await openTrackPresetBuilder(42);
        await applyTrackPresetToTracks(document.getElementById("track-preset-builder"));
        document.removeEventListener("track-preset-apply-draft", applied);

        expect(applied).not.toHaveBeenCalled();
        expect(document.getElementById("track-preset-builder-status")?.textContent).toContain("audio.names.template is not valid.");
        expect(document.getElementById("et-builder-view")?.hidden).toBe(false);
    });

    it("holds Save until the description changes, then posts it and announces the description the save stored", async () => {
        mountEditTracks();
        const saved = vi.fn();
        document.addEventListener("track-preset-saved", saved);
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(5)})
            .mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {preset_id: 5, description: "Forced subtitles first."}})});
        await openTrackPresetBuilder(5);
        const save = document.querySelector("#track-preset-builder [data-track-preset-save]");
        expect(save.disabled).toBe(true);

        typeDescription("  Forced subtitles first. ");
        await saveEnabled();
        save.click();
        await vi.waitFor(() => expect(saved).toHaveBeenCalledTimes(1));

        expect(globalThis.fetch.mock.calls[1][1].body.get("preset_description")).toBe("Forced subtitles first.");
        expect(saved.mock.calls[0][0].detail.description).toBe("Forced subtitles first.");
        expect(getCombobox("track-preset-selector")?.getOptions().find((option) => option.value === "5"))
            .toMatchObject({label: "Zulu preset", description: "Forced subtitles first."});
        document.removeEventListener("track-preset-saved", saved);
    });

    it("opens a template to customize with its description", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(5, '<button data-track-preset-action="templates"></button>')})
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(0)});
        await openTrackPresetBuilder(5);
        act("templates");
        await vi.waitFor(() => expect(enterTrackTemplates).toHaveBeenCalled());

        const hooks = vi.mocked(enterTrackTemplates).mock.calls.at(-1)[1];
        await hooks.customize({id: "english-first", name: "English First", description: "Forced subtitles such as Signs come first.", recipe: {version: 2}});

        const [url, init] = globalThis.fetch.mock.calls[1];
        expect(url).toBe("/partials/ctx-dialog/edit-tracks/preset-builder/import");
        expect(JSON.parse(init.body)).toMatchObject({name: "English First", description: "Forced subtitles such as Signs come first.", recipe: {version: 2}});
    });

    it("exports the form as it stands, with its name, and goes back to the settings", async () => {
        mountEditTracks();
        const recipe = {version: 2, text: {sdh: {mode: "from_title"}}};
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(42, IO_HTML)})
            .mockResolvedValueOnce({ok: true, json: async () => ({ok: true, data: {recipe}})});
        await openTrackPresetBuilder(42);
        typeName("Unsaved name");
        typeDescription(" Signs come first ");

        act("export");
        const root = document.getElementById("track-preset-builder");
        await vi.waitFor(() => expect(root.dataset.view).toBe("export"));

        expect(globalThis.fetch.mock.calls[1][0]).toBe("/partials/ctx-dialog/edit-tracks/preset-builder/recipe");
        expect(JSON.parse(document.getElementById("track-builder-export-textarea").value))
            .toEqual({version: 1, preset_type: "tracks", name: "Unsaved name", description: "Signs come first", config: recipe});
        expect(document.activeElement?.id).toBe("track-builder-export-textarea");
        act("view-default");
        expect(root.dataset.view).toBe("default");
    });

    it("stays on the settings and says why when the form cannot be exported", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(42, IO_HTML)})
            .mockResolvedValueOnce({ok: false, status: 400, json: async () => ({ok: false, error: "audio.names.template is not valid."})});
        await openTrackPresetBuilder(42);

        act("export");
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder-status")?.textContent).toContain("audio.names.template is not valid."));

        expect(document.getElementById("track-preset-builder").dataset.view).not.toBe("export");
    });

    it("opens an export as a new preset that is not saved, and asks before leaving it", async () => {
        mountEditTracks();
        const config = {version: 2, audio: {default: {mode: "position", position: 1}}};
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(42, IO_HTML)})
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(0, IO_HTML)});
        await openTrackPresetBuilder(42);

        pasteImport(JSON.stringify({version: 1, preset_type: "tracks", name: "Shared preset", description: "The shared words", config}));
        act("import-preset");
        await vi.waitFor(() => expect(document.getElementById("track-preset-builder")?.dataset.presetId).toBe("0"));

        const [url, init] = globalThis.fetch.mock.calls[1];
        expect(url).toBe("/partials/ctx-dialog/edit-tracks/preset-builder/import");
        expect(JSON.parse(init.body)).toMatchObject({name: "Shared preset", description: "The shared words", recipe: config, standalone: false, file_ids: "11,13"});
        expect(confirmDialog).not.toHaveBeenCalled();
        expect(document.getElementById("track-preset-builder-status")?.textContent).toBe("Imported. Save keeps it.");
        expect(document.querySelector("#track-preset-builder [data-track-preset-save]")?.disabled).toBe(false);

        vi.mocked(confirmDialog).mockResolvedValueOnce(false);
        act("new");
        await settle();
        expect(confirmDialog).toHaveBeenCalledTimes(1);
    });

    it("refuses text that is not a tracks preset without posting it", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => builderHtml(42, IO_HTML)});
        await openTrackPresetBuilder(42);
        const status = () => document.getElementById("track-builder-import-status")?.textContent;

        pasteImport("");
        act("import-preset");
        await settle();
        expect(status()).toBe("Paste preset JSON first.");
        pasteImport("{not json");
        act("import-preset");
        await settle();
        expect(status()).toBe("Invalid JSON. The text could not be parsed.");
        pasteImport(JSON.stringify({preset_type: "column", name: "Columns", config: []}));
        act("import-preset");
        await settle();
        expect(status()).toBe("This file is not a tracks preset.");

        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
    });

    it("refuses a pasted preset past the limit before it parses or posts it", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn().mockResolvedValueOnce({ok: true, text: async () => builderHtml(42, IO_HTML)});
        await openTrackPresetBuilder(42);

        const file = JSON.stringify({version: 1, preset_type: "tracks", name: "Big", config: {version: 2}});
        pasteImport(file.slice(0, -1) + " ".repeat(3 * 1024 * 1024 - file.length) + "}");
        act("import-preset");
        await settle();

        expect(document.getElementById("track-builder-import-status")?.textContent).toBe("The text in the box is 3.00 MB, and a preset file takes at most 2.00 MB.");
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
    });

    it("says why the server refused an import, and never asks about an unsaved edit for it", async () => {
        mountEditTracks();
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce({ok: true, text: async () => builderHtml(42, IO_HTML)})
            .mockResolvedValueOnce({ok: false, status: 400, json: async () => ({ok: false, error: "track_recipe.version must be 2."})});
        await openTrackPresetBuilder(42);
        typeName("An unsaved edit");

        pasteImport(JSON.stringify({preset_type: "tracks", name: "Old", config: {version: 1}}));
        act("import-preset");
        await vi.waitFor(() => expect(document.getElementById("track-builder-import-status")?.textContent).toBe("track_recipe.version must be 2."));

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(document.getElementById("track-preset-builder")?.dataset.presetId).toBe("42");
    });

    it("posts the form once typing in a text or number field pauses, and never for a token field or a field with no setting", async () => {
        vi.useFakeTimers();
        document.body.insertAdjacentHTML("beforeend", `<div id="ctx-dialog-anchor"><form id="track-preset-form">
            <input type="text" id="tpl" name="audio[names][template]">
            <div class="token-field"><input type="text" id="fmt"><input type="hidden" id="fmt-values" name="audio[order][rules][0][values]"></div>
            <input type="hidden" id="sample" name="_sample_file_id">
            <input type="hidden" id="hid" name="text[names][template]">
            <input type="number" id="num" name="text[default][position]">
        </form></div>`);
        const trigger = vi.fn();
        const previousHtmx = window.htmx;
        window.htmx = {trigger};
        try {
            const template = document.getElementById("tpl");
            for (const value of ["{lang", "{langu", "{language_name}"]) {
                template.value = value;
                template.dispatchEvent(new Event("input", {bubbles: true}));
                vi.advanceTimersByTime(INPUT_PAUSE_MS - 50);
            }
            expect(trigger).not.toHaveBeenCalled();
            vi.advanceTimersByTime(50);
            expect(trigger).toHaveBeenCalledTimes(1);
            expect(trigger).toHaveBeenCalledWith(document.getElementById("track-preset-form"), "tpb-input-pause");

            for (const id of ["fmt", "fmt-values", "sample"]) {
                document.getElementById(id).dispatchEvent(new Event("input", {bubbles: true}));
            }
            vi.advanceTimersByTime(INPUT_PAUSE_MS * 2);
            expect(trigger).toHaveBeenCalledTimes(1);

            // The template input fires input on its hidden field.
            document.getElementById("hid").dispatchEvent(new Event("input", {bubbles: true}));
            vi.advanceTimersByTime(INPUT_PAUSE_MS);
            expect(trigger).toHaveBeenCalledTimes(2);

            // Typing a Default Track number posts too.
            document.getElementById("num").dispatchEvent(new Event("input", {bubbles: true}));
            vi.advanceTimersByTime(INPUT_PAUSE_MS);
            expect(trigger).toHaveBeenCalledTimes(3);
        } finally {
            window.htmx = previousHtmx;
            vi.useRealTimers();
        }
    });

    it("drops a pending input-pause post when the form changes, so a structural edit queued behind the change survives", () => {
        vi.useFakeTimers();
        document.body.insertAdjacentHTML("beforeend", `<div id="ctx-dialog-anchor"><form id="track-preset-form">
            <input type="hidden" id="hid" name="text[names][template]">
        </form><input type="text" id="outside" name="query"></div>`);
        const trigger = vi.fn();
        const previousHtmx = window.htmx;
        window.htmx = {trigger};
        try {
            const hidden = document.getElementById("hid");
            hidden.dispatchEvent(new Event("input", {bubbles: true}));
            hidden.dispatchEvent(new Event("change", {bubbles: true}));
            vi.advanceTimersByTime(INPUT_PAUSE_MS * 2);
            expect(trigger).not.toHaveBeenCalled();

            hidden.dispatchEvent(new Event("input", {bubbles: true}));
            document.getElementById("outside").dispatchEvent(new Event("change", {bubbles: true}));
            vi.advanceTimersByTime(INPUT_PAUSE_MS);
            expect(trigger).toHaveBeenCalledTimes(1);
        } finally {
            window.htmx = previousHtmx;
            vi.useRealTimers();
        }
    });

    it("writes a checked radio's value onto its nearest data-checked holder, which CSS reads", () => {
        document.body.insertAdjacentHTML("beforeend", `<div id="ctx-dialog-anchor"><div class="tpb-body" data-checked="audio">
            <input type="radio" class="tpb-nav-radio" name="tpb_section" value="audio" checked>
            <input type="radio" class="tpb-nav-radio" id="nav-text" name="tpb_section" value="text">
            <div class="tpb-setting" data-checked="leave">
                <input type="radio" class="tpb-mode-radio" id="mode-only" name="text[keep][mode]" value="only">
                <div class="tpb-subrow" data-checked="keep_all">
                    <input type="radio" class="tpb-choice-radio" id="choice-skip" name="text[keep][if_none_match]" value="skip_file">
                </div>
                <input type="radio" class="tpb-direction-radio" id="direction" name="text[order][rules][0][direction]" value="last">
            </div>
            <aside class="tpb-result" data-checked="after">
                <input type="radio" class="tpb-result-view-radio" id="view-before" name="tpb_result_view" value="before">
            </aside>
        </div></div>`);
        const choose = (id) => {
            const radio = /** @type {HTMLInputElement} */ (document.getElementById(id));
            radio.checked = true;
            radio.dispatchEvent(new Event("change", {bubbles: true}));
        };

        choose("nav-text");
        choose("mode-only");
        choose("choice-skip");
        choose("direction");
        choose("view-before");

        expect(document.querySelector(".tpb-body").dataset.checked).toBe("text");
        expect(document.querySelector(".tpb-setting").dataset.checked).toBe("only");
        expect(document.querySelector(".tpb-subrow").dataset.checked).toBe("skip_file");
        expect(document.querySelector(".tpb-result").dataset.checked).toBe("before");
    });
});
