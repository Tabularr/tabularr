/**
 * Tests for the Edit Tracks user-facing Modified state.
 *
 * Mirrors: web/assets/js/app/track-editor-modified.js
 * The edits are written to the tracks' records, as the rows and the action bar write them, and
 * the drawn rows show what syncModifiedTracks() derives from them.
 */
import {afterEach, describe, expect, it} from "vitest";
import {fileById, orderTracks} from "app/track-editor-model";
import {editedFileCounts, syncModifiedTracks} from "app/track-editor-modified";
import {drawnRow, reorderDrawnRows} from "app/track-editor-view";
import {fileView, mountDialog, trackView} from "./support/edit-tracks-dialog.js";

/** @param {{id: number, uid: string, type?: string, language?: string, title?: string, sourceState?: string}} track */
function track({id, uid, type = "audio", language = "en", title = "Main", sourceState = "off"}) {
    return trackView({id, uid, type, language, title, flags: Object.fromEntries(
        ["default", "forced", "enabled", "hearing_impaired", "visual_impaired", "commentary", "original"].map((flag) => [flag, sourceState]))});
}

/** Mounts one file, id 7, of the given tracks. @param {Array<object>} [tracks] @param {string} [container] */
function mount(tracks = [track({id: 0, uid: "one"})], container = "mkv") {
    const config = document.createElement("script");
    config.type = "application/json";
    config.id = "et-title-format-config";
    config.setAttribute("data-lang-names", "");
    config.textContent = JSON.stringify({languageNames: {en: "English", ja: "Japanese", "pt-BR": "Portuguese (Brazil)"}});
    document.body.appendChild(config);
    return mountDialog([fileView({id: 7, container, tracks})]);
}

/** The record of a track of file 7. @param {string} uid */
const t = (uid) => fileById("7").tracks.find((each) => each.uid === uid);
/** The drawn row of a track of file 7. @param {string} uid */
const r = (uid) => drawnRow(t(uid));
const labelOf = (uid) => r(uid).querySelector(".et-track-label");

/** Puts file 7's tracks in a new order, as a drag does. @param {...string} uids */
function reorder(...uids) {
    orderTracks(fileById("7"), uids);
    reorderDrawnRows(fileById("7"));
}

afterEach(() => {
    document.body.innerHTML = "";
});

