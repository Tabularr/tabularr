/**
 * Edit Tracks: presets, saved and unsaved, with hand edits, Undo and Reset.
 *
 * Mirrors: web/assets/js/app/track-editor-drafts.js
 *
 * The whole editor runs against a stand-in for the preview endpoint, which answers from the
 * presets the request carries, so each test sees what the server would be asked to compile.
 */
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {createComboBox, getCombobox} from "app/combobox";
import {newUnsavedKey, restoreDrafts} from "app/track-editor-drafts";
import {launchPlan, submitEditTracks} from "app/track-editor";
import {latestEditTracksUndo} from "app/track-editor-history";
import {stubTrackPreview} from "./support/track-preview-stub.js";
import {mountDialog} from "./support/edit-tracks-dialog.js";

/** @type {ReturnType<typeof stubTrackPreview>} */
let preview;

const FLAGS = ["default", "forced", "enabled", "hearing_impaired", "visual_impaired", "commentary", "original"];

/** @type {Array<any>} */ let requests;
/** What each preset does to file 1's tracks, by preset id or by the recipe's `does`. */
/** @type {Record<string, (tracks: Array<any>) => Array<any>>} */ let effects;

function trackRow(id, uid, type, title) {
    const flags = FLAGS.map((flag) => `<input type="checkbox" data-field="${flag}" data-source-state="off">`).join("");
    return `<div class="et-track" data-track-id="${id}" data-track-uid="${uid}" data-track-type="${type}">
        <span class="shared-builder-drag-handle" draggable="true"></span>
        <span class="et-status"><label class="et-keep et-drop"><input type="checkbox" data-field="keep" checked></label></span>
        <input type="text" data-field="language" value="en" data-original-language="en">
        <input type="text" data-field="title" value="${title}" data-original-title="${title}">
        <span class="et-track-label"></span>${flags}</div>`;
}

function fileHtml(id, skipped = false) {
    return `<div class="et-file" data-supported="1" data-media-file-id="${id}" data-path="${id}.mkv" data-container="mkv"${skipped ? ' data-test-skip="1"' : ""}>
        <div class="et-tracks">${trackRow(0, `f${id}-a`, "audio", "Alpha")}${trackRow(1, `f${id}-b`, "audio", "Beta")}</div></div>`;
}

function untouched(fileId) {
    return ["a", "b"].map((name, index) => ({
        source_stream_order: index, uid: `f${fileId}-${name}`, stream_kind: "audio", language_edit: null,
        title_edit: {operation: "leave", value: null}, flags: Object.fromEntries(FLAGS.map((flag) => [flag, "leave"])),
    }));
}

function answer(request) {
    const names = request.presets.map((preset) => preset.recipe?.does ?? String(preset.id));
    const skipped = names.includes("skip-2") ? [{media_file_id: 2, reason: "Skipped."}] : [];
    const entries = request.file_ids.map(Number).filter((id) => !skipped.some((skip) => skip.media_file_id === id)).map((id) => ({
        media_file_id: id, path: `${id}.mkv`, container: "mkv",
        tracks: names.reduce((tracks, name) => (effects[name] ?? ((same) => same))(tracks), untouched(id)),
    }));
    return {plan: {version: 2, entries}, issues: [], skipped};
}

function setTitles(title) {
    return (tracks) => tracks.map((track) => ({...track, title_edit: {operation: "set", value: title}}));
}

beforeEach(async () => {
    vi.useFakeTimers();
    requests = [];
    effects = {
        1: (tracks) => tracks.filter((track) => !track.uid.endsWith("b")),
        2: setTitles("Two"),
        3: (tracks) => [...tracks].reverse(),
        draft: setTitles("Draft"),
        fresh: setTitles("Fresh"),
    };
    document.body.innerHTML = "";
    mountDialog(fileHtml(1) + fileHtml(2), {outside: `
        <div id="et-preset-combo"></div>
        <div id="et-active-presets" data-preset-labels='{"1":"One","2":"Two","3":"Three"}'></div>
        <div id="edit-tracks-preview"></div>
        <div id="edit-tracks-status"><span data-et-status-text></span></div>
        <button id="et-undo"></button><button id="et-reset"></button><button id="edit-tracks-save"></button>`});
    preview = stubTrackPreview((request) => {
        // The editor before this one posted the ids and one draft apart.
        request.presets ??= [
            ...request.preset_ids.map((id) => ({id, ...(request.track_recipe && Number(id) === request.draft_preset_id ? {recipe: request.track_recipe} : {})})),
            ...(request.track_recipe && !request.preset_ids.includes(String(request.draft_preset_id)) ? [{id: 0, recipe: request.track_recipe}] : []),
        ];
        requests.push(request);
        return answer(request);
    });
    createComboBox({
        container: document.getElementById("et-preset-combo"), registryId: "et-preset-combo", multiSelect: true, selectedValue: [], clearValue: "0",
        options: [{value: "0", label: "No Presets"}, {value: "1", label: "One"}, {value: "2", label: "Two"}, {value: "3", label: "Three"}, {value: "skip-2", label: "Skip"}],
    });
    // The dialog's own swap settles, which is where the editor takes up a new dialog.
    document.dispatchEvent(new Event("htmx:afterSettle"));
    await settle();
});

