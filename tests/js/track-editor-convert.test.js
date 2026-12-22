/**
 * Edit Tracks: the check that lets Apply convert videos whose container cannot hold their edits,
 * and the question Apply asks while it is off.
 *
 * Mirrors: web/assets/js/app/track-editor.js, web/assets/js/app/convert-to-mkv.js
 */
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/confirm", () => ({confirmDialog: vi.fn(async () => true), confirmAsk: vi.fn()}));

import {confirmAsk, confirmDialog} from "app/confirm";
import {askToConvert} from "app/convert-to-mkv";
import {formatCounts} from "app/track-editor-model";
import {renderPreviewIssues, submitEditTracks} from "app/track-editor";
import {appState} from "app/state";
import {mountDialog} from "./support/edit-tracks-dialog.js";

/** Answers every request. @type {import("vitest").Mock} */
let server;

const FLAGS = ["default", "forced", "enabled", "hearing_impaired", "visual_impaired", "commentary", "original"];

function trackRow(id, uid, type) {
    const flags = FLAGS.map((flag) => `<input type="checkbox" data-field="${flag}" data-source-state="${flag === "default" ? "on" : "off"}">`).join("");
    return `<div class="et-track" data-track-id="${id}" data-track-uid="${uid}" data-track-type="${type}">
        <span class="et-status"><label class="et-keep et-drop"><input type="checkbox" data-field="keep" checked></label></span>
        <input type="text" data-field="language" value="en" data-original-language="en">
        <input type="text" data-field="title" value="" data-original-title="">
        <span class="et-track-label"></span>${flags}</div>`;
}


function fileHtml(id, container) {
    const converts = ["mkv", "mp4", "m4v", "mov"].includes(container) ? "0" : "1";
    return `<div class="et-file" data-supported="1" data-converts="${converts}" data-media-file-id="${id}" data-path="${id}.${container}" data-container="${container}">
        <div class="et-tracks">${trackRow(0, `f${id}-v`, "video")}${trackRow(1, `f${id}-a`, "audio")}</div></div>`;
}

const settle = () => vi.advanceTimersByTimeAsync(400);
const box = () => document.getElementById("et-convert-check");
const row = () => document.getElementById("et-convert");
const launched = () => server.mock.calls.filter(([url]) => String(url) === "/partials/ctx-dialog/edit-tracks").map(([, request]) => JSON.parse(request.body));

async function editLanguage(uid, value = "no") {
    const input = document.querySelector(`[data-track-uid="${uid}"] [data-field="language"]`);
    input.value = value;
    input.dispatchEvent(new Event("input", {bubbles: true}));
    input.dispatchEvent(new Event("change", {bubbles: true}));
    await settle();
}

async function clickFlag(uid, flag) {
    document.querySelector(`[data-track-uid="${uid}"] [data-field="${flag}"]`).click();
    await settle();
}

async function open(...files) {
    mountDialog(files.map(([id, container]) => fileHtml(id, container)).join(""), {outside: `
        <div id="edit-tracks-preview"></div>
        <div id="et-convert" hidden><input type="checkbox" id="et-convert-check"><span id="et-convert-count"></span></div>
        <div id="edit-tracks-status"><span data-et-status-text></span></div>
        <button id="edit-tracks-save"></button>`});
    document.dispatchEvent(new Event("htmx:afterSettle"));
    await settle();
}

beforeEach(() => {
    vi.useFakeTimers();
    confirmDialog.mockReset().mockResolvedValue(true);
    confirmAsk.mockReset();
    document.body.innerHTML = "";
    globalThis.fetch = server = vi.fn(async () => new Response(JSON.stringify({ok: true, job: {job_id: 1}}), {status: 200, headers: {"Content-Type": "application/json"}}));
});

afterEach(() => {
    vi.useRealTimers();
    document.body.innerHTML = "";
});

describe("Convert Unsupported Videos to MKV in Edit Tracks", () => {
    it("shows the check, off, only while a video needs it, with the formats and the counts", async () => {
        await open([1, "mkv"]);
        expect(row().hidden).toBe(true);

        document.body.innerHTML = "";
        await open([1, "mkv"], [2, "avi"], [3, "webm"], [4, "avi"]);
        expect(row().hidden).toBe(false);
        expect(box().checked).toBe(false);
        expect(document.getElementById("et-convert-count").textContent).toBe("For 2 AVI and 1 WebM");
    });

    it("sends the option and asks nothing with the check on, and leaves out a video with no edit", async () => {
        await open([1, "mkv"], [2, "avi"], [3, "webm"]);
        await editLanguage("f2-a");
        box().checked = true;

        await submitEditTracks(document.getElementById("edit-tracks-save"));

        expect(confirmAsk).not.toHaveBeenCalled();
        expect(launched()[0].convert_to_mkv).toBe(true);
        expect(launched()[0].plan.entries.map((entry) => entry.media_file_id)).toEqual([1, 2]);
    });

    it("asks with the check off, and going back launches nothing and keeps the edit", async () => {
        await open([2, "avi"]);
        await editLanguage("f2-a");
        confirmAsk.mockResolvedValue({choice: "cancel"});

        await submitEditTracks(document.getElementById("edit-tracks-save"));

        const asked = confirmAsk.mock.calls[0][0];
        expect(asked.message).toBe("This video is in the AVI format, which cannot hold these edits. Tabularr converts it to MKV without encoding the video or the audio again.");
        expect(asked.detail).toBe("The original file goes to the trash.");
        expect(asked.altOk).toBeUndefined();
        expect(launched()).toEqual([]);
        expect(box().checked).toBe(false);
        expect(document.querySelector('[data-track-uid="f2-a"] [data-field="language"]').value).toBe("no");
    });

    it("turns the check on and launches when the person goes on", async () => {
        await open([2, "avi"]);
        await editLanguage("f2-a");
        confirmAsk.mockResolvedValue({choice: "ok"});

        await submitEditTracks(document.getElementById("edit-tracks-save"));

        expect(launched()[0].convert_to_mkv).toBe(true);
    });

    it("offers to edit only the other files, and converts nothing then", async () => {
        await open([1, "mkv"], [2, "avi"]);
        await editLanguage("f1-a");
        await editLanguage("f2-a");
        confirmAsk.mockResolvedValue({choice: "alt"});

        await submitEditTracks(document.getElementById("edit-tracks-save"));

        expect(confirmAsk.mock.calls[0][0].altOk).toEqual({label: "Edit Only the Other Files"});
        expect(launched()[0].convert_to_mkv).toBe(false);
        expect(launched()[0].plan.entries.map((entry) => entry.media_file_id)).toEqual([1]);
    });

    it("asks for an MP4 only when the edit does not fit one", async () => {
        await open([5, "mp4"]);
        await editLanguage("f5-a");
        expect(row().hidden).toBe(true);

        await clickFlag("f5-a", "default");
        expect(row().hidden).toBe(false);
        expect(document.getElementById("edit-tracks-save").disabled).toBe(false);
        confirmAsk.mockResolvedValue({choice: "cancel"});
        await submitEditTracks(document.getElementById("edit-tracks-save"));
        expect(confirmAsk).toHaveBeenCalledOnce();
    });
});