describe("syncModifiedTracks", () => {
    it("marks edited fields and clears the state when their source values are restored", () => {
        mount();
        expect(syncModifiedTracks()).toMatchObject({files: 0, streams: 0});
        expect(r("one").classList.contains("is-modified")).toBe(false);

        t("one").language = "ja";
        expect(syncModifiedTracks()).toMatchObject({files: 1, streams: 1});
        expect(r("one").classList.contains("is-modified")).toBe(true);
        expect(r("one").querySelector(".lang-field").classList.contains("is-modified")).toBe(true);
        expect(r("one").querySelector(".et-modified-mark").dataset.tooltip).toBe("Modified: language");

        t("one").language = "en";
        expect(syncModifiedTracks()).toMatchObject({files: 0, streams: 0});
        expect(r("one").classList.contains("is-modified")).toBe(false);
        expect(r("one").querySelector(".lang-field").classList.contains("is-modified")).toBe(false);
    });

    it("marks keep, flags, the title format and the title independently", () => {
        mount();
        const row = r("one");
        const flag = row.querySelector('[data-field="default"]');

        t("one").keep = false;
        t("one").flags.default.decision = "on";
        t("one").title = "Commentary";
        t("one").titlePolicy = "append";

        expect(syncModifiedTracks()).toMatchObject({files: 1, streams: 1});
        expect(row.querySelector(".et-keep").classList.contains("is-modified")).toBe(true);
        expect(flag.closest(".track-flag").classList.contains("is-modified")).toBe(true);
        expect(flag.closest(".track-flag").classList.contains("is-on")).toBe(true);
        expect(row.querySelector('[data-field="title"]').classList.contains("is-modified")).toBe(true);
        expect(row.querySelector(".et-title-format").classList.contains("is-modified")).toBe(true);

        t("one").keep = true;
        t("one").flags.default.decision = "leave";
        t("one").title = "Main";
        t("one").titlePolicy = "leave";

        expect(syncModifiedTracks()).toMatchObject({files: 0, streams: 0});
        expect(row.querySelectorAll(".is-modified")).toHaveLength(0);
    });

    it("marks the title button when a title format is picked, and names it with its state before", () => {
        mount();
        syncModifiedTracks();
        const button = r("one").querySelector(".et-title-format");
        expect(button.dataset.tooltip).toBe("Title format");

        // The baseline is no format, so picking a template marks the button.
        t("one").titleFormat = "{language_name}";
        t("one").titlePolicy = "overwrite";
        expect(syncModifiedTracks()).toMatchObject({files: 1, streams: 1});
        expect(button.classList.contains("is-modified")).toBe(true);
        expect(r("one").querySelector(".et-modified-mark").dataset.tooltip).toBe("Modified: title format");
        expect(button.getAttribute("aria-label")).toBe("Title format: Custom, Replace");
        expect(button.dataset.tooltip).toBe("Title format: Custom, Replace. Was: none");

        // The policy alone counts too.
        t("one").titleFormat = "";
        t("one").titlePolicy = "clear";
        expect(syncModifiedTracks()).toMatchObject({files: 1, streams: 1});
        expect(button.dataset.tooltip).toBe("Title format: Clear. Was: none");

        // Back to no format and leave clears it.
        t("one").titlePolicy = "leave";
        expect(syncModifiedTracks()).toMatchObject({files: 0, streams: 0});
        expect(button.classList.contains("is-modified")).toBe(false);
        expect(button.dataset.tooltip).toBe("Title format");
    });

    it("shows a changed flag with the state it will be written with", () => {
        mount([track({id: 0, uid: "one", sourceState: "on"})]);
        const label = r("one").querySelector('[data-field="default"]').closest(".track-flag");
        syncModifiedTracks();
        expect(label.classList.contains("is-on")).toBe(true);

        t("one").flags.default.decision = "off";
        syncModifiedTracks();
        expect(label.classList.contains("is-modified")).toBe(true);
        expect(label.classList.contains("is-on")).toBe(false);
    });

    it("leaves a track unmodified when a decision sets each flag to its source state", () => {
        mount([track({id: 0, uid: "one", sourceState: "on"})]);
        const label = r("one").querySelector('[data-field="default"]').closest(".track-flag");

        t("one").flags.default.decision = "on";
        expect(syncModifiedTracks()).toMatchObject({files: 0, streams: 0});
        expect(label.classList.contains("is-modified")).toBe(false);
        expect(r("one").classList.contains("is-modified")).toBe(false);
        expect(label.dataset.tooltip).toBe("Default");

        t("one").flags.default.decision = "off";
        expect(syncModifiedTracks()).toMatchObject({files: 1, streams: 1});
        expect(label.classList.contains("is-modified")).toBe(true);
    });

    it("counts any decision on a flag whose source state is unknown", () => {
        mount([track({id: 0, uid: "one", sourceState: "unknown"})]);
        syncModifiedTracks();

        t("one").flags.default.decision = "on";
        expect(syncModifiedTracks()).toMatchObject({files: 1, streams: 1});
    });

    it("counts the files the filters hide only when asked for every file", () => {
        mountDialog([
            fileView({id: 7, tracks: [track({id: 0, uid: "one"})]}),
            fileView({id: 8, tracks: [track({id: 0, uid: "two"})]}),
        ]);
        fileById("7").tracks[0].title = "Changed";
        fileById("8").tracks[0].title = "Changed";
        fileById("8").hidden = true;

        expect(syncModifiedTracks({shownOnly: true})).toMatchObject({files: 1, streams: 1});
        expect(syncModifiedTracks()).toMatchObject({files: 2, streams: 2});
    });
});

