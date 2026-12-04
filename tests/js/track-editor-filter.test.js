import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {installActionDelegation} from "app/actions";
import {installTrackFileFilter} from "app/track-editor-filter";
import {fileById, writeTitle} from "app/track-editor-model";
import {fileView, mountDialog, trackView} from "./support/edit-tracks-dialog.js";

installActionDelegation();
installTrackFileFilter();

function visibleFiles() {
    return [...document.querySelectorAll("#edit-tracks-root > .et-file:not([hidden])")]
        .map((file) => file.querySelector(".et-file-name").textContent);
}

describe("Edit Tracks file filters", () => {
    beforeEach(() => {
        document.body.innerHTML = "";
        mountDialog([
            fileView({id: 1, path: "/Movies/Alien/Alien.mkv", filename: "Alien.mkv", tracks: [trackView({id: 0, uid: "t", title: "Original title"})]}),
            fileView({id: 2, path: "/Movies/Alien/Bonus.avi", filename: "Bonus.avi", container: "avi", supported: false, reason: "Convert to MKV first."}),
            fileView({id: 3, path: "/Shows/Drama/Pilot.mkv", filename: "Pilot.mkv", tracks: [trackView({id: 0, uid: "p"})]}),
        ], {
            after: '<p id="et-filter-empty" hidden>No files match the current filter.</p>',
            outside: `
                <input id="et-file-search" type="search">
                <input id="et-supported-only" type="checkbox">
                <div id="et-hidden-line" hidden><span data-hidden-text></span><button data-action="track-editor.show-all">Show All</button></div>
                <span id="et-warning-count" aria-pressed="true"></span>`,
        });
    });

    afterEach(() => {
        document.body.innerHTML = "";
    });

    it("searches file names and paths without changing hidden file edits, and draws the shown files alone", () => {
        writeTitle(fileById("1").tracks[0], "Edited title");
        const search = document.getElementById("et-file-search");
        search.value = "ALIEN";
        search.dispatchEvent(new Event("input", {bubbles: true}));

        expect(visibleFiles()).toEqual(["Alien.mkv", "Bonus.avi"]);
        expect(document.querySelectorAll("#edit-tracks-root > .et-divider")).toHaveLength(1);

        search.value = "pilot.mkv";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(visibleFiles()).toEqual(["Pilot.mkv"]);
        expect(document.querySelectorAll("#edit-tracks-root > .et-divider")).toHaveLength(0);
        expect(fileById("1").hidden).toBe(true);
        expect(fileById("1").tracks[0].title).toBe("Edited title");

        search.value = "";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(document.querySelector('.et-file[data-media-file-id="1"] [data-field="title"]').value).toBe("Edited title");
    });

    it("combines supported-only with search and shows an empty state", () => {
        const search = document.getElementById("et-file-search");
        const supportedOnly = document.getElementById("et-supported-only");
        supportedOnly.checked = true;
        supportedOnly.dispatchEvent(new Event("change", {bubbles: true}));
        expect(visibleFiles()).toEqual(["Alien.mkv", "Pilot.mkv"]);

        search.value = "bonus";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(visibleFiles()).toEqual([]);
        expect(document.getElementById("et-filter-empty").hidden).toBe(false);

        supportedOnly.checked = false;
        supportedOnly.dispatchEvent(new Event("change", {bubbles: true}));
        expect(visibleFiles()).toEqual(["Bonus.avi"]);
        expect(document.getElementById("et-filter-empty").hidden).toBe(true);
    });

    it("says how many files are hidden and why, and Show All shows every one", () => {
        const search = document.getElementById("et-file-search");
        const supportedOnly = document.getElementById("et-supported-only");
        const line = document.getElementById("et-hidden-line");
        const text = () => line.hidden ? "" : line.querySelector("[data-hidden-text]").textContent;
        let changes = 0;
        document.getElementById("edit-tracks-root").addEventListener("edit-tracks:shown-files-changed", () => changes++);

        supportedOnly.checked = true;
        supportedOnly.dispatchEvent(new Event("change", {bubbles: true}));
        expect(text()).toBe("1 file is hidden: Supported Files Only is on.");
        expect(changes).toBe(0);

        search.value = "alien";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(text()).toBe("2 files are hidden: the search is “alien” and Supported Files Only is on.");
        expect(changes).toBe(1);

        document.getElementById("edit-tracks-root").dataset.issueFilter = "warning";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(text()).toBe("3 files are hidden: only files with warnings show.");

        line.querySelector("button").click();
        expect(visibleFiles()).toEqual(["Alien.mkv", "Bonus.avi", "Pilot.mkv"]);
        expect([text(), search.value, supportedOnly.checked]).toEqual(["", "", false]);
        expect(document.getElementById("et-warning-count").getAttribute("aria-pressed")).toBe("false");
    });

    it("marks the editor while a shown file has tracks to edit", () => {
        const search = document.getElementById("et-file-search");
        const editor = document.querySelector(".et-editor-view");
        search.value = "bonus";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(editor.classList.contains("has-tracks")).toBe(false);

        search.value = "pilot";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(editor.classList.contains("has-tracks")).toBe(true);
    });
});
