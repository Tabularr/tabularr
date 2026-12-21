/**
 * A step of Edit Subtitles that holds unsaved edits asks before the dialog closes, and Escape in
 * one of its text boxes leaves the box rather than closing the dialog.
 *
 * Mirrors: web/assets/js/app/subtitle-step-table.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

const confirmDialog = vi.fn();
vi.mock("app/confirm", () => ({confirmDialog: (/** @type {unknown} */ options) => confirmDialog(options)}));

/** @type {typeof import("app/subtitle-step-table")} */
let table;
/** @type {typeof import("app/escape-layers")} */
let layers;

beforeEach(async () => {
    vi.resetModules();
    confirmDialog.mockReset();
    document.body.innerHTML = "";
    layers = await import("app/escape-layers");
    table = await import("app/subtitle-step-table");
});

afterEach(() => {
    layers.resetEscapeLayersForTests();
    layers.uninstallEscapeLayersForTests();
});

/** Presses Escape where focus is, as a real keypress arrives. */
function pressEscape() {
    const target = document.activeElement instanceof HTMLElement ? document.activeElement : document.body;
    target.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}));
}

describe("unsaved edits of a step", () => {
    it("counts a choice, a pencil edit, an undone change, and an Edit step's cues, and nothing outside a step", () => {
        table.beginStep("clean", ["a"]);
        expect(table.hasUnsavedEdits()).toBe(false);
        table.setChoice("a", "1000:x", "keep");
        expect(table.hasUnsavedEdits()).toBe(true);
        table.setChoice("a", "1000:x", "");
        table.setEdit("a", "1000:x", "Hello.");
        expect(table.hasUnsavedEdits()).toBe(true);
        table.setEdit("a", "1000:x", "");
        table.setUndone("a", ["1000:x"], true);
        expect(table.hasUnsavedEdits()).toBe(true);
        table.setUndone("a", ["1000:x"], false);
        table.setCues("a", [{start: 0, end: 1000, text: "Hi.", from: ""}]);
        expect(table.hasUnsavedEdits()).toBe(true);
        table.endStep();
        expect(table.hasUnsavedEdits()).toBe(false);
    });

    it("closes at once with nothing unsaved, and asks with Discard Edits and Keep Editing otherwise", async () => {
        table.beginStep("fix", ["a"]);
        await expect(table.discardEditsBeforeClose()).resolves.toBe(true);
        expect(confirmDialog).not.toHaveBeenCalled();

        table.setUndone("a", ["1000:x"], true);
        confirmDialog.mockResolvedValueOnce(false);
        await expect(table.discardEditsBeforeClose()).resolves.toBe(false);
        expect(confirmDialog).toHaveBeenCalledWith(expect.objectContaining({okLabel: "Discard Edits", cancelLabel: "Keep Editing"}));
        expect(table.hasUnsavedEdits()).toBe(true);

        confirmDialog.mockResolvedValueOnce(true);
        await expect(table.discardEditsBeforeClose()).resolves.toBe(true);
    });
});

describe("Back on a step", () => {
    it("goes back at once with nothing unsaved, and asks before it drops unsaved edits", async () => {
        /** @type {string[]} */
        const left = [];
        table.beginStep("edit", ["a"]);
        await table.leaveStepAsking(() => left.push("back"));
        expect(left).toEqual(["back"]);
        expect(confirmDialog).not.toHaveBeenCalled();

        table.beginStep("edit", ["a"]);
        table.setCues("a", [{start: 0, end: 1000, text: "Hi.", from: ""}]);
        confirmDialog.mockResolvedValueOnce(false);
        await table.leaveStepAsking(() => left.push("back"));
        expect(left).toEqual(["back"]);
        expect(confirmDialog).toHaveBeenCalledWith(expect.objectContaining({
            title: "Discard your edits?",
            message: "Going back discards the edits you have not saved.",
            okLabel: "Discard Edits",
            cancelLabel: "Keep Editing",
        }));
        expect(table.hasUnsavedEdits()).toBe(true);

        confirmDialog.mockResolvedValueOnce(true);
        await table.leaveStepAsking(() => left.push("back"));
        expect(left).toEqual(["back", "back"]);
    });
});