describe("the changed file's dot", () => {
    it("shows the dot in the heading of a file that holds a changed track, and hides it when restored", () => {
        const root = mount();
        const dot = root.querySelector("[data-file-changed]");

        syncModifiedTracks();
        expect(dot.hidden).toBe(true);

        t("one").title = "Commentary";
        syncModifiedTracks();
        expect(dot.hidden).toBe(false);

        t("one").title = "Main";
        syncModifiedTracks();
        expect(dot.hidden).toBe(true);
    });
});

describe("the moved annotation", () => {
    it("reads A2 → A1 on both tracks of a swap and clears when the order is restored", () => {
        mount([track({id: 0, uid: "one"}), track({id: 1, uid: "two"})]);
        syncModifiedTracks();
        expect([labelOf("one").textContent, labelOf("two").textContent]).toEqual(["A1", "A2"]);

        reorder("two", "one");
        expect(syncModifiedTracks()).toMatchObject({files: 1, streams: 2});
        ["one", "two"].forEach((uid) => {
            expect(r(uid).classList.contains("is-modified")).toBe(true);
            expect(labelOf(uid).classList.contains("is-modified")).toBe(true);
            expect(r(uid).querySelector(".shared-builder-drag-handle").classList.contains("is-modified")).toBe(false);
        });
        expect(labelOf("one").textContent).toBe("A1 → A2");
        expect(labelOf("two").textContent).toBe("A2 → A1");
        expect(labelOf("two").dataset.tooltip).toBe("Moved from A2 to A1");
        expect(labelOf("two").dataset.kindPosition).toBe("1");
        expect(r("two").dataset.modifiedFields).toBe("order");
        expect([...document.querySelectorAll(".et-track")].map((row) => row.dataset.trackUid)).toEqual(["two", "one"]);

        reorder("one", "two");
        expect(syncModifiedTracks()).toMatchObject({files: 0, streams: 0});
        ["one", "two"].forEach((uid) => {
            expect(r(uid).classList.contains("is-modified")).toBe(false);
            expect(labelOf(uid).classList.contains("is-modified")).toBe(false);
        });
        expect([labelOf("one").textContent, labelOf("two").textContent]).toEqual(["A1", "A2"]);
        expect(labelOf("one").dataset.tooltip).toBe("Audio track 1");
    });

    it("relabels the tracks below a dropped one without calling them moved", () => {
        mount([track({id: 0, uid: "one"}), track({id: 1, uid: "two"}), track({id: 2, uid: "three"})]);
        const labels = () => ["one", "two", "three"].map((uid) => labelOf(uid).textContent);
        syncModifiedTracks();
        expect(labels()).toEqual(["A1", "A2", "A3"]);

        t("one").keep = false;

        // Only the dropped track changed; the other two just moved up a place.
        expect(syncModifiedTracks()).toMatchObject({files: 1, streams: 1});
        expect(labels()).toEqual(["", "A1", "A2"]);
        expect(r("two").classList.contains("is-modified")).toBe(false);
        expect(r("three").classList.contains("is-modified")).toBe(false);

        t("one").keep = true;
        expect(syncModifiedTracks()).toMatchObject({files: 0, streams: 0});
        expect(labels()).toEqual(["A1", "A2", "A3"]);
    });

    it("counts places among the kept tracks when a track above is dropped", () => {
        mount([track({id: 0, uid: "one"}), track({id: 1, uid: "two"}), track({id: 2, uid: "three"})]);
        syncModifiedTracks();

        t("one").keep = false;
        reorder("one", "three", "two");

        // Of the two survivors, "three" is now written first: A2 → A1, not A3 → A1.
        expect(syncModifiedTracks()).toMatchObject({files: 1, streams: 3});
        expect(labelOf("three").textContent).toBe("A2 → A1");
        expect(labelOf("two").textContent).toBe("A1 → A2");
        expect(labelOf("one").textContent).toBe("");
    });

    it("numbers each type on its own", () => {
        const root = mount([track({id: 0, uid: "v", type: "video"}), track({id: 1, uid: "a1"}),
            track({id: 2, uid: "a2"}), track({id: 3, uid: "s1", type: "text"})]);
        syncModifiedTracks();
        expect(Array.from(root.querySelectorAll(".et-track-label")).map((label) => label.textContent))
            .toEqual(["V1", "A1", "A2", "S1"]);

        reorder("v", "a2", "a1", "s1");
        expect(syncModifiedTracks()).toMatchObject({files: 1, streams: 2});
        expect(Array.from(root.querySelectorAll(".et-track-label")).map((label) => label.textContent))
            .toEqual(["V1", "A2 → A1", "A1 → A2", "S1"]);
        expect(r("s1").classList.contains("is-modified")).toBe(false);
    });

    it("keeps the label of a track that only passed a track of another type", () => {
        mount([track({id: 0, uid: "v", type: "video"}), track({id: 1, uid: "a"})]);
        syncModifiedTracks();

        reorder("a", "v");

        // The file's order changed, so both tracks count, yet each is still first of its type.
        expect(syncModifiedTracks()).toMatchObject({files: 1, streams: 2});
        ["a", "v"].forEach((uid) => {
            expect(labelOf(uid).classList.contains("is-modified")).toBe(true);
            expect(labelOf(uid).dataset.tooltip).toBe("Moved past a track of another type");
        });
        expect(labelOf("a").textContent).toBe("A1");
        expect(labelOf("v").textContent).toBe("V1");
    });
});

