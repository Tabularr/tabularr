/**
 * Media Table. The media panel's view switcher.
 *
 * Mirrors: web/assets/js/app/panel-layout.js
 *
 * The panel frame is always visible; this module decides which of the three inner views is
 * shown and announces it. One selected file shows its details, and two or more files, a
 * folder or every matching file show the selection band.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {any} */ let panelLayout;
/** @type {any} */ let appState;

const PANELS = `
<div class="media-panel-frame" data-view="idle">
<div id="library-stats-panel"></div>
<div id="media-detail-panel" hidden></div>
<div id="media-actions-panel" hidden></div>
</div>`;

const visible = () => ({
    idle: !document.getElementById("library-stats-panel")?.hidden,
    details: !document.getElementById("media-detail-panel").hidden,
    selection: !document.getElementById("media-actions-panel").hidden,
});

/** @type {Array<{type: string, detail: any}>} */
let events = [];
const record = (event) => events.push({type: event.type, detail: event.detail});

beforeEach(async () => {
    vi.resetModules();
    history.replaceState({}, "", "/media");
    document.body.innerHTML = PANELS;
    ({appState} = await import("app/state"));
    appState.activeDetailRowId = null;
    appState.activeDetailTitleId = null;
    appState.selectAllMatching = false;
    appState.selectedRowIds = new Set();
    appState.selectedFolderPaths = new Set();
    panelLayout = await import("app/panel-layout");
    events = [];
    for (const type of ["media-panel:layout", "media-panel:show-file", "media-panel:selection"]) {
        document.addEventListener(type, record);
    }
});

afterEach(() => {
    for (const type of ["media-panel:layout", "media-panel:show-file", "media-panel:selection"]) {
        document.removeEventListener(type, record);
    }
});