afterEach(() => {
    vi.useRealTimers();
    getCombobox("et-preset-combo")?.destroy();
    document.body.innerHTML = "";
    preview.restore();
});

const settle = () => vi.advanceTimersByTimeAsync(400);
const combo = () => getCombobox("et-preset-combo");
const row = (uid) => document.querySelector(`[data-track-uid="${uid}"]`);
const titleOf = (uid) => row(uid).querySelector('[data-field="title"]').value;
const isKept = (uid) => row(uid).querySelector('[data-field="keep"]').checked;
const order = (fileId) => Array.from(document.querySelectorAll(`[data-media-file-id="${fileId}"] .et-track`), (track) => track.dataset.trackUid);
const chips = () => Array.from(document.querySelectorAll(".et-active-presets__item"), (chip) => ({
    id: chip.dataset.presetId, label: chip.querySelector(".et-active-presets__name").textContent, badge: chip.querySelector(".badge")?.textContent ?? "",
}));
const badgeOf = (value) => combo().getOptions().find((option) => option.value === value)?.mark;
const undo = async () => {
    document.getElementById("et-undo").click();
    await settle();
};

async function choose(...ids) {
    combo().setValue(ids);
    await settle();
}

async function typeTitle(uid, value) {
    const input = row(uid).querySelector('[data-field="title"]');
    input.dispatchEvent(new Event("beforeinput", {bubbles: true}));
    input.value = value;
    input.dispatchEvent(new Event("input", {bubbles: true}));
    input.dispatchEvent(new Event("change", {bubbles: true}));
    await settle();
}

async function toggleKeep(uid) {
    const input = row(uid).querySelector('[data-field="keep"]');
    input.dispatchEvent(new Event("pointerdown", {bubbles: true}));
    input.checked = !input.checked;
    input.dispatchEvent(new Event("change", {bubbles: true}));
    await settle();
}

async function applyDraft(presetId, recipe, extra = {}) {
    document.dispatchEvent(new CustomEvent("track-preset-apply-draft", {detail: {presetId, recipe, draftKey: "", matchesSaved: false, ...extra}}));
    await settle();
}

async function saved(presetId, name, extra = {}) {
    document.dispatchEvent(new CustomEvent("track-preset-saved", {detail: {preset_id: presetId, preset_name: name, settings_saved: true, draft_key: "", ...extra}}));
    await settle();
}

async function drag(uid, targetUid) {
    const handle = row(uid).querySelector(".shared-builder-drag-handle");
    handle.dispatchEvent(new Event("dragstart", {bubbles: true, cancelable: true}));
    if (targetUid) {
        row(targetUid).dispatchEvent(Object.assign(new Event("dragover", {bubbles: true, cancelable: true}), {clientY: 100}));
        row(targetUid).dispatchEvent(new Event("drop", {bubbles: true, cancelable: true}));
    }
    document.body.dispatchEvent(new Event("dragend", {bubbles: true}));
    await settle();
}

