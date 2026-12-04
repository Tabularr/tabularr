/**
 * Edit Tracks. Whole-editor snapshots behind Undo and Reset.
 *
 * Mirrors: web/assets/js/app/track-editor-history.js
 *
 * A snapshot is restored through the rows' own controls so the row listeners
 * stay wired, which means the interesting assertions are about events
 * which ones fire, how many, and in what order. As much as about values.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {any} */ let history;
/** @type {any} */ let combobox;
/** @type {any} */ let model;
/** @type {any} */ let fixture;

/**
 * The module's own module-scope state (undo stack, baseline root) has to start
 * clean per test, so each one gets a fresh module graph, the dialog fixture with it.
 */
async function loadHistory() {
    vi.resetModules();
    document.body.innerHTML = "";
    combobox = await import("app/combobox");
    history = await import("app/track-editor-history");
    model = await import("app/track-editor-model");
    fixture = await import("./support/edit-tracks-dialog.js");
}

/** Mount the editor on one file, id 7, and inflate the preset combobox, as the modal does. */
function mount(tracks, {preview = true} = {}) {
    document.body.innerHTML = "";
    const root = fixture.mountDialog([fixture.fileView({id: 7, tracks: tracks.map(({uid, id = uid, type = "audio", language = "eng", title = ""}) =>
        fixture.trackView({id, uid, type, language, title}))})], {outside: `
      <div id="et-preset-combo"></div>
      ${preview ? '<div id="edit-tracks-preview"></div><span id="et-preview-state"></span>' : ""}
      <button id="et-undo" disabled></button>`});

    combobox.createComboBox({
        container: document.getElementById("et-preset-combo"),
        options: [{value: "0", label: "None"}, {value: "7", label: "Anime"}, {value: "9", label: "Commentary"}],
        selectedValue: [],
        multiSelect: true,
        registryId: "et-preset-combo",
    });
    return root;
}

/** The record of a track of the open dialog. @param {string} uid */
const t = (uid) => model.modelFiles().flatMap((file) => file.tracks).find((track) => track.uid === uid);
const trackOrder = () => model.fileById("7").tracks.map((track) => track.uid);

beforeEach(async () => {
    await loadHistory();
});

afterEach(() => {
    vi.clearAllMocks();
});

describe("taking a snapshot", () => {
    it("records each track's values, flag decisions and policy", () => {
        const root = mount([{uid: "a1", language: "eng", title: "Commentary"}]);
        t("a1").flags.forced.decision = "on";
        t("a1").titlePolicy = "append";

        const snapshot = history.snapshotFiles(root);

        expect(snapshot).toHaveLength(1);
        expect(snapshot[0].tracks[0]).toMatchObject({
            uid: "a1", keep: true, language: "eng", title: "Commentary", policy: "append",
        });
        expect(snapshot[0].tracks[0].flags.forced).toEqual({decision: "on"});
        expect(snapshot[0].tracks[0].flags.default).toEqual({decision: "leave"});
    });

    it("covers every file, including the ones the list has not drawn", () => {
        document.body.innerHTML = "";
        const root = fixture.mountDialog(Array.from({length: 300}, (_, index) => fixture.fileView({id: index + 1,
            tracks: [fixture.trackView({id: 0, uid: `a${index}`})]})));
        model.fileById("300").tracks[0].title = "Far down";

        const snapshot = history.snapshotFiles(root);

        expect(root.querySelectorAll(".et-file").length).toBeLessThan(300);
        expect(snapshot).toHaveLength(300);
        expect(snapshot[299].tracks[0].title).toBe("Far down");
    });

    /** The editor state travels with the tracks, so a preview is one undo away. */
    it("carries the preset selection and preview state alongside the tracks", () => {
        const root = mount([{uid: "a1"}]);
        combobox.getCombobox("et-preset-combo").setValue(["7", "9"], true);
        document.getElementById("edit-tracks-preview").innerHTML = "<p>preview</p>";
        document.getElementById("et-preview-state").textContent = "Previewing 2 presets";
        root.dataset.previewReady = "1";
        root.dataset.previewDirty = "0";

        const state = history.snapshotFiles(root).editorState;

        expect(state.presetIds).toEqual(["7", "9"]);
        expect(state.previewHtml).toBe("<p>preview</p>");
        expect(state.previewStateText).toBe("Previewing 2 presets");
        expect(state.previewReady).toBe("1");
        expect(state.previewDirty).toBe("0");
    });

    /** "None" is the absence of a preset, not a preset to restore. */
    it("does not record the empty preset placeholders as a selection", () => {
        const root = mount([{uid: "a1"}]);
        combobox.getCombobox("et-preset-combo").setValue(["0"], true);

        expect(history.snapshotFiles(root).editorState.presetIds).toEqual([]);
    });

    /**
     * The override exists for the gesture that is ABOUT to change the presets:
     * the snapshot has to hold the selection as it was before the change, which
     * the combobox no longer knows by then.
     */
    it("takes the preset selection from the caller when it supplies one", () => {
        const root = mount([{uid: "a1"}]);
        combobox.getCombobox("et-preset-combo").setValue(["9"], true);

        expect(history.snapshotFiles(root, ["7"]).editorState.presetIds).toEqual(["7"]);
        expect(history.snapshotFiles(root, []).editorState.presetIds).toEqual([]);
    });

    /** editorState is a sidecar on the array, not an element of it. */
    it("hangs the editor state off the array without becoming a file in it", () => {
        const root = mount([{uid: "a1"}]);

        const snapshot = history.snapshotFiles(root);

        expect(Object.keys(snapshot)).toEqual(["0"]);
        expect(JSON.parse(JSON.stringify(snapshot))).toHaveLength(1);
    });

    it("ignores files the editor cannot act on", () => {
        document.body.innerHTML = "";
        const root = fixture.mountDialog([
            fixture.fileView({id: 7, tracks: [fixture.trackView({id: 0, uid: "a1"})]}),
            fixture.fileView({id: 8, container: "avi", supported: false}),
        ]);

        const snapshot = history.snapshotFiles(root);

        expect(snapshot).toHaveLength(1);
        expect(snapshot[0].tracks.map((track) => track.uid)).toEqual(["a1"]);
    });
});