describe("choosing a view", () => {
    it("writes the view onto the frame, which sizes itself to it", () => {
        const frame = document.querySelector(".media-panel-frame");

        appState.activeDetailTitleId = 42;
        panelLayout.updatePanelLayout();
        expect(frame.dataset.view).toBe("details");

        appState.selectedRowIds = new Set([1, 2]);
        panelLayout.updatePanelLayout();
        expect(frame.dataset.view).toBe("selection");

        appState.selectedRowIds = new Set();
        appState.activeDetailTitleId = null;
        panelLayout.updatePanelLayout();
        expect(frame.dataset.view).toBe("idle");
    });

    it("names an unscoped URL Tabularr", () => {
        panelLayout.updateMediaTableDocumentTitle();

        expect(document.title).toBe("Tabularr");
    });

    it.each(["/tv/Shows/Season 01/", "C:\\TV\\Shows\\Season 01\\"])("names the last folder in the URL %s", (path) => {
        history.replaceState({}, "", `/media?path=${encodeURIComponent(path)}`);

        panelLayout.updateMediaTableDocumentTitle();

        expect(document.title).toBe("Season 01 - Tabularr");
    });

    it("names the title a title address opens rather than its folder", () => {
        history.replaceState({}, "", "/media/title/42/bobs-burgers");

        panelLayout.updateMediaTableDocumentTitle("Bob's Burgers");

        expect(document.title).toBe("Bob's Burgers - Tabularr");
    });

    it.each([null, "/tv/Folder & More"])("keeps the URL title through library, selection and detail changes for %s", (path) => {
        history.replaceState({}, "", path === null ? "/media" : `/media?path=${encodeURIComponent(path)}`);
        panelLayout.updateMediaTableDocumentTitle();
        document.getElementById("library-stats-panel").innerHTML = '<section data-library-id="7" data-library-name="Movies"></section>';
        document.getElementById("media-detail-panel").innerHTML = '<section class="media-detail"><h2>Severance S01E02</h2></section>';
        appState.activeDetailRowId = 42;
        appState.selectedRowIds = new Set([42]);

        panelLayout.updatePanelLayout();
        panelLayout.updateMediaTableDocumentTitle();
        expect(document.title).toBe(path === null ? "Tabularr" : "Folder & More - Tabularr");

        appState.activeDetailRowId = null;
        appState.selectedRowIds = new Set();
        panelLayout.updatePanelLayout();
        expect(document.title).toBe(path === null ? "Tabularr" : "Folder & More - Tabularr");
    });

    it("shows the library view when nothing is selected and nothing is open", () => {
        panelLayout.updatePanelLayout();

        expect(visible()).toEqual({idle: true, details: false, selection: false});
    });

    it("shows the details once a row or a title is open", () => {
        appState.activeDetailRowId = 42;
        panelLayout.updatePanelLayout();
        expect(visible()).toEqual({idle: false, details: true, selection: false});

        appState.activeDetailRowId = null;
        appState.activeDetailTitleId = 7;
        panelLayout.updatePanelLayout();
        expect(visible()).toEqual({idle: false, details: true, selection: false});
    });

    /** A selection of several files is what the user is about to act on, so it wins the panel. */
    it("gives two or more selected files the selection band, even while a row is open", () => {
        appState.activeDetailRowId = 42;
        appState.selectedRowIds = new Set([42, 43]);

        panelLayout.updatePanelLayout();

        expect(visible()).toEqual({idle: false, details: false, selection: true});
    });

    it("gives a selected folder and every matching file the selection band", () => {
        appState.selectedFolderPaths = new Set(["/tv/Severance"]);
        panelLayout.updatePanelLayout();
        expect(visible().selection).toBe(true);

        appState.selectedFolderPaths = new Set();
        appState.selectAllMatching = true;
        panelLayout.updatePanelLayout();
        expect(visible().selection).toBe(true);
    });

    /** One selected file shows its details, which the detail panel loads on the event. */
    it("asks for the details of one selected file and keeps the details meanwhile", () => {
        appState.activeDetailRowId = 41;
        appState.selectedRowIds = new Set([42]);

        panelLayout.updatePanelLayout();

        expect(visible()).toEqual({idle: false, details: true, selection: false});
        expect(events.filter((event) => event.type === "media-panel:show-file")).toEqual([{type: "media-panel:show-file", detail: {fileId: 42}}]);
    });

    it("asks nothing when the one selected file is the one open", () => {
        appState.activeDetailRowId = 42;
        appState.selectedRowIds = new Set([42]);

        panelLayout.updatePanelLayout();

        expect(events.some((event) => event.type === "media-panel:show-file")).toBe(false);
    });

    it("announces each layout it chooses", () => {
        appState.selectedRowIds = new Set([1, 2]);

        panelLayout.updatePanelLayout();

        expect(events).toEqual([{type: "media-panel:layout", detail: {layout: "selection"}}]);
    });

    it("honors a view named outright, but a late detail yields to a due selection band", () => {
        panelLayout.updatePanelLayout("idle");
        expect(visible()).toEqual({idle: true, details: false, selection: false});

        panelLayout.updatePanelLayout("details");
        expect(visible()).toEqual({idle: false, details: true, selection: false});

        appState.selectedRowIds = new Set([1, 2, 3]);
        panelLayout.updatePanelLayout("details");
        expect(visible()).toEqual({idle: false, details: false, selection: true});
    });

    it("does nothing at all on a page with no panel frame", () => {
        document.body.innerHTML = "";

        expect(() => panelLayout.updatePanelLayout()).not.toThrow();
        expect(events).toEqual([]);
    });

    /** The library view is optional; the other two are the frame. */
    it("still switches when the library view is absent", () => {
        document.getElementById("library-stats-panel").remove();

        panelLayout.updatePanelLayout("details");

        expect(document.getElementById("media-detail-panel").hidden).toBe(false);
        expect(document.getElementById("media-actions-panel").hidden).toBe(true);
    });

    it("asks the selection band to read the summary again", () => {
        panelLayout.refreshSelectionBand();

        expect(events).toEqual([{type: "media-panel:selection", detail: null}]);
    });
});
