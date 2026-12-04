/**
 * Edit Tracks: the question Apply Edits asks before it removes tracks, the removed tracks count,
 * and the Removes Tracks badge of the chips and the picker.
 *
 * Mirrors: web/assets/js/app/track-editor.js, web/assets/js/app/track-editor-presets.js
 */
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/confirm", () => ({confirmDialog: vi.fn(async () => true), confirmAsk: vi.fn()}));

import {confirmDialog} from "app/confirm";
import {createComboBox, getCombobox} from "app/combobox";
import {plannedRemovals, submitEditTracks} from "app/track-editor";
import {stubTrackPreview} from "./support/track-preview-stub.js";
import {mountDialog} from "./support/edit-tracks-dialog.js";

/** @type {ReturnType<typeof stubTrackPreview>} */
let preview;

/** Answers every request but the previews. @type {import("vitest").Mock} */
let server;

const FLAGS = ["default", "forced", "enabled", "hearing_impaired", "visual_impaired", "commentary", "original"];
const TYPES = [["v", "video"], ["a", "audio"], ["b", "audio"], ["c", "text"], ["d", "text"]];

/** The tracks each preset removes, by preset id or by the recipe's `does`. @type {Record<string, string[]>} */
const removes = {1: ["b", "d"], 2: [], draft: ["c", "d"]};

function trackRow(id, uid, type) {
    const flags = FLAGS.map((flag) => `<input type="checkbox" data-field="${flag}" data-source-state="off">`).join("");
    return `<div class="et-track" data-track-id="${id}" data-track-uid="${uid}" data-track-type="${type}">
        <span class="et-status"><label class="et-keep et-drop"><input type="checkbox" data-field="keep" checked></label></span>
        <input type="text" data-field="language" value="en" data-original-language="en">
        <input type="text" data-field="title" value="" data-original-title="">
        <span class="et-track-label"></span>${flags}</div>`;
}

function fileHtml(id) {
    return `<div class="et-file" data-supported="1" data-media-file-id="${id}" data-path="${id}.mkv" data-container="mkv">
        <div class="et-tracks">${TYPES.map(([name, type], index) => trackRow(index, `f${id}-${name}`, type)).join("")}</div></div>`;
}

function answer(request) {
    const names = request.presets.map((preset) => preset.recipe?.does ?? String(preset.id));
    const gone = names.flatMap((name) => removes[name] ?? []);
    const skipped = names.includes("5") ? [{media_file_id: 2, reason: "Skipped."}] : [];
    return {
        plan: {version: 2, entries: request.file_ids.map(Number).filter((id) => !skipped.some((skip) => skip.media_file_id === id)).map((id) => ({
            media_file_id: id, path: `${id}.mkv`, container: "mkv",
            tracks: TYPES.map(([name, type], index) => ({
                source_stream_order: index, uid: `f${id}-${name}`, stream_kind: type, language_edit: null,
                title_edit: {operation: "leave", value: null}, flags: Object.fromEntries(FLAGS.map((flag) => [flag, "leave"])),
            })).filter((track) => !gone.some((name) => track.uid.endsWith(name))),
        }))},
        issues: [], skipped,
    };
}

const settle = () => vi.advanceTimersByTimeAsync(400);
const save = () => document.getElementById("edit-tracks-save");
const launches = () => server.mock.calls.filter(([url]) => String(url) === "/partials/ctx-dialog/edit-tracks");
const chipBadges = () => Array.from(document.querySelectorAll(".et-active-presets__item .badge"), (badge) => badge.textContent);
const option = (value) => getCombobox("et-preset-combo").getOptions().find((candidate) => candidate.value === value);

async function choose(...ids) {
    getCombobox("et-preset-combo").setValue(ids);
    await settle();
}

async function applyDraft(recipe, detail = {}) {
    document.dispatchEvent(new CustomEvent("track-preset-apply-draft", {detail: {recipe, presetId: 0, draftKey: "unsaved:7", matchesSaved: false, removesTracks: true, ...detail}}));
    await settle();
}