describe("restoring a snapshot", () => {
    it("puts back values, flags, policy and track order, in the drawn rows too", () => {
        const root = mount([{uid: "a1", title: "One"}, {uid: "a2", title: "Two"}]);
        const snapshot = history.snapshotFiles(root);

        t("a1").title = "Edited";
        t("a1").keep = false;
        t("a1").language = "spa";
        t("a1").flags.forced.decision = "on";
        t("a1").titlePolicy = "overwrite";
        t("a1").titleFormat = "{properties}";
        model.orderTracks(model.fileById("7"), ["a2", "a1"]);
        expect(trackOrder()).toEqual(["a2", "a1"]);

        history.restoreFiles(root, snapshot);

        expect(t("a1")).toMatchObject({title: "One", keep: true, language: "eng", titlePolicy: "leave", titleFormat: ""});
        expect(t("a1").flags.forced.decision).toBe("leave");
        expect(trackOrder()).toEqual(["a1", "a2"]);
        expect([...root.querySelectorAll(".et-track")].map((row) => row.dataset.trackUid)).toEqual(["a1", "a2"]);
    });

    /**
     * A restore writes a whole state, so it announces no single field. One
     * state-restored follows it, and the rest of the dialog syncs once from that.
     */
    it("writes without announcing each field, and announces that the editor state was restored", () => {
        const root = mount([{uid: "a1"}, {uid: "a2"}, {uid: "a3"}]);
        const snapshot = history.snapshotFiles(root);
        ["a1", "a2", "a3"].forEach((uid) => { t(uid).language = "spa"; });
        const seen = [];
        const onField = () => seen.push("field");
        const onRestored = () => seen.push("restored");
        document.addEventListener(model.FIELD_CHANGED, onField);
        document.addEventListener("edit-tracks:state-restored", onRestored);

        history.restoreFiles(root, snapshot);

        document.removeEventListener(model.FIELD_CHANGED, onField);
        document.removeEventListener("edit-tracks:state-restored", onRestored);
        expect(seen).toEqual(["restored"]);
        expect(["a1", "a2", "a3"].map((uid) => t(uid).language)).toEqual(["eng", "eng", "eng"]);
    });

    it("restores an undecided flag as undecided", () => {
        const root = mount([{uid: "a1"}]);
        const snapshot = history.snapshotFiles(root);
        t("a1").flags.default.decision = "on";

        history.restoreFiles(root, snapshot);

        expect(t("a1").flags.default.decision).toBe("leave");
    });

    it("restores the preset selection and the preview that went with it", () => {
        const root = mount([{uid: "a1"}]);
        combobox.getCombobox("et-preset-combo").setValue(["7"], true);
        document.getElementById("edit-tracks-preview").innerHTML = "<p>before</p>";
        document.getElementById("et-preview-state").textContent = "Previewing";
        root.dataset.previewReady = "1";
        const snapshot = history.snapshotFiles(root);

        combobox.getCombobox("et-preset-combo").setValue(["9"], true);
        document.getElementById("edit-tracks-preview").innerHTML = "<p>after</p>";
        document.getElementById("et-preview-state").textContent = "";
        root.dataset.previewReady = "0";
        history.restoreFiles(root, snapshot);

        expect(combobox.getCombobox("et-preset-combo").getValue()).toEqual(["7"]);
        expect(document.getElementById("edit-tracks-preview").innerHTML).toBe("<p>before</p>");
        expect(document.getElementById("et-preview-state").textContent).toBe("Previewing");
        expect(root.dataset.previewReady).toBe("1");
    });

    /**
     * A flag that was unset when the snapshot was taken has to come back unset,
     * not merely stale. Leaving the attribute behind reads as "still previewing"
     * to everything that gates on it.
     */
    it("removes a preview marker the snapshot did not carry", () => {
        const root = mount([{uid: "a1"}]);
        const snapshot = history.snapshotFiles(root);
        root.dataset.previewReady = "1";
        root.dataset.previewDirty = "1";

        history.restoreFiles(root, snapshot);

        expect("previewReady" in root.dataset).toBe(false);
        expect("previewDirty" in root.dataset).toBe(false);
    });

    /** A file the snapshot names but the dialog no longer holds is simply skipped. */
    it("skips a file that is no longer in the editor", () => {
        const root = mount([{uid: "a1"}]);
        const snapshot = history.snapshotFiles(root);
        snapshot[0].fileId = "99";

        expect(() => history.restoreFiles(root, snapshot)).not.toThrow();
        expect(trackOrder()).toEqual(["a1"]);
    });
});

