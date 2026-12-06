/**
 * The menu of a tag row on the Title Tags page, and the workspace dialog it opens.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/confirm", () => ({confirmAsk: vi.fn(), confirmDialog: vi.fn()}));

/** @type {any} */ let combobox;
/** @type {any} */ let confirmModule;
/** @type {any} */ let dialogs;
/** @type {any} */ let menu;

const WORKSPACE_MODAL = `
<div id="ttag-workspace-modal" class="modal-backdrop" hidden>
  <h2 id="ttag-workspace-modal-title">Workspace</h2>
  <input type="hidden" id="ttag-workspace-tag-key" value="">
  <input type="hidden" id="ttag-workspace-id" value="">
  <input type="text" id="ttag-workspace-name">
  <div id="ttag-workspace-column"></div>
  <div id="ttag-workspace-view"></div>
  <div class="ttag-check-list" id="ttag-workspace-styles"></div>
  <div class="inline-status" data-ttag-message></div>
</div>`;

const PRESETS = {
    tags: [],
    columns: [{id: "c1", label: "Wide"}, {id: "c2", label: "Minimal"}],
    styles: [{id: "s1", label: "Compact rows"}, {id: "s2", label: "Poster art"}],
};

async function load() {
    vi.resetModules();
    document.body.replaceWith(document.createElement("body"));
    combobox = await import("app/combobox");
    confirmModule = await import("app/confirm");
    dialogs = await import("app/settings-title-tags-dialogs");
    menu = await import("app/settings-title-tags-tag-menu");
}

/** A tag row as pane-tags.php renders it, with its menu. */
function page(data, options) {
    const attributes = Object.entries(Object.assign({"data-ttag-tag-id": "7", "data-ttag-key": "anime", "data-ttag-label": "Anime"}, data || {}))
        .map(([key, value]) => `${key}="${value}"`).join(" ");
    document.body.innerHTML = `<table><tbody><tr data-tag-id="7" ${attributes}><td>
        <div id="menu-7" class="ttag-actions-combo" data-ttag-menu="tag"
             data-ttag-combo='${JSON.stringify({options: options.map((value) => ({value: value, label: value}))})}'></div>
        </td></tr></tbody></table>` + WORKSPACE_MODAL;
    combobox.createComboBox({container: document.getElementById("ttag-workspace-column"), options: [], selectedValue: "", registryId: "ttag-workspace-column"});
    combobox.createComboBox({
        container: document.getElementById("ttag-workspace-view"),
        options: [{value: "flat", label: "Flat View"}, {value: "folder", label: "Folder View"}, {value: "tree", label: "Tree View"}],
        selectedValue: "flat",
        registryId: "ttag-workspace-view",
    });
    dialogs.initTitleTagDialogs();
    menu.initTitleTagMenu();
}

function choose(action) {
    combobox.getCombobox("menu-7").setValue(action);
}

beforeEach(async () => {
    await load();
    global.fetch = vi.fn().mockResolvedValue({ok: true, json: () => Promise.resolve(PRESETS)});
    window.htmx = {ajax: vi.fn()};
});

afterEach(() => {
    delete window.htmx;
    vi.clearAllMocks();
});

/**
 * A link row of a connection's Imported list as pane-app.php renders it: its own id is the
 * link's, and its tag's id is in `data-ttag-tag-id`.
 *
 * @param {string[]} options
 */
function linkPage(options) {
    document.body.innerHTML = `<table><tbody><tr data-tag-id="10" data-ttag-tag-id="7" data-ttag-key="anime" data-ttag-label="Anime"
        data-mapping-id="10" data-connection-id="3" data-remote-key="12"><td>
        <div id="menu-7" class="ttag-actions-combo" data-ttag-menu="link"
             data-ttag-combo='${JSON.stringify({options: options.map((value) => ({value: value, label: value}))})}'></div>
        </td></tr></tbody></table>` + WORKSPACE_MODAL;
    dialogs.initTitleTagDialogs();
    menu.initTitleTagMenu();
}

