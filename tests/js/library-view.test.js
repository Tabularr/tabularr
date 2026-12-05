/**
 * The view a library selection shows on the Media page, and the person's own view beside it.
 *
 * Mirrors: web/assets/js/app/library-view.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

const BY_ID = {
    3: {view: "flat", name: "Movies"},
    4: {view: "folder", name: "TV Shows"},
    5: {view: "folder", name: "Anime"},
};

/**
 * Draws the toolbar's view buttons and the hidden fields the controls read, and loads the module
 * with the page's bootstrap, which control-registry reads when it loads.
 *
 * @param {{view: string, libraries: string, own: string, shown: boolean, gate?: string}} page
 */
async function loadPage(page) {
    document.body.innerHTML = `
        <input type="hidden" id="filter-library-ids" value="${page.libraries}">
        <input type="hidden" id="filter-work-folder-id" value="">
        <input type="hidden" id="filter-view" value="${page.view}">
        <input type="hidden" id="view-mode" value="${page.view}">
        <div class="segmented-control view-toggle-group" role="group" aria-label="View mode">
            ${["flat", "folder", "tree", "posters"].map((view) => {
                const name = view[0].toUpperCase() + view.slice(1) + " View";
                return `<button type="button" class="view-toggle-btn${view === page.view ? " is-active" : ""}" data-view="${view}" data-tooltip="${name}" aria-label="${name}"></button>`;
            }).join("")}
        </div>`;
    window.mediaUiBootstrap = {
        controlRegistry: [
            {key: "view", domId: "view-mode", queryParam: "view", settingKey: "media_table.last_view", scope: "persistent", gate: "ui.default_view_mode", multiValue: false, inShareableUrl: false, default: "folder"},
            {key: "library", domId: "filter-library-ids", queryParam: "library_ids", settingKey: "media_table.last_library_ids", scope: "persistent", gate: "ui.default_library", multiValue: true, inShareableUrl: false, default: "__all__"},
        ],
        controlGates: {"ui.default_view_mode": page.gate ?? "last_used", "ui.default_library": "last_used"},
        libraryView: {by_id: BY_ID, own: page.own, shown: page.shown},
    };
    vi.resetModules();
    const registry = await import("app/control-registry");
    const libraryView = await import("app/library-view");
    libraryView.initLibraryView();
    return {registry, libraryView};
}

/** @param {string} ids */
function pickLibraries(ids) {
    /** @type {HTMLInputElement} */ (document.getElementById("filter-library-ids")).value = ids;
}

function shownView() {
    return /** @type {HTMLInputElement} */ (document.getElementById("view-mode")).value;
}

function activeButton() {
    return /** @type {HTMLElement} */ (document.querySelector(".view-toggle-btn.is-active")).dataset.view;
}

function indicator() {
    const group = /** @type {HTMLElement} */ (document.querySelector(".view-toggle-group"));
    const active = /** @type {HTMLElement} */ (group.querySelector(".view-toggle-btn.is-active"));
    return {on: group.classList.contains("is-library-view"), tooltip: active.dataset.tooltip, label: active.getAttribute("aria-label")};
}