/**
 * A hand edit has no "before" hook: by the time `input` or `change` fires the
 * value has already moved, and the gesture that precedes it may change nothing
 * at all. So the editor arms a step on the gesture and commits it only once a
 * change lands.
 */
describe("arming a step", () => {
    it("puts nothing on the stack until a change actually lands", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);

        history.armEditTracksGesture(root);

        expect(document.getElementById("et-undo").disabled).toBe(true);

        t("a1").title = "Two";
        history.commitEditTracksGesture(root, false);

        expect(document.getElementById("et-undo").disabled).toBe(false);
        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(t("a1").title).toBe("One");
    });

    it("leaves no step behind for a gesture that changed nothing", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);

        history.armEditTracksGesture(root);
        history.disarmEditTracksGesture();
        history.commitEditTracksGesture(root, false);

        expect(document.getElementById("et-undo").disabled).toBe(true);
    });

    it("commits at most once per armed gesture", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);

        history.armEditTracksGesture(root);
        t("a1").title = "Two";
        history.commitEditTracksGesture(root, false);
        history.commitEditTracksGesture(root, false);

        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(history.restoreEditTracksUndo(root)).toBe(false);
    });

    it("refuses a step armed against a different editor", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);

        history.armEditTracksGesture(root);
        history.commitEditTracksGesture(document.createElement("div"), false);

        expect(document.getElementById("et-undo").disabled).toBe(true);
    });

    it("folds a coalescing commit into the burst it opened, and reports the burst", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);

        history.armEditTracksGesture(root);
        t("a1").title = "Two";
        history.commitEditTracksGesture(root, true);

        expect(history.editTracksBurstActive()).toBe(true);

        history.armEditTracksGesture(root);
        t("a1").title = "Three";
        history.commitEditTracksGesture(root, true);

        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(t("a1").title).toBe("One");
        expect(history.restoreEditTracksUndo(root)).toBe(false);
    });

    /**
     * A toggle or a combobox pick is its own step even mid-burst; folding it
     * into an open typing burst swallowed every edit after the first.
     */
    it("does not fold a non-coalescing commit into an open burst", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);

        history.armEditTracksGesture(root);
        t("a1").title = "Two";
        history.commitEditTracksGesture(root, true);

        history.armEditTracksGesture(root);
        t("a1").keep = false;
        history.commitEditTracksGesture(root, false);

        expect(history.editTracksBurstActive()).toBe(false);
        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(t("a1").keep).toBe(true);
        expect(t("a1").title).toBe("Two");
        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(t("a1").title).toBe("One");
    });

    it("drops an armed step when a new baseline is taken", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);
        history.armEditTracksGesture(root);

        const other = mount([{uid: "b1", title: "Other"}]);
        history.initializeEditTracksBaseline(other);
        history.commitEditTracksGesture(other, false);

        expect(document.getElementById("et-undo").disabled).toBe(true);
    });
});