describe("A MOV in Edit Tracks", () => {
    beforeEach(() => {
        appState.editedByFfmpeg = ["mp4", "m4v", "mov"];
        appState.movTrackLimits = {containers: ["mov"], held: ["de", "deu", "en", "eng", "ger"], unheld: {zu: "the language Zulu"}, flags: {commentary: "the Commentary flag"},
            family: ["mp4", "m4v", "mov"], familyFlags: {original: "the Original flag"}, files: {mp4: "An MP4 file", m4v: "An M4V file", mov: "A MOV file"}};
    });

    afterEach(() => {
        appState.editedByFfmpeg = [];
        appState.movTrackLimits = {containers: [], held: [], unheld: {}, flags: {}, family: [], familyFlags: {}, files: {}};
    });

    it("is edited in its own container while it holds the edit", async () => {
        await open([6, "mov"]);
        await editLanguage("f6-a", "de");

        expect(row().hidden).toBe(true);
        renderPreviewIssues(document.getElementById("edit-tracks-root"), {issues: []});
        expect([...document.querySelectorAll(".issue-region-message")].map((line) => line.textContent)).toEqual([]);
    });

    it("needs the conversion for a language QuickTime's table does not hold, and asks with the check off", async () => {
        await open([6, "mov"]);
        await editLanguage("f6-a", "zu");

        expect(row().hidden).toBe(false);
        expect(document.getElementById("et-convert-count").textContent).toBe("For 1 MOV");
        confirmAsk.mockResolvedValue({choice: "cancel"});
        await submitEditTracks(document.getElementById("edit-tracks-save"));
        expect(confirmAsk).toHaveBeenCalledOnce();
        expect(launched()).toEqual([]);
    });

    it("needs the conversion for a Commentary flag", async () => {
        await open([6, "mov"]);
        await clickFlag("f6-a", "commentary");

        expect(row().hidden).toBe(false);
    });

    it("needs the conversion for an Original flag in an MP4, an M4V, and a MOV alike, and counts each", async () => {
        await open([6, "mov"], [7, "mp4"], [8, "m4v"], [9, "mkv"]);
        for (const id of [6, 7, 8, 9]) {
            await clickFlag(`f${id}-a`, "original");
        }

        expect(row().hidden).toBe(false);
        expect(document.getElementById("et-convert-count").textContent).toBe("For 1 MOV, 1 MP4, and 1 M4V");
        renderPreviewIssues(document.getElementById("edit-tracks-root"), {issues: []});
        expect([...document.querySelectorAll(".issue-region-message")].map((line) => line.textContent).sort()).toEqual([
            "A MOV file cannot hold this edit, because it cannot hold the Original flag. Turn on Convert Unsupported Videos to MKV to edit it.",
            "An M4V file cannot hold this edit, because it cannot hold the Original flag. Turn on Convert Unsupported Videos to MKV to edit it.",
            "An MP4 file cannot hold this edit, because it cannot hold the Original flag. Turn on Convert Unsupported Videos to MKV to edit it.",
        ]);
    });
});

describe("The conversion question", () => {
    it("names the formats of several videos and where the originals stay while output is staged", async () => {
        confirmAsk.mockResolvedValue({choice: "ok"});

        await expect(askToConvert({containers: ["mov", "avi", "avi"], cannot: ["cannot be embedded into", "cannot be embedded into"], staged: true})).resolves.toBe("convert");

        const asked = confirmAsk.mock.calls[0][0];
        expect(asked.message).toBe("3 videos are in a format that cannot be embedded into: 1 MOV and 2 AVI. Tabularr converts them to MKV without encoding the video or the audio again.");
        expect(asked.detail).toBe("The original files stay in their place until you accept the new files in Staged Files, and then they go to the trash.");
        expect([asked.okLabel, asked.cancelLabel]).toEqual(["Convert to MKV", "Go Back"]);
    });

    it("counts each format once", () => {
        expect(formatCounts(["webm"])).toBe("1 WebM");
        expect(formatCounts(["avi", "mov", "avi", "mp4"])).toBe("2 AVI, 1 MOV, and 1 MP4");
    });
});