describe("the language field", () => {
    it("shows the language's name beside its code and follows an edit", () => {
        mount();
        const name = r("one").querySelector(".lang-field-name");
        syncModifiedTracks();
        expect(name.textContent).toBe("English");

        t("one").language = "pt-br";
        syncModifiedTracks();
        expect(name.textContent).toBe("Portuguese (Brazil)");

        // A code the map does not know shows no name rather than repeating the code.
        t("one").language = "xx";
        syncModifiedTracks();
        expect(name.textContent).toBe("");

        t("one").language = "";
        syncModifiedTracks();
        expect(name.textContent).toBe("");
    });
});

describe("a changed field's value before the edit", () => {
    it("shows the old title, language and flag state on hover, and clears them when restored", () => {
        mount();
        const row = r("one");
        const title = row.querySelector('[data-field="title"]');
        const wrap = row.querySelector(".lang-field");
        const flagLabel = row.querySelector('[data-field="default"]').closest(".track-flag");
        syncModifiedTracks();
        expect(title.dataset.tooltip).toBeUndefined();
        expect(wrap.dataset.tooltip).toBeUndefined();
        expect(flagLabel.dataset.tooltip).toBe("Default");

        t("one").title = "Japanese 2.0";
        t("one").language = "ja";
        t("one").flags.default.decision = "on";
        syncModifiedTracks();
        expect(title.dataset.tooltip).toBe("Was: \u2068Main\u2069");
        expect(wrap.dataset.tooltip).toBe("Was: English (en)");
        expect(flagLabel.dataset.tooltip).toBe("Default: on. Was: off");

        t("one").title = "Main";
        t("one").language = "en";
        t("one").flags.default.decision = "leave";
        syncModifiedTracks();
        expect(title.dataset.tooltip).toBeUndefined();
        expect(wrap.dataset.tooltip).toBeUndefined();
        expect(flagLabel.dataset.tooltip).toBe("Default");
    });

    it("shows the title's revert button while the title differs, named by the title it restores", () => {
        mount();
        const revert = r("one").querySelector(".et-title-revert");
        syncModifiedTracks();
        expect(revert.hidden).toBe(true);

        t("one").title = "Signs";
        syncModifiedTracks();
        expect(revert.hidden).toBe(false);
        expect(revert.parentElement.classList.contains("has-action")).toBe(true);
        expect(revert.getAttribute("aria-label")).toBe("Revert to “\u2068Main\u2069”");
        expect(revert.dataset.tooltip).toBe("Revert to “\u2068Main\u2069”");

        t("one").title = "Main";
        syncModifiedTracks();
        expect(revert.hidden).toBe(true);
        expect(revert.parentElement.classList.contains("has-action")).toBe(false);
    });

    it("names an empty source value and a changed flag's unknown source", () => {
        mount([track({id: 0, uid: "one", language: "", title: "", sourceState: "unknown"})]);
        const row = r("one");
        const toggle = row.querySelector('[data-field="forced"]').closest(".track-flag");
        syncModifiedTracks();

        t("one").title = "Signs";
        t("one").language = "en";
        t("one").flags.forced.decision = "on";
        syncModifiedTracks();

        expect(row.querySelector('[data-field="title"]').dataset.tooltip).toBe("Was: no title");
        expect(row.querySelector(".et-title-revert").dataset.tooltip).toBe("Revert to no title");
        expect(row.querySelector(".lang-field").dataset.tooltip).toBe("Was: no language");
        expect(toggle.classList.contains("is-modified")).toBe(true);
        expect(toggle.dataset.tooltip).toBe("Forced: on. Was: unknown");

        t("one").flags.forced.decision = "off";
        syncModifiedTracks();
        expect(toggle.dataset.tooltip).toBe("Forced: off. Was: unknown");

        t("one").flags.forced.decision = "leave";
        syncModifiedTracks();
        expect(toggle.dataset.tooltip).toBe("Forced. Tabularr has not read whether the file sets this flag, so the flag stays as the file has it unless you turn it on or off.");
        expect(toggle.classList.contains("is-unknown")).toBe(true);
        expect(toggle.classList.contains("is-modified")).toBe(false);
        expect(row.querySelector('[data-field="forced"]').indeterminate).toBe(true);
    });
});