describe("undo", () => {
    it("keeps the button dead until there is something to undo, then alive", () => {
        const root = mount([{uid: "a1"}]);
        history.initializeEditTracksBaseline(root);
        expect(document.getElementById("et-undo").disabled).toBe(true);

        history.captureEditTracksUndo(root);

        expect(document.getElementById("et-undo").disabled).toBe(false);
    });

    it("puts the editor back one gesture at a time, and reports when there is nothing left", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);

        history.captureEditTracksUndo(root);
        t("a1").title = "Second";
        history.captureEditTracksUndo(root);
        t("a1").title = "Third";

        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(t("a1").title).toBe("Second");
        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(t("a1").title).toBe("One");
        expect(history.restoreEditTracksUndo(root)).toBe(false);
        expect(document.getElementById("et-undo").disabled).toBe(true);
    });

    /**
     * A burst, dragging a slider, holding a key, is one gesture. Only its
     * first snapshot is kept, so a single undo takes the whole burst back.
     */
    it("collapses a burst of changes into one undo step", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);

        history.beginEditTracksGesture(root, true);
        t("a1").title = "Two";
        history.beginEditTracksGesture(root, true);
        t("a1").title = "Three";
        history.beginEditTracksGesture(root, true);
        history.endEditTracksGesture();

        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(t("a1").title).toBe("One");
        expect(history.restoreEditTracksUndo(root)).toBe(false);
    });

    it("starts a new step once the burst has ended", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);

        history.beginEditTracksGesture(root, true);
        t("a1").title = "Two";
        history.endEditTracksGesture();
        history.beginEditTracksGesture(root, true);
        t("a1").title = "Three";

        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(t("a1").title).toBe("Two");
        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(t("a1").title).toBe("One");
    });

    /**
     * Only a gesture that ASKS to coalesce joins a burst. One that does not is
     * a step of its own, however deep in a burst it arrives.
     */
    it("does not fold a non-coalescing gesture into a burst already under way", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);

        history.beginEditTracksGesture(root, true);
        t("a1").title = "Two";
        history.beginEditTracksGesture(root, false);
        t("a1").title = "Three";

        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(t("a1").title).toBe("Two");
        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(t("a1").title).toBe("One");
    });

    /** An explicit capture is never folded into a burst already under way. */
    it("does not let an explicit capture join a burst in progress", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);

        history.beginEditTracksGesture(root, true);
        t("a1").title = "Two";
        history.captureEditTracksUndo(root);
        t("a1").title = "Three";

        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(t("a1").title).toBe("Two");
        expect(history.restoreEditTracksUndo(root)).toBe(true);
        expect(t("a1").title).toBe("One");
    });

    /** The stack is bounded; the oldest step falls off rather than growing. */
    it("keeps only the last twenty steps", () => {
        const root = mount([{uid: "a1", title: "0"}]);
        history.initializeEditTracksBaseline(root);
        for (let step = 0; step < 25; step++) {
            history.captureEditTracksUndo(root);
            t("a1").title = String(step + 1);
        }

        let undone = 0;
        // Bounded: a restore that reported success with an empty stack would
        // otherwise spin here rather than fail.
        while (undone <= 30 && history.restoreEditTracksUndo(root)) {
            undone++;
        }

        expect(undone).toBe(20);
        expect(t("a1").title).toBe("5");
    });

    it("ignores a gesture begun with no editor mounted", () => {
        const root = mount([{uid: "a1"}]);
        history.initializeEditTracksBaseline(root);

        history.beginEditTracksGesture(null, false);

        expect(document.getElementById("et-undo").disabled).toBe(true);
    });
});