describe("Undo beside a preset", () => {
    it("takes one step for one choice of a preset", async () => {
        await choose("2");
        expect(titleOf("f1-a")).toBe("Two");

        await undo();

        expect(titleOf("f1-a")).toBe("Alpha");
        expect(combo().getValue()).toEqual([]);
        expect(latestEditTracksUndo()).toBeNull();
        expect(document.getElementById("edit-tracks-root").dataset.previewDirty).not.toBe("1");
    });

    /** An Undo of a hand edit leaves the preset's own edits the preset's. */
    it("keeps a preset's edits out of the hand edits", async () => {
        await choose("1", "2");
        expect(isKept("f1-b")).toBe(false);
        await typeTitle("f1-a", "By hand");
        await undo();

        await choose("3");

        expect(isKept("f1-b")).toBe(true);
        expect(titleOf("f1-a")).toBe("Alpha");
    });

    it("keeps the hand edits a step was taken with", async () => {
        await typeTitle("f1-a", "By hand");
        await choose("2");
        await choose("2", "3");
        await undo();

        await choose("1");

        expect(titleOf("f1-a")).toBe("By hand");
    });

    it("takes back a removal a preset made, and Reset leaves nothing of it behind", async () => {
        await choose("1");
        document.getElementById("et-reset").click();
        await settle();
        expect(isKept("f1-b")).toBe(true);

        await choose("2");

        expect(isKept("f1-b")).toBe(true);
    });

    /** A step can be taken while a preview is on its way, before the rows show it. */
    it("compiles again after an Undo to presets the rows never showed", async () => {
        combo().setValue(["1"]);
        combo().setValue(["1", "2"]);
        await settle();
        await undo();

        expect(combo().getValue()).toEqual(["1"]);
        expect(document.getElementById("edit-tracks-root").dataset.previewDirty).toBe("0");
        expect(isKept("f1-b")).toBe(false);
        expect(titleOf("f1-a")).toBe("Alpha");
    });
});

describe("hand edits beside a preset", () => {
    it("keeps a hand edit of a file a preset skips", async () => {
        await typeTitle("f2-a", "By hand");
        await toggleKeep("f2-b");

        await choose("skip-2");

        expect(titleOf("f2-a")).toBe("By hand");
        expect(isKept("f2-b")).toBe(false);
        expect(launchPlan().plan.entries.map((entry) => entry.media_file_id)).toEqual([1, 2]);
    });

    it("leaves a file nobody reordered to its presets", async () => {
        await choose("3");
        expect(order(2)).toEqual(["f2-b", "f2-a"]);
        await drag("f1-a", "f1-b");

        await choose("2");

        expect(order(2)).toEqual(["f2-a", "f2-b"]);
    });

    it("records no order for a drag that dropped nowhere", async () => {
        await choose("3");
        await drag("f1-a");

        await choose("2");

        expect(order(1)).toEqual(["f1-a", "f1-b"]);
    });

    /** Preset 1 removes the track, and the track kept by hand carries nothing of preset 2. */
    it("keeps a track kept by hand against a preset without another preset's edits", async () => {
        effects[2] = (tracks) => tracks.map((track) => ({...track, flags: {...track.flags, forced: "on"}}));
        await choose("1");
        expect(isKept("f1-b")).toBe(false);
        await toggleKeep("f1-b");
        expect(isKept("f1-b")).toBe(true);

        await choose("2", "1");

        expect(isKept("f1-b")).toBe(true);
        expect(row("f1-b").querySelector('[data-field="forced"]').checked).toBe(false);
    });

    it("lets a preset remove a track whose trash was clicked twice, in the rows and in what Apply sends", async () => {
        await toggleKeep("f1-b");
        await toggleKeep("f1-b");
        expect(isKept("f1-b")).toBe(true);

        await choose("1");

        expect(isKept("f1-b")).toBe(false);
        expect(launchPlan().plan.entries.find((entry) => entry.media_file_id === 1).tracks.map((track) => track.uid)).toEqual(["f1-a"]);
    });
});