it("names the trash action for removed and kept tracks and keeps the checkbox name", () => {
    mount();
    const input = r("one").querySelector('[data-field="keep"]');
    const trash = r("one").querySelector(".et-drop");
    syncModifiedTracks();
    expect(input.getAttribute("aria-label")).toBe("Keep this track");
    expect(trash.dataset.tooltip).toBe("Remove this track. This rewrites the whole file.");
    t("one").keep = false;
    syncModifiedTracks();
    expect(r("one").classList.contains("is-removed")).toBe(true);
    expect(input.checked).toBe(false);
    expect(input.getAttribute("aria-label")).toBe("Keep this track");
    expect(trash.dataset.tooltip).toBe("Restore this track.");
    t("one").keep = true;
    syncModifiedTracks();
    expect(r("one").classList.contains("is-removed")).toBe(false);
    expect(trash.dataset.tooltip).toBe("Remove this track. This rewrites the whole file.");
});

describe("the edits that write a new video, and those written into an MKV at once", () => {
    /** @param {string} container @param {() => void} edit */
    const after = (container, edit) => {
        mount([track({id: 0, uid: "one"}), track({id: 1, uid: "two"})], container);
        syncModifiedTracks();
        edit();
        syncModifiedTracks();
        return editedFileCounts();
    };
    const retitle = () => { t("one").title = "Other"; };
    const remove = () => { t("one").keep = false; };
    const move = () => { reorder("two", "one"); };
    const nothing = () => {};

    it.each([
        ["mkv", "a title", retitle, {newVideos: 0, atOnce: 1}],
        ["mkv", "a removed track", remove, {newVideos: 1, atOnce: 0}],
        ["mkv", "a moved track", move, {newVideos: 1, atOnce: 0}],
        ["mkv", "nothing", nothing, {newVideos: 0, atOnce: 0}],
        ["mp4", "a title", retitle, {newVideos: 1, atOnce: 0}],
        ["m4v", "a removed track", remove, {newVideos: 1, atOnce: 0}],
        ["mkv", "a removed track beside a changed title", () => { remove(); t("two").title = "Other"; }, {newVideos: 1, atOnce: 0}],
        ["mp4", "nothing", nothing, {newVideos: 0, atOnce: 0}],
    ])("%s, %s", (container, name, edit, expected) => {
        expect(after(container, edit)).toEqual(expected);
    });
});