describe("reset", () => {
    it("returns the editor to how it opened and empties the undo stack", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);
        history.captureEditTracksUndo(root);
        t("a1").title = "Edited";
        history.captureEditTracksUndo(root);
        t("a1").title = "Edited again";

        expect(history.resetEditTracksBaseline(root)).toBe(true);

        expect(t("a1").title).toBe("One");
        expect(history.restoreEditTracksUndo(root)).toBe(false);
        expect(document.getElementById("et-undo").disabled).toBe(true);
    });

    /**
     * The baseline is taken once per editor. Re-running init for the same root
     * every rescan of the modal does. Must not adopt the user's edits as the
     * thing Reset returns to.
     */
    it("takes the baseline once per editor, so Reset cannot drift onto later edits", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        expect(history.initializeEditTracksBaseline(root)).toBe(true);
        t("a1").title = "Edited";

        expect(history.initializeEditTracksBaseline(root)).toBe(false);
        history.resetEditTracksBaseline(root);

        expect(t("a1").title).toBe("One");
    });

    it("takes a fresh baseline when a different editor is opened", () => {
        const first = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(first);

        history.captureEditTracksUndo(first);
        t("a1").title = "Edited";

        const second = mount([{uid: "b1", title: "Other"}]);
        expect(history.initializeEditTracksBaseline(second)).toBe(true);

        // The previous editor's steps are gone with it. Undoing into rows that
        // are no longer on screen is not an operation.
        expect(history.restoreEditTracksUndo(second)).toBe(false);
        t("b1").title = "Edited";
        history.resetEditTracksBaseline(second);

        expect(t("b1").title).toBe("Other");
    });

    it("discards manual overrides when a new editor opens for the same file", async () => {
        const state = await import("app/track-editor-state");
        const first = mount([{uid: "a1", language: "en"}]);
        history.initializeEditTracksBaseline(first);
        t("a1").language = "zz";
        state.recordManualOverride(t("a1"), "language");

        const plan = {entries: [{media_file_id: 7, tracks: [{uid: "a1", language_edit: null, flags: {}}]}]};
        expect(state.applyManualOverrides(plan, first).entries[0].tracks[0].language_edit).toBe("zz");

        const second = mount([{uid: "a1", language: "en"}]);
        history.initializeEditTracksBaseline(second);

        expect(state.applyManualOverrides(plan, second).entries[0].tracks[0].language_edit).toBeNull();
    });

    it("reports that there is nothing to reset to before a baseline is taken", () => {
        const root = mount([{uid: "a1"}]);

        expect(history.resetEditTracksBaseline(root)).toBe(false);
    });
});

describe("the footer's Undo and Reset", () => {
    it("names the step Undo takes back next, and announces every change to the stack", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);
        const announced = vi.fn();
        document.addEventListener(history.UNDO_CHANGED, announced);

        expect(history.latestEditTracksUndo()).toBeNull();
        history.captureEditTracksUndo(root);
        const first = history.latestEditTracksUndo();
        history.captureEditTracksUndo(root);

        expect(history.latestEditTracksUndo()).not.toBe(first);
        history.restoreEditTracksUndo(root);
        expect(history.latestEditTracksUndo()).toBe(first);
        expect(announced).toHaveBeenCalledTimes(3);
        document.removeEventListener(history.UNDO_CHANGED, announced);
    });

    it("takes back the latest step", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);
        history.captureEditTracksUndo(root);
        t("a1").title = "Edited";

        history.undoEditTracks();

        expect(t("a1").title).toBe("One");
        expect(document.getElementById("et-undo").disabled).toBe(true);
    });

    it("resets the rows, the presets and their preview, and announces the restore", () => {
        const root = mount([{uid: "a1", title: "One"}]);
        history.initializeEditTracksBaseline(root);
        t("a1").title = "Edited";
        combobox.getCombobox("et-preset-combo").setValue(["7"], true);
        document.getElementById("edit-tracks-preview").innerHTML = "<p>preview</p>";
        root.dataset.previewReady = "1";
        const restored = vi.fn();
        document.addEventListener("edit-tracks:state-restored", restored);

        history.resetEditTracks();

        expect(t("a1").title).toBe("One");
        expect(combobox.getCombobox("et-preset-combo").getValue()).toEqual([]);
        expect(document.getElementById("edit-tracks-preview").innerHTML).toBe("");
        expect(root.dataset.previewReady).toBeUndefined();
        expect(root.dataset.previewDirty).toBe("0");
        expect(restored).toHaveBeenCalled();
        document.removeEventListener("edit-tracks:state-restored", restored);
    });
});