describe("the menu of a link", () => {
    it("acts on the tag the link reaches, not on the link's own id", () => {
        linkPage(["edit"]);

        choose("edit");

        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/partials/tags/editor?id=7", {target: "#ctx-dialog-anchor", swap: "innerHTML"});
    });

    it("sets the link's direction and answers with the connection's pane", () => {
        linkPage(["direction:bidirectional"]);

        choose("direction:bidirectional");

        expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/links/direction-many", expect.objectContaining({
            target: "#ttag-pane",
            values: expect.objectContaining({connection_id: "3", "mapping_ids[]": ["10"], direction: "bidirectional"}),
        }));
    });

    it("asks the server's Unlink question for the link", async () => {
        const question = {title: "Unlink from Sonarr", message: "Anime stays, with its other links."};
        global.fetch = vi.fn().mockResolvedValue({ok: true, status: 200, json: () => Promise.resolve({ok: true, confirm: question})});
        confirmModule.confirmAsk.mockResolvedValue({confirmed: false, checkboxChecked: false, toggles: {}});
        linkPage(["unlink"]);

        choose("unlink");

        await vi.waitFor(() => expect(confirmModule.confirmAsk).toHaveBeenCalledWith(question));
        expect(global.fetch).toHaveBeenCalledWith("/ui/tags/unlink-preview?connection_id=3&remote_key=12", expect.anything());
    });
});

describe("the tag menu", () => {
    it("opens the tag editor and its Merge Into step in the dialog anchor", () => {
        page({}, ["edit", "merge"]);

        choose("edit");
        choose("merge");

        expect(window.htmx.ajax).toHaveBeenNthCalledWith(1, "GET", "/partials/tags/editor?id=7", {target: "#ctx-dialog-anchor", swap: "innerHTML"});
        expect(window.htmx.ajax).toHaveBeenNthCalledWith(2, "GET", "/partials/tags/editor/7/merge", {target: "#ctx-dialog-anchor", swap: "innerHTML"});
    });

    it("archives through the selection route, which answers with the pane", () => {
        page({}, ["archive"]);

        choose("archive");

        expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/archive-many", expect.objectContaining({
            target: "#ttag-pane",
            values: expect.objectContaining({"tag_ids[]": "7", archived: "1"}),
        }));
    });

    /** The question is the server's, since only it knows what the delete removes or what stops it. */
    it("asks the server's Delete Tag question rather than deleting at once", async () => {
        const question = {title: "Delete Tag", message: "Anime is removed from 1 title and deleted."};
        global.fetch = vi.fn().mockResolvedValue({ok: true, status: 200, json: () => Promise.resolve({ok: true, blocked: false, confirm: question})});
        confirmModule.confirmAsk.mockResolvedValue({confirmed: false, checkboxChecked: false, toggles: {}});
        page({}, ["delete"]);

        choose("delete");

        await vi.waitFor(() => expect(confirmModule.confirmAsk).toHaveBeenCalledWith(question));
        expect(global.fetch).toHaveBeenCalledWith("/ui/tags/delete-preview?id=7", expect.anything());
        expect(confirmModule.confirmDialog).not.toHaveBeenCalled();
        expect(window.htmx.ajax).not.toHaveBeenCalledWith("POST", "/ui/tags/delete", expect.anything());
    });

    /** The workspace has its own id, and posting the tag's would delete nothing. */
    it("deletes the workspace by its own id, leaving the tag alone", async () => {
        page({"data-ttag-workspace-id": "4"}, ["workspace-delete"]);
        confirmModule.confirmDialog.mockResolvedValue(true);

        choose("workspace-delete");

        await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/workspace/delete", expect.objectContaining({
            values: expect.objectContaining({workspace_id: "4"}),
        })));
        expect(window.htmx.ajax.mock.calls[0][2].values).not.toHaveProperty("id");
    });

    it("opens the Media Table on the tag", () => {
        const realLocation = window.location;
        Object.defineProperty(window, "location", {configurable: true, value: {href: ""}});
        try {
            page({"data-ttag-browse-url": "/media?temp_filters=anime"}, ["browse"]);

            choose("browse");

            expect(window.location.href).toBe("/media?temp_filters=anime");
        } finally {
            Object.defineProperty(window, "location", {configurable: true, value: realLocation});
        }
    });
});