describe("the view a library selection shows", () => {
    afterEach(() => {
        document.body.innerHTML = "";
        delete window.mediaUiBootstrap;
    });

    it("names the view one library names, or the one several agree on, and none otherwise", async () => {
        const {libraryView} = await loadPage({view: "tree", libraries: "", own: "tree", shown: false});

        expect(libraryView.viewForSelection([3], BY_ID)).toEqual({view: "flat", libraries: ["Movies"]});
        expect(libraryView.viewForSelection([4, 5], BY_ID)).toEqual({view: "folder", libraries: ["TV Shows", "Anime"]});
        expect(libraryView.viewForSelection([], BY_ID)).toBeNull();
        expect(libraryView.viewForSelection([9], BY_ID)).toBeNull();
        expect(libraryView.viewForSelection([3, 4], BY_ID)).toBeNull();
        expect(libraryView.viewForSelection([4, 9], BY_ID)).toBeNull();
    });

    it("marks the view buttons while a library's view shows, and never remembers that view as the person's own", async () => {
        const {registry} = await loadPage({view: "flat", libraries: "3", own: "tree", shown: true});

        expect(indicator()).toEqual({on: true, tooltip: "Flat View, set by the Movies library.", label: "Flat View, set by the Movies library."});
        expect(registry.collectPersistedPayload().get("view")).toBe("tree");
    });

    it("switches to each library's view, back to the person's own, and to the library's again", async () => {
        const {registry, libraryView} = await loadPage({view: "folder", libraries: "4", own: "tree", shown: true});

        pickLibraries("3");
        expect(libraryView.settleLibraryView()).toBe(true);
        expect([shownView(), activeButton(), indicator().on]).toEqual(["flat", "flat", true]);
        expect(registry.collectPersistedPayload().get("view")).toBe("tree");

        pickLibraries("");
        libraryView.settleLibraryView();
        expect([shownView(), activeButton(), indicator()]).toEqual(["tree", "tree", {on: false, tooltip: "Tree View", label: "Tree View"}]);
        expect(registry.collectPersistedPayload().get("view")).toBe("tree");

        pickLibraries("4,5");
        libraryView.settleLibraryView();
        expect([shownView(), indicator().tooltip]).toEqual(["folder", "Folder View, set by the TV Shows and Anime libraries."]);

        expect(libraryView.settleLibraryView()).toBe(false);
    });

    it("lets a view picked by hand count until the next library selection, without changing the person's own view", async () => {
        const {registry, libraryView} = await loadPage({view: "flat", libraries: "3", own: "tree", shown: true});

        libraryView.noteViewPicked("posters");
        expect(indicator().on).toBe(false);
        expect(registry.collectPersistedPayload().get("view")).toBe("tree");
        expect(libraryView.settleLibraryView()).toBe(false);

        pickLibraries("");
        libraryView.settleLibraryView();
        expect(shownView()).toBe("tree");

        pickLibraries("3");
        libraryView.settleLibraryView();
        expect([shownView(), indicator().on]).toEqual(["flat", true]);
    });

    it("takes a view picked by hand outside a library's view as the person's own", async () => {
        const {registry, libraryView} = await loadPage({view: "tree", libraries: "", own: "tree", shown: false});

        /** @type {HTMLInputElement} */ (document.getElementById("view-mode")).value = "posters";
        libraryView.noteViewPicked("posters");
        expect(registry.collectPersistedPayload().get("view")).toBe("posters");

        pickLibraries("3");
        libraryView.settleLibraryView();
        pickLibraries("9");
        libraryView.settleLibraryView();
        expect(shownView()).toBe("posters");
    });

    it("leaves a view the address named, which the page did not take from the library", async () => {
        await loadPage({view: "posters", libraries: "3", own: "tree", shown: false});

        expect([shownView(), indicator().on]).toEqual(["posters", false]);
    });

    it("leaves the view alone in a work folder, which has no library selection", async () => {
        const {libraryView} = await loadPage({view: "tree", libraries: "", own: "tree", shown: false});

        /** @type {HTMLInputElement} */ (document.getElementById("filter-work-folder-id")).value = "12";
        pickLibraries("3");
        expect(libraryView.settleLibraryView()).toBe(false);
        expect(shownView()).toBe("tree");
    });
});

describe("the page without the library views", () => {
    beforeEach(() => {
        document.body.innerHTML = '<input type="hidden" id="view-mode" value="folder">';
        window.mediaUiBootstrap = {controlRegistry: [], controlGates: {}};
    });

    afterEach(() => {
        document.body.innerHTML = "";
        delete window.mediaUiBootstrap;
    });

    it("changes nothing", async () => {
        vi.resetModules();
        const libraryView = await import("app/library-view");
        libraryView.initLibraryView();

        expect(libraryView.settleLibraryView()).toBe(false);
        expect(/** @type {HTMLInputElement} */ (document.getElementById("view-mode")).value).toBe("folder");
    });
});