async function drop(uid) {
    const input = document.querySelector(`[data-track-uid="${uid}"] [data-field="keep"]`);
    input.dispatchEvent(new Event("pointerdown", {bubbles: true}));
    input.checked = false;
    input.dispatchEvent(new Event("change", {bubbles: true}));
    await settle();
}

beforeEach(async () => {
    vi.useFakeTimers();
    confirmDialog.mockReset().mockResolvedValue(true);
    globalThis.fetch = server = vi.fn(async () => new Response(JSON.stringify({ok: true, job: {job_id: 1}}), {status: 200, headers: {"Content-Type": "application/json"}}));
    document.body.innerHTML = "";
    mountDialog(fileHtml(1) + fileHtml(2), {outside: `
        <div id="et-preset-combo"></div>
        <div id="et-active-presets" data-preset-labels='{"1":"One","2":"Two","5":"Skip"}'></div>
        <div id="edit-tracks-preview"></div>
        <div id="edit-tracks-status"><span data-et-status-text></span></div>
        <span id="et-removed-tracks-count"></span>
        <button id="et-undo"></button><button id="et-reset"></button><button id="edit-tracks-save"></button>`});
    preview = stubTrackPreview(answer);
    createComboBox({
        container: document.getElementById("et-preset-combo"), registryId: "et-preset-combo", multiSelect: true, selectedValue: [], clearValue: "0",
        options: [{value: "0", label: "No Presets"}, {value: "1", label: "One", badge: "Removes Tracks", badgeTone: "warning"}, {value: "2", label: "Two"}, {value: "5", label: "Skip"}],
    });
    document.dispatchEvent(new Event("htmx:afterSettle"));
    await settle();
});

afterEach(() => {
    vi.useRealTimers();
    getCombobox("et-preset-combo")?.destroy();
    document.body.innerHTML = "";
    preview.restore();
});

describe("Apply Edits on edits that remove tracks", () => {
    it("says how many tracks of how many files, which kinds, and what cannot be undone", async () => {
        await choose("1");
        await submitEditTracks(save());

        expect(confirmDialog).toHaveBeenCalledOnce();
        const asked = confirmDialog.mock.calls[0][0];
        expect(asked.title).toBe("Remove Tracks");
        expect(asked.message).toBe("This removes 4 tracks of 2 files: 2 audio tracks and 2 subtitles.");
        expect(asked.detail).toContain("cannot be brought back");
        expect([asked.variant, asked.okLabel, asked.initialFocus]).toEqual(["danger", "Remove Tracks", "cancel"]);
        expect(launches()).toHaveLength(1);
    });

    it("asks about edits by hand in a hidden file first, and about the removed tracks after a yes", async () => {
        document.body.insertAdjacentHTML("beforeend", '<input id="et-file-search" type="search"><input id="et-supported-only" type="checkbox">');
        await drop("f1-d");
        await drop("f2-d");
        document.getElementById("et-file-search").value = "2.mkv";
        document.getElementById("et-file-search").dispatchEvent(new Event("input", {bubbles: true}));
        await settle();

        confirmDialog.mockResolvedValueOnce(false);
        await submitEditTracks(save());
        expect(confirmDialog.mock.calls.map(([asked]) => asked.title)).toEqual(["Apply without hidden files?"]);

        await submitEditTracks(save());
        expect(confirmDialog.mock.calls.slice(1).map(([asked]) => asked.title)).toEqual(["Apply without hidden files?", "Remove Tracks"]);
        expect(confirmDialog.mock.calls[2][0].message).toBe("This removes 1 track of 1 file: 1 subtitle.");
        expect(launches()).toHaveLength(1);
    });

    it("launches nothing while the answer is no", async () => {
        confirmDialog.mockResolvedValue(false);
        await choose("1");
        await submitEditTracks(save());

        expect(launches()).toHaveLength(0);
    });

    it("asks the same for one track removed by hand", async () => {
        await drop("f1-d");
        await submitEditTracks(save());
        expect(confirmDialog.mock.calls[0][0].message).toBe("This removes 1 track of 1 file: 1 subtitle.");
    });

    it("asks the same for an unsaved preset over a track removed by hand", async () => {
        await drop("f1-d");
        await applyDraft({does: "draft"});
        await submitEditTracks(save());
        expect(confirmDialog.mock.calls[0][0].message).toBe("This removes 4 tracks of 2 files: 4 subtitles.");
    });

    it("asks nothing when no track is removed", async () => {
        const title = document.querySelector('[data-track-uid="f1-a"] [data-field="title"]');
        title.value = "English";
        title.dispatchEvent(new Event("input", {bubbles: true}));
        await settle();
        await submitEditTracks(save());

        expect(confirmDialog).not.toHaveBeenCalled();
        expect(launches()).toHaveLength(1);
    });

    it("counts only the files the launch writes", async () => {
        await choose("1", "5");
        await submitEditTracks(save());

        expect(confirmDialog.mock.calls[0][0].message).toBe("This removes 2 tracks of 1 file: 1 audio track and 1 subtitle.");
        expect(plannedRemovals(document.getElementById("edit-tracks-root"), {entries: []})).toEqual({tracks: 0, files: 0, kinds: {}});
    });

    it("asks once while the question is up", async () => {
        let answered;
        confirmDialog.mockImplementation(() => new Promise((resolve) => {
            answered = resolve;
        }));
        await choose("1");
        const first = submitEditTracks(save());
        await submitEditTracks(save());
        answered(false);
        await first;

        expect(confirmDialog).toHaveBeenCalledOnce();
    });
});