describe("the workspace dialog", () => {
    async function openWorkspace(data) {
        page(data, ["workspace"]);
        choose("workspace");
        await vi.waitFor(() => expect(document.querySelectorAll("#ttag-workspace-styles input").length).toBeGreaterThan(0));
    }

    it("leads the column list with Current Columns, then the presets", async () => {
        await openWorkspace({});

        expect(combobox.getCombobox("ttag-workspace-column").getOptions()).toEqual([
            {value: "", label: "Current Columns"},
            {value: "c1", label: "Wide"},
            {value: "c2", label: "Minimal"},
        ]);
    });

    it("checks exactly the style presets the workspace carries", async () => {
        await openWorkspace({"data-ttag-workspace-styles": "s2"});

        expect(Array.from(document.querySelectorAll("#ttag-workspace-styles input"), (box) => [box.name, box.value, box.checked])).toEqual([
            ["style_preset_ids[]", "__all__", false],
            ["style_preset_ids[]", "s1", false],
            ["style_preset_ids[]", "s2", true],
        ]);
    });

    it("keeps hidden presets, under their heading and with a badge", async () => {
        global.fetch = vi.fn().mockResolvedValue({ok: true, json: () => Promise.resolve({
            tags: [],
            columns: [{id: "c1", label: "Wide", hidden: false}, {id: "c2", label: "Minimal", hidden: true}],
            styles: [{id: "s1", label: "Compact rows", hidden: false}, {id: "s2", label: "Poster art", hidden: true}],
        })});
        await openWorkspace({"data-ttag-workspace-styles": "s2"});

        expect(combobox.getCombobox("ttag-workspace-column").getOptions()).toEqual([
            {value: "", label: "Current Columns"},
            {value: "c1", label: "Wide"},
            {value: "c2", label: "Minimal", group: "Hidden"},
        ]);
        expect(Array.from(document.querySelectorAll("#ttag-workspace-styles label"), (label) => [
            label.querySelector(".badge")?.textContent ?? "", label.querySelector("input").checked,
        ])).toEqual([["", false], ["", false], ["Hidden", true]]);
    });

    it("checks All Styles alone, and it clears and disables the single presets", async () => {
        await openWorkspace({"data-ttag-workspace-styles": "s1"});
        const [all, s1] = Array.from(document.querySelectorAll("#ttag-workspace-styles input"));
        expect(all.closest("label").textContent.trim()).toBe("All Styles");

        all.checked = true;
        all.dispatchEvent(new Event("change", {bubbles: true}));

        expect(s1.checked).toBe(false);
        expect(s1.disabled).toBe(true);
    });

    it("fills Edit Workspace from the row", async () => {
        await openWorkspace({
            "data-ttag-workspace-id": "4",
            "data-ttag-workspace-name": "Anime, by folder",
            "data-ttag-workspace-column": "c2",
            "data-ttag-workspace-view": "folder",
        });

        expect(document.getElementById("ttag-workspace-modal-title").textContent).toBe("Edit Workspace");
        expect(document.getElementById("ttag-workspace-id").value).toBe("4");
        expect(document.getElementById("ttag-workspace-tag-key").value).toBe("anime");
        expect(document.getElementById("ttag-workspace-name").value).toBe("Anime, by folder");
        expect(combobox.getCombobox("ttag-workspace-column").getValue()).toBe("c2");
        expect(combobox.getCombobox("ttag-workspace-view").getValue()).toBe("folder");
    });

    it("titles the dialog Create Workspace for a tag with none, and rebuilds the styles on each open", async () => {
        await openWorkspace({});
        choose("workspace");
        await vi.waitFor(() => expect(global.fetch).toHaveBeenCalledTimes(2));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(document.getElementById("ttag-workspace-modal-title").textContent).toBe("Create Workspace");
        expect(document.querySelectorAll("#ttag-workspace-styles input")).toHaveLength(3);
    });
});