describe("a preset change a hand edit holds back", () => {
    const notice = (fileId) => document.querySelector(`[data-media-file-id="${fileId}"] [data-held-edits]`);

    it("is named above the file's tracks, with a button that lets the preset make it, which Undo takes back", async () => {
        await choose("1");
        await toggleKeep("f1-b");

        expect(notice(1).hidden).toBe(false);
        expect(Array.from(notice(1).querySelectorAll(".issue-region-item"), (item) => [
            item.querySelector(".issue-region-title")?.textContent ?? "",
            item.querySelector(".issue-region-message").textContent,
            item.querySelector("[data-held-apply]")?.textContent ?? "",
        ])).toEqual([
            ["", "Your edits keep the preset from changing this track.", "Let the Preset Change It"],
            ["A2 Beta", "The preset would remove this track.", ""],
        ]);
        expect(notice(2).hidden).toBe(true);

        notice(1).querySelector("[data-held-apply]").click();
        await settle();

        expect(isKept("f1-b")).toBe(false);
        expect(notice(1).hidden).toBe(true);
        expect(launchPlan().plan.entries.find((entry) => entry.media_file_id === 1).tracks.map((track) => track.uid)).toEqual(["f1-a"]);

        await undo();

        expect(isKept("f1-b")).toBe(true);
        expect(notice(1).hidden).toBe(false);
    });

    it("names a title the preset would set, and says nothing of a hand edit the preset agrees with", async () => {
        await choose("2");
        await typeTitle("f1-a", "By hand");

        expect(notice(1).querySelectorAll(".issue-region-item")[1].textContent).toContain("The preset would set its title to \u201cTwo\u201d.");

        await typeTitle("f1-a", "Two");

        expect(notice(1).hidden).toBe(true);
    });

    it("does not show for a trash clicked twice", async () => {
        await toggleKeep("f1-b");
        await toggleKeep("f1-b");
        await choose("1");

        expect(notice(1).hidden).toBe(true);
    });
});

describe("drafts from before a reload", () => {
    it("count on from a kept key, so a new preset never takes its place", () => {
        restoreDrafts(new Map([["unsaved:40", {recipe: {version: 2}, removesTracks: false}]]));

        expect(newUnsavedKey()).toBe("unsaved:41");
        restoreDrafts(undefined);
    });
});

describe("a preset applied unsaved", () => {
    it("stays applied when another preset is chosen, reordered, or removed", async () => {
        await choose("2");
        await applyDraft(2, {does: "draft"});
        expect(titleOf("f1-a")).toBe("Draft");
        expect(chips()).toEqual([{id: "2", label: "Two", badge: "Modified"}]);
        expect(badgeOf("2")).toBe("Modified");

        await choose("2", "3");
        expect(requests.at(-1).presets).toEqual([{id: 2, recipe: {does: "draft"}}, {id: 3}]);
        expect(titleOf("f1-a")).toBe("Draft");

        document.querySelector('[data-remove-preset-id="3"]').click();
        await settle();
        expect(titleOf("f1-a")).toBe("Draft");
        expect(chips()).toEqual([{id: "2", label: "Two", badge: "Modified"}]);
    });

    it("adds a saved preset that was not chosen, and Undo takes it out again", async () => {
        await choose("3");
        await applyDraft(2, {does: "draft"});
        expect(chips().map((chip) => chip.id)).toEqual(["3", "2"]);
        expect(requests.at(-1).presets).toEqual([{id: 3}, {id: 2, recipe: {does: "draft"}}]);

        await undo();

        expect(chips()).toEqual([{id: "3", label: "Three", badge: ""}]);
        expect(badgeOf("2")).toBeUndefined();
        expect(titleOf("f1-a")).toBe("Alpha");
        await choose("3", "2");
        expect(requests.at(-1).presets).toEqual([{id: 3}, {id: 2}]);
    });

    it("has no badge when the form matches the saved preset", async () => {
        await applyDraft(2, {does: "draft"});
        await applyDraft(2, {does: "2"}, {matchesSaved: true});

        expect(chips()).toEqual([{id: "2", label: "Two", badge: ""}]);
        expect(badgeOf("2")).toBeUndefined();
        expect(requests.at(-1).presets).toEqual([{id: 2}]);
        expect(titleOf("f1-a")).toBe("Two");
    });

    it("goes back to the saved version once its chip is removed and chosen again", async () => {
        await applyDraft(2, {does: "draft"});
        document.querySelector('[data-remove-preset-id="2"]').click();
        await settle();
        expect(badgeOf("2")).toBeUndefined();
        expect(titleOf("f1-a")).toBe("Alpha");

        await choose("2");

        expect(titleOf("f1-a")).toBe("Two");
    });

    it("gives a preset that was never saved a chip of its own", async () => {
        await choose("3");
        await applyDraft(0, {does: "fresh"}, {draftKey: "unsaved:1"});

        expect(chips()).toEqual([{id: "3", label: "Three", badge: ""}, {id: "unsaved:1", label: "Unsaved Preset", badge: ""}]);
        expect(requests.at(-1).presets).toEqual([{id: 3}, {id: 0, recipe: {does: "fresh"}}]);
        expect(titleOf("f1-a")).toBe("Fresh");

        document.querySelector('[data-remove-preset-id="unsaved:1"]').click();
        await settle();
        expect(chips().map((chip) => chip.id)).toEqual(["3"]);
        expect(combo().getOptions().some((option) => option.value === "unsaved:1")).toBe(false);
        expect(titleOf("f1-a")).toBe("Alpha");

        await undo();
        expect(chips().map((chip) => chip.label)).toEqual(["Three", "Unsaved Preset"]);
        expect(titleOf("f1-a")).toBe("Fresh");
    });

    it("posts what is applied with the plan", async () => {
        await choose("3");
        await applyDraft(0, {does: "fresh"}, {draftKey: "unsaved:1"});
        globalThis.fetch = vi.fn(async () => ({ok: true, status: 200, headers: new Headers({"content-type": "application/json"}), json: async () => ({ok: true, job: {job_id: 1}}), text: async () => '{"ok":true}'}));

        await submitEditTracks(document.getElementById("edit-tracks-save"));

        expect(JSON.parse(globalThis.fetch.mock.calls[0][1].body).presets).toEqual([{id: 3}, {id: 0, recipe: {does: "fresh"}}]);
    });
});