describe("the removed tracks of Edit Tracks", () => {
    it("are counted in the footer and marked on the row", async () => {
        const count = document.getElementById("et-removed-tracks-count");
        expect(count.textContent).toBe("0 removed tracks");
        await choose("1");

        expect([count.textContent, count.classList.contains("badge--danger")]).toEqual(["4 removed tracks", true]);
        expect(document.querySelector('[data-track-uid="f1-b"]').classList.contains("is-removed")).toBe(true);
        await choose();
        expect([count.textContent, count.classList.contains("badge--danger")]).toEqual(["0 removed tracks", false]);
    });
});

describe("the Removes Tracks badge", () => {
    it("shows on the chip of a preset that removes tracks, and on no other", async () => {
        await choose("2", "1");

        expect(chipBadges()).toEqual(["Removes Tracks"]);
        expect(document.querySelector('[data-preset-id="1"] .badge')).not.toBeNull();
    });

    it("follows the version that is applied, and the one that is saved", async () => {
        await choose("2");
        await applyDraft({does: "draft"}, {presetId: 2});
        expect(chipBadges()).toEqual(["Modified", "Removes Tracks"]);
        expect([option("2").mark, option("2").badge]).toEqual(["Modified", "Removes Tracks"]);

        document.dispatchEvent(new CustomEvent("track-preset-saved", {detail: {preset_id: 2, preset_name: "Two", settings_saved: true, draft_key: "", removes_tracks: false}}));
        await settle();
        expect(chipBadges()).toEqual([]);
        expect([option("2").mark, option("2").badge]).toEqual([undefined, undefined]);
    });

    it("stays through a rename and comes with a new preset", async () => {
        document.dispatchEvent(new CustomEvent("track-preset-saved", {detail: {preset_id: 1, preset_name: "Uno", settings_saved: false, draft_key: "", removes_tracks: null}}));
        document.dispatchEvent(new CustomEvent("track-preset-saved", {detail: {preset_id: 9, preset_name: "Nine", settings_saved: false, draft_key: "", removes_tracks: true}}));
        await settle();

        expect([option("1").label, option("1").badge]).toEqual(["Uno", "Removes Tracks"]);
        expect([option("9").label, option("9").badge]).toEqual(["Nine", "Removes Tracks"]);
    });

    it("shows on a preset that was never saved", async () => {
        await applyDraft({does: "draft"});

        expect(chipBadges()).toEqual(["Removes Tracks"]);
        expect(option("unsaved:7").badge).toBe("Removes Tracks");
    });
});