describe("Escape in a text box of the dialog", () => {
    /** @returns {{root: HTMLElement, closed: string[]}} */
    function dialog() {
        document.body.innerHTML = '<div class="modal-backdrop"><div class="modal-content" id="subtitle-manager">'
            + '<button type="button" data-action="ctx.dismiss">Close</button>'
            + '<input type="text" data-edit-find>'
            + '<table><tbody><tr data-edit-row="0"><td><button type="button" class="sm-edit-play">1</button></td>'
            + '<td><input type="text" data-edit-field="start"></td></tr></tbody></table>'
            + "</div></div>";
        const root = /** @type {HTMLElement} */ (document.getElementById("subtitle-manager"));
        /** @type {string[]} */
        const closed = [];
        root.querySelector('[data-action="ctx.dismiss"]')?.addEventListener("click", () => closed.push("closed"));
        layers.pushLayer({element: root.closest(".modal-backdrop"), dismiss: () => closed.push("closed")});
        table.leaveTextBoxesOnEscape(root);
        return {root, closed};
    }

    it("leaves the find box and keeps the dialog open", () => {
        const {root, closed} = dialog();
        const find = /** @type {HTMLInputElement} */ (root.querySelector("[data-edit-find]"));
        find.focus();
        find.value = "harbor";
        pressEscape();
        expect(closed).toEqual([]);
        expect(document.activeElement).not.toBe(find);
        expect(root.contains(document.activeElement)).toBe(true);
        expect(find.value).toBe("harbor");
        pressEscape();
        expect(closed).toEqual(["closed"]);
    });

    it("cancels a cue's typing, puts the time back, and moves to the cue's play button", () => {
        const {root, closed} = dialog();
        const start = /** @type {HTMLInputElement} */ (root.querySelector('[data-edit-field="start"]'));
        start.defaultValue = "0:00:01.000";
        start.value = "0:00:01.000";
        start.focus();
        start.value = "soon";
        /** @type {string[]} */
        const measured = [];
        root.addEventListener("input", () => measured.push(start.value));
        pressEscape();
        expect(closed).toEqual([]);
        expect(start.value).toBe("0:00:01.000");
        // The row's measures follow what the box holds, so they are asked for again.
        expect(measured).toEqual(["0:00:01.000"]);
        expect(document.activeElement).toBe(root.querySelector(".sm-edit-play"));
    });

    it("leaves a box inside a surface that has its own layer to that layer", () => {
        const {root, closed} = dialog();
        const editor = document.createElement("div");
        const text = document.createElement("textarea");
        editor.append(text);
        root.append(editor);
        /** @type {string[]} */
        const canceled = [];
        layers.pushLayer({element: editor, dismiss: () => canceled.push("canceled")});
        text.focus();
        pressEscape();
        expect(canceled).toEqual(["canceled"]);
        expect(closed).toEqual([]);
    });
});

describe("the edits a save was asked for", () => {
    const cues = [{start: 0, end: 1000, text: "Hi.", from: "0:Hello."}];
    const video = "embedded:9:uid:77";
    const file = "external:9:/tv/Show/E01.en.srt";
    const waiting = "staged:12:4:track:0";

    /** Edits the three subtitles and saves them in two runs, a file in one and the videos in the other. */
    function save() {
        table.beginStep("edit", [video, file, waiting]);
        [video, file, waiting].forEach((key) => table.setCues(key, cues));
        table.setFingerprint(file, {size: 5, mtime: 6});
        const unsaved = table.keepEdits([
            {kind: "external", sources: [file], job: {job_id: 71}},
            {kind: "embedded", sources: [video, waiting], job: {job_id: 72}},
        ]);
        table.endStep();
        return unsaved;
    }

    it("come back in the next Edit step for each file the run did not write, with what was read of it", () => {
        expect(save()).toBe(0);
        table.beginStep("edit", [video, file, waiting]);
        expect(table.restoreEdits()).toBe(0);

        expect(table.settleEdits("71", [])).toBe(1);
        expect(table.settleEdits("72", [{id: 9, path: "/tv/Show/E01.mkv"}])).toBe(1);
        expect(table.restoreEdits()).toBe(2);
        expect(table.cuesOf(file)).toEqual(cues);
        expect(table.cuesOf(waiting)).toEqual(cues);
        expect(table.cuesOf(video)).toBeNull();
        expect(table.applySources().find((source) => source.key === file)?.fingerprint).toEqual({size: 5, mtime: 6});
        expect(table.restoreEdits()).toBe(0);
    });

    it("are forgotten once the run wrote as many files as it was given, whatever it calls them", () => {
        save();
        expect(table.settleEdits("71", [{id: 30, path: "/tv/Show/E01.eng.srt"}])).toBe(0);
        expect(table.settleEdits("72", [{id: 9, path: "/a"}, {id: 40, path: "/b"}])).toBe(0);
        table.beginStep("edit", [video, file, waiting]);
        expect(table.restoreEdits()).toBe(0);
    });

    it("follow their subtitle into the video the run wrote, which has another ID", () => {
        table.beginStep("edit", [video]);
        table.setCues(video, cues);
        table.keepEdits([{kind: "embedded", sources: [video], job: null}]);
        expect(table.unsavedKeys()).toEqual([video]);
        table.renameSources({[video]: "embedded:80:uid:77"});
        table.beginStep("edit", ["embedded:80:uid:77"]);

        expect(table.restoreEdits()).toBe(1);
        expect(table.cuesOf("embedded:80:uid:77")).toEqual(cues);
    });

    it("are kept at once where no run was started for them", () => {
        table.beginStep("edit", [video, file]);
        table.setCues(video, cues);
        table.setCues(file, cues);
        expect(table.keepEdits([{kind: "external", sources: [file], job: null}, {kind: "embedded", sources: [video], job: {job_id: 72}}])).toBe(1);
        table.beginStep("edit", [file]);
        expect(table.restoreEdits()).toBe(1);
        expect(table.cuesOf(file)).toEqual(cues);
    });
});