describe("a preset saved, renamed, or deleted while it is applied", () => {
    it("brings the tracks up to date and clears the badge", async () => {
        await choose("2");
        await applyDraft(2, {does: "draft"});
        effects[2] = setTitles("Saved");

        await saved(2, "Two");

        expect(requests.at(-1).presets).toEqual([{id: 2}]);
        expect(titleOf("f1-a")).toBe("Saved");
        expect(chips()).toEqual([{id: "2", label: "Two", badge: ""}]);
        expect(badgeOf("2")).toBeUndefined();
    });

    it("runs a saved preset again that was applied as saved before", async () => {
        await choose("2");
        effects[2] = setTitles("Newer");

        await saved(2, "Two");

        expect(titleOf("f1-a")).toBe("Newer");
    });

    it("turns the chip of a preset never saved into its chip", async () => {
        await applyDraft(0, {does: "fresh"}, {draftKey: "unsaved:1"});
        effects[42] = setTitles("Fresh");

        await saved(42, "Forty-Two", {draft_key: "unsaved:1"});

        expect(chips()).toEqual([{id: "42", label: "Forty-Two", badge: ""}]);
        expect(requests.at(-1).presets).toEqual([{id: 42}]);
    });

    it("keeps an unsaved version through a rename", async () => {
        await choose("2");
        await applyDraft(2, {does: "draft"});
        const before = requests.length;

        await saved(2, "Two Renamed", {settings_saved: false});

        expect(requests).toHaveLength(before);
        expect(chips()).toEqual([{id: "2", label: "Two Renamed", badge: "Modified"}]);
    });

    it("applies nothing on a save of a preset that is not applied", async () => {
        await saved(3, "Three");

        expect(requests).toEqual([]);
        expect(chips()).toEqual([]);
    });

    it("takes a deleted preset out of the picker, the chips, and the tracks", async () => {
        await choose("2", "3");

        document.dispatchEvent(new CustomEvent("track-preset-deleted", {detail: {preset_id: 2}}));
        await settle();

        expect(chips().map((chip) => chip.id)).toEqual(["3"]);
        expect(combo().getOptions().some((option) => option.value === "2")).toBe(false);
        expect(requests.at(-1).presets).toEqual([{id: 3}]);
        expect(titleOf("f1-a")).toBe("Alpha");
    });

    it("never brings a deleted preset back with Undo or Reset", async () => {
        await choose("2", "3");
        await applyDraft(2, {does: "draft"});
        document.dispatchEvent(new CustomEvent("track-preset-deleted", {detail: {preset_id: 2}}));
        await settle();

        for (let step = 0; step < 4; step += 1) {
            await undo();
            expect(combo().getValue()).not.toContain("2");
        }
    });

    it("keeps one chip for a preset through its first save and an Undo of it", async () => {
        await applyDraft(0, {does: "fresh"}, {draftKey: "unsaved:1"});
        effects[42] = setTitles("Saved");
        await saved(42, "Forty-Two", {draft_key: "unsaved:1"});
        await undo();

        expect(chips()).toEqual([{id: "42", label: "Forty-Two", badge: "Modified"}]);
        expect(titleOf("f1-a")).toBe("Fresh");
    });
});
