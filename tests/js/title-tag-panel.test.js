import {afterEach, describe, expect, it, vi} from "vitest";
import {dismissContextMenu, showFolderContextMenu} from "app/context-menus";
import {initTitleTagPanel, openTitleCommands} from "app/title-tag-panel";
import {initSharedTitleTagModal, initTitleTagEditorPicker} from "app/title-tag-modal";
import {pathNavJumpTo, pathNavOpenTitle} from "app/path-nav";
import {initTitleEditModal} from "app/title-edit-modal";
import {appState} from "app/state";
import {dialogAddress} from "./support/dialog-request.js";

vi.mock("app/grid-row-element", () => import("./support/grid-row-copies-fixture.js"));
vi.mock("app/path-nav", async (importOriginal) => ({
    ...await importOriginal(),
    pathNavJumpTo: vi.fn(),
    pathNavOpenTitle: vi.fn(),
}));

afterEach(() => {
    dismissContextMenu();
    document.body.innerHTML = "";
    delete document.body.dataset.libraryReadOnly;
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

/**
 * The band's title commands button, as band.php renders it.
 * @param {Record<string, string>} [attributes]
 */
function titleButton(attributes = {}) {
    const values = {
        "data-media-title-id": "42",
        "data-title-name": "Severance",
        "data-title-path": "/media/Series/Show (2020)",
        "data-title-summary": "19 files · 2 seasons",
        "data-title-file-count": "19",
        "data-file-view": "1",
        ...attributes,
    };
    const attrs = Object.entries(values).map(([name, value]) => `${name}='${value}'`).join(" ");
    return `<button type="button" data-action="title-commands.open" aria-expanded="false" ${attrs}></button>`;
}

/** Opens the menu from the button on the page and returns it. */
function openMenu() {
    openTitleCommands(document.querySelector('[data-action="title-commands.open"]'));
    return /** @type {HTMLElement} */ (document.querySelector(".ctx-menu"));
}

/** The labels of the menu's own rows, without the rows of their submenus. */
function rowLabels(menu) {
    return Array.from(menu.children)
        .filter((node) => node.classList.contains("menu-item"))
        .map((node) => {
            const row = /** @type {HTMLElement} */ (node.cloneNode(true));
            row.querySelector(".ctx-submenu")?.remove();
            return row.textContent.trim();
        });
}

/**
 * A menu's rows below its heading, in order: a row as its label and whether it is off, a separator
 * as a line, and a submenu's rows indented under it.
 *
 * @param {Element} menu
 * @param {string} [indent]
 * @returns {string[]}
 */
function menuShape(menu, indent = "") {
    return Array.from(menu.children).flatMap((node) => {
        if (node.classList.contains("menu-sep")) {
            return [`${indent}---`];
        }
        if (!node.classList.contains("menu-item")) {
            return [];
        }
        const row = /** @type {HTMLElement} */ (node.cloneNode(true));
        row.querySelector(".ctx-submenu")?.remove();
        const submenu = node.querySelector(":scope > .ctx-submenu");
        return [
            indent + row.textContent.trim() + (node.classList.contains("is-disabled") ? " (off)" : ""),
            ...(submenu ? menuShape(submenu, indent + "    ") : []),
        ];
    });
}

/** The labels of one submenu's rows. */
function submenuLabels(menu, name) {
    const parent = Array.from(menu.querySelectorAll(":scope > .ctx-submenu-parent"))
        .find((node) => node.firstElementChild?.nextSibling?.textContent?.trim().startsWith(name));
    return Array.from(parent.querySelectorAll(".ctx-submenu > .menu-item")).map((row) => row.textContent.trim());
}

/**
 * Asserts the last dialog load is the Delete dialog on title 42 in Titles.
 * @param {import("vitest").Mock} ajax
 */
function expectDeleteDialogOnTitle42(ajax) {
    const call = ajax.mock.calls.at(-1);
    expect(call[0]).toBe("POST");
    expect(call[2]).toMatchObject({target: "#ctx-dialog-anchor", swap: "innerHTML"});
    const address = new URL(dialogAddress(call), "http://app.test");
    expect(address.pathname).toBe("/partials/ctx-dialog/trash");
    expect(address.searchParams.getAll("titles[]")).toEqual(["42"]);
    expect(address.searchParams.get("mode")).toBe("titles");
    expect(address.searchParams.getAll("files[]")).toEqual([]);
}

/** Clicks the row with this action. */
function choose(menu, selector) {
    menu.querySelector(selector).dispatchEvent(new MouseEvent("click", {bubbles: true, cancelable: true}));
}


/** Where a series' card stands on Episode Matching, as the band's button and the menu's read of the rows carry it. */
const PLACE = {url: "/metadata-matches/episodes?view=orders&group=needs&q=tmdb-3719", tooltip: "Opens Episode: No Match (No Perfect Match) on the Metadata Matches page"};

describe("media detail title tags", () => {
    it("opens the overflow popup for keyboard users and keeps its tag links clickable", () => {
        document.body.innerHTML = `<div class="title-tag-lane">
            <span class="title-tag-chip title-tag-overflow" data-title-tag-hover tabindex="0"
                  role="button" aria-expanded="false">
                <span class="title-tag-chip-label">+6</span>
                <span class="chip-tooltip chip-tooltip--pinned" data-title-tag-hover-panel hidden>
                    <span class="chip-tooltip-title">More title tags</span>
                    <span class="title-tag-tooltip-chips"><a href="/media?tag=anime" data-temp-filter>Anime</a></span>
                </span>
            </span>
        </div>`;
        initTitleTagPanel();
        const trigger = document.querySelector("[data-title-tag-hover]");
        const panel = document.querySelector("[data-title-tag-hover-panel]");

        trigger.focus();
        expect(panel.hidden).toBe(false);
        expect(trigger.getAttribute("aria-expanded")).toBe("true");
        expect(panel.querySelector("a[data-temp-filter]")?.getAttribute("href")).toBe("/media?tag=anime");

        document.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        expect(panel.hidden).toBe(true);
        expect(trigger.getAttribute("aria-expanded")).toBe("false");
        expect(document.activeElement).toBe(trigger);
    });
    it("offers the title commands in their order, under the title and its counts", () => {
        document.body.innerHTML = titleButton({
            "data-title-edit-connections": '[{"connection_id":1,"name":"Sonarr Main","type":"sonarr"},{"connection_id":4,"name":"Sonarr 4K","type":"sonarr"}]',
        });

        const menu = openMenu();

        expect(menu.querySelector(".menu-heading")?.textContent).toBe("Severance19 files · 2 seasons");
        expect(rowLabels(menu)).toEqual([
            "Open", "Open in New Tab", "Select All 19 Files",
            "Run Task", "Scan", "Edit", "View",
            "Copy", "File", "Delete Title…",
        ]);
        expect(submenuLabels(menu, "Edit")).toEqual([
            "Tracks", "Subtitles", "Release Info", "Title Metadata Choices…",
            "Title Tags…", "Title in Sonarr Main…", "Title in Sonarr 4K…",
        ]);
        expect(submenuLabels(menu, "View")).toEqual(["History", "Title History"]);
        expect(submenuLabels(menu, "File")).toEqual([
            "Upload Files…", "Move Title…", "Copy to Folder…", "Rename Folder…", "Rename Files Inside…",
        ]);
        expect(submenuLabels(menu, "Copy")).toEqual(["Folder Name", "Folder Path"]);
        expect(menu.querySelector(".menu-note")).toBeNull();
        expect(menu.querySelector(".menu-heading").dataset.tooltip).toBe("Each command covers all 19 files of the title, in any view");
    });

    /**
     * The band's menu and the right-click menu of the title's folder row are one menu. The rows
     * that act on a title where the table acts on a folder keep their own words, and selecting
     * the title's files is the band's alone.
     */
    it.each(["with a writable library", "with a read only library"])("is the Media Table's menu of the title folder, %s", async (name) => {
        const readOnly = name === "with a read only library" ? ' data-read-only="1"' : "";
        const titles = {
            ok: true,
            data: {rows: [], member: "Episode", titles: [{id: 42, episode_orders: true, episode_matching: PLACE, edit_connections: [{connection_id: 4, name: "Sonarr 4K"}]}]},
        };
        vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify(titles), {headers: {"Content-Type": "application/json"}})));
        document.body.innerHTML = `<div id="media-table-wrapper"><table><tbody><tr class="folder-row" data-path="/media/Series/Show (2020)" data-title-scope="1"${readOnly}><td class="folder-name">Show (2020)</td></tr></tbody></table></div>`
            + titleButton({
                "data-title-edit-connections": '[{"connection_id":4,"name":"Sonarr 4K","type":"sonarr"}]',
                "data-title-episode-orders": "1",
                "data-title-episode-matching": JSON.stringify(PLACE),
                ...(readOnly === "" ? {} : {"data-read-only": "1"}),
            });

        showFolderContextMenu(20, 20, "/media/Series/Show (2020)", "Show (2020)");
        const table = /** @type {HTMLElement} */ (document.querySelector(".ctx-menu"));
        await vi.waitFor(() => expect(table.textContent).toContain("Open in Episode Matching"));
        const expected = menuShape(table).map((row) => row
            .replace("Move to Folder…", "Move Title…")
            .replace("Move to Trash", "Delete Title…"));
        dismissContextMenu();

        const band = menuShape(openMenu()).filter((row) => !row.startsWith("Select All"));

        expect(band).toEqual(expected);
    });

    /**
     * One series' order is changed only on its card on Episode Matching, so the Edit submenu of a
     * series ends in Open in Episode Matching, which opens the card in the same tab, and offers no
     * Set Episode Order in Media Servers.
     */
    it("puts Open in Episode Matching last in the Edit submenu of a series, under the divider, naming the card", () => {
        document.body.innerHTML = titleButton({"data-title-episode-orders": "1", "data-title-episode-matching": JSON.stringify(PLACE), "data-title-edit-connections": "[]"});

        const menu = openMenu();

        expect(rowLabels(menu)).not.toContain("Open in Episode Matching");
        expect(submenuLabels(menu, "Edit")).toEqual([
            "Tracks", "Subtitles", "Release Info", "Title Metadata Choices…", "Title Tags…", "Open in Episode Matching",
        ]);
        const shape = menuShape(menu);
        expect(shape.slice(shape.indexOf("Edit") + 1, shape.indexOf("View"))).toEqual([
            "    Tracks", "    Subtitles", "    Release Info", "    ---",
            "    Title Metadata Choices…", "    Title Tags…", "    Open in Episode Matching",
        ]);
        const row = /** @type {HTMLElement} */ (menu.querySelector('[data-action="open-episode-matching"]'));
        expect([row.dataset.url, row.dataset.tooltip]).toEqual([PLACE.url, PLACE.tooltip]);
    });

    /**
     * A button that opens a series' card never depends on a media server holding the series, so a
     * series no media server holds, whose band says so with `data-title-episode-orders="0"`, gets
     * Open in Episode Matching, and a series no view lists gets the note in its place.
     */
    it.each([
        ["the button", PLACE, "Open in Episode Matching"],
        ["the note", {why: "Episode Matching does not list this series yet, because Tabularr has not compared its files with the episode orders of TMDB and TVDB."}, "Episode Matching does not list this series yet, because Tabularr has not compared its files with the episode orders of TMDB and TVDB."],
    ])("gives a series that no media server holds %s of Episode Matching", (_name, place, shown) => {
        document.body.innerHTML = titleButton({"data-title-episode-orders": "0", "data-title-episode-matching": JSON.stringify(place), "data-title-edit-connections": "[]"});

        const menu = openMenu();

        const rows = [...submenuLabels(menu, "Edit"), ...Array.from(menu.querySelectorAll(".ctx-submenu .menu-note")).map((note) => note.textContent)];
        expect(rows).toContain(shown);
        expect(rows).not.toContain("Set Episode Order in Media Servers…");
    });

    it("says why a series that Episode Matching does not list has no Open in Episode Matching", () => {
        const why = "Episode Matching does not list this series yet, because Tabularr has not compared its files with the episode orders of TMDB and TVDB.";
        document.body.innerHTML = titleButton({"data-title-episode-orders": "1", "data-title-episode-matching": JSON.stringify({why}), "data-title-edit-connections": "[]"});

        const menu = openMenu();

        expect(submenuLabels(menu, "Edit")).not.toContain("Open in Episode Matching");
        expect(submenuLabels(menu, "Edit")).not.toContain("Set Episode Order in Media Servers…");
        expect(Array.from(menu.querySelectorAll(".ctx-submenu .menu-note")).map((note) => note.textContent)).toContain(why);
    });

    it("offers Metadata Matches in the Edit submenu of a movie or a series", () => {
        document.body.innerHTML = titleButton({"data-title-matches": "1", "data-title-edit-connections": "[]"});

        expect(submenuLabels(openMenu(), "Edit")).toEqual([
            "Tracks", "Subtitles", "Release Info", "Title Metadata Choices…", "Metadata Matches…", "Title Tags…",
        ]);
    });

    it("words the commands of a title of one file for that file", () => {
        document.body.innerHTML = titleButton({"data-title-summary": "1 file", "data-title-file-count": "1"});

        const menu = openMenu();

        expect(rowLabels(menu)).toContain("Select the File");
        expect(menu.querySelector(".menu-heading").dataset.tooltip).toBe("Each command covers the title's file, in any view");
    });

    // The menu sits at the window's end edge, so its submenus open toward the start.
    it("opens its submenus toward the start edge and toggles from its button", () => {
        document.body.innerHTML = titleButton();
        const button = document.querySelector("button");

        const menu = openMenu();
        expect(menu.dataset.submenus).toBe("start");
        expect(button.getAttribute("aria-expanded")).toBe("true");

        openTitleCommands(button);
        expect(document.querySelector(".ctx-menu")).toBeNull();
        expect(button.getAttribute("aria-expanded")).toBe("false");
    });

    it("opens Edit Title for the chosen connection, and its Delete Title opens the Delete dialog on that title", () => {
        document.body.innerHTML = titleButton({"data-title-edit-connections": '[{"connection_id":4,"name":"Sonarr 4K","type":"sonarr"}]'})
            + '<div id="title-tag-dialog-mount"></div><div id="ctx-dialog-anchor"></div>';
        const ajax = vi.fn(async (_method, url, request) => {
            if (url.startsWith("/partials/title/")) {
                request.target.innerHTML = '<div class="modal-backdrop" data-title-edit-dialog>'
                    + '<button type="button" data-title-edit-delete>Delete Title</button></div>';
            }
        });
        vi.stubGlobal("htmx", {ajax});

        choose(openMenu(), '[data-action="edit-title"][data-connection-id="4"]');
        expect(ajax).toHaveBeenCalledWith("GET", "/partials/title/42/edit?connection_id=4", expect.objectContaining({swap: "innerHTML"}));

        initTitleEditModal();
        document.querySelector("[data-title-edit-delete]").click();

        expect(document.querySelector("[data-title-edit-dialog]")).toBeNull();
        expectDeleteDialogOnTitle42(ajax);
    });

    it("opens Delete Title as the Delete dialog on the title, in Titles", () => {
        document.body.innerHTML = titleButton() + '<div id="ctx-dialog-anchor"></div>';
        const ajax = vi.fn();
        vi.stubGlobal("htmx", {ajax});

        choose(openMenu(), '[data-action="delete-title"]');

        expectDeleteDialogOnTitle42(ajax);
    });

    it("offers no Edit Title entry when no connection holds the title", () => {
        document.body.innerHTML = titleButton({"data-title-edit-connections": "[]"});

        expect(openMenu().querySelector('[data-action="edit-title"]')).toBeNull();
    });

    /**
     * The folder commands hand the title's folder to a dialog. With no folder they would
     * open against nothing, so they are not offered at all, but Delete still is, because it
     * addresses the title by id and needs no path.
     */
    it("keeps only the commands that need no folder when the title has none", () => {
        document.body.innerHTML = titleButton({"data-title-path": ""});

        const menu = openMenu();

        expect(rowLabels(menu)).toEqual(["Edit", "Delete Title…"]);
        expect(submenuLabels(menu, "Edit")).toEqual(["Title Metadata Choices…", "Title Tags…"]);
        // With no file editors above them, the title rows need no divider over them.
        expect(menu.querySelector(".ctx-submenu")?.firstElementChild?.classList.contains("menu-sep")).toBe(false);
        expect(menu.querySelector(".menu-note")).toBeNull();
        expect(menu.querySelector(".menu-heading .menu-item-meta")).toBeNull();
    });

    // A title's library can be read only while the install is not, and the button carries
    // that refusal as the title folder's row would. Only the general setting adds the link to
    // its switch, because a library's own access is set on Settings, Libraries.
    it.each([
        ["its library is read only", {"data-read-only": "1"}, "", "This library is read only", 0],
        ["library access is read only", {}, "1", "Library Access is read only", 1],
    ])("refuses the commands that change files while %s", (_case, attributes, globalReadOnly, reason, links) => {
        if (globalReadOnly !== "") {
            document.body.dataset.libraryReadOnly = globalReadOnly;
        }
        document.body.innerHTML = titleButton(attributes);

        const menu = openMenu();

        for (const action of ["move-title", "delete-title", "folder-bulk-rename", "folder-edit-tracks", "folder-release-info"]) {
            const row = menu.querySelector(`[data-action="${action}"]`);
            expect(row?.classList.contains("is-disabled"), action).toBe(true);
            expect(row?.getAttribute("data-tooltip"), action).toBe(reason);
        }
        for (const action of ["edit-tags", "folder-edit-subtitles", "folder-history", "go-to-title-folder"]) {
            expect(menu.querySelector(`[data-action="${action}"]`)?.classList.contains("is-disabled"), action).toBe(false);
        }
        expect(menu.querySelectorAll('a.menu-item[href="/settings/general?setting=library_read_only#safety"]')).toHaveLength(links);
    });

    it("opens the title's own address in another tab, so the tab follows a move", () => {
        document.body.innerHTML = titleButton();
        const open = vi.spyOn(window, "open").mockImplementation(() => null);

        choose(openMenu(), '[data-action="open-title-new-tab"]');

        expect(open).toHaveBeenCalledWith("/media/title/42/severance?filter_preset_id=__none__", "_blank", "noopener");
    });

    /**
     * Delete Title moves the title's files to the trash, which gives them back, so the entry
     * warns in orange rather than red, and is fenced off from the rest.
     */
    it("marks delete as a danger option behind a separator", () => {
        document.body.innerHTML = titleButton();

        const del = openMenu().querySelector('[data-action="delete-title"]');

        expect(del?.classList.contains("menu-item--danger")).toBe(true);
        expect(del?.classList.contains("menu-item--warning")).toBe(false);
        expect(del?.previousElementSibling?.classList.contains("menu-sep")).toBe(true);
    });

    // The folder commands are the right-click folder menu's own rows, over the title folder.
    it("runs a folder command over the title's folder", () => {
        document.body.innerHTML = titleButton() + '<div id="ctx-dialog-anchor"></div>';
        const ajax = vi.fn();
        vi.stubGlobal("htmx", {ajax});

        choose(openMenu(), '[data-action="folder-edit-tracks"]');

        const url = new URL(String(ajax.mock.lastCall[1]), "http://localhost");
        expect(url.pathname).toBe("/partials/ctx-dialog/edit-tracks");
        expect(url.searchParams.getAll("folder_paths[]")).toEqual(["/media/Series/Show (2020)"]);
    });

    // Selecting the folder covers the files the table has not loaded, as checking its row does.
    it("selects the title's folder", () => {
        document.body.innerHTML = titleButton();
        appState.selectedFolderPaths.clear();

        choose(openMenu(), '[data-action="select-title-files"]');

        expect([...appState.selectedFolderPaths]).toEqual(["/media/Series/Show (2020)"]);
        appState.selectedFolderPaths.clear();
    });

    it("opens the tag editor for the title, in the band's file view", () => {
        document.body.innerHTML = titleButton() + '<div id="title-tag-dialog-mount"></div><span id="title-tags-42"></span>';
        const ajax = vi.fn();
        vi.stubGlobal("htmx", {ajax});

        choose(openMenu(), '[data-action="edit-tags"]');

        expect(ajax).toHaveBeenCalledWith("GET", "/partials/title/42/tags?edit=1&file_view=1", expect.objectContaining({target: "#title-tag-dialog-mount"}));
        expect(document.querySelector("[data-title-tag-stand-in]")).toBeNull();
    });

    it("creates a tag in the shared media modal and selects it in the assignment editor", async () => {
        document.body.innerHTML = `
            <div class="title-tag-dialog-backdrop">
                <div data-title-tag-empty>No tags yet</div>
                <div id="title-tag-editor-picker"></div>
                <script type="application/json" id="title-tag-editor-config">{"name":"tag_ids[]","options":[],"selected":[],"locked":[],"exclude_url":"/ui/title/42/tags/exclude-rule","target":"#title-tags-42","csrf":"csrf-token"}</script>
                <button type="button" data-ttag-new-tag>New Tag</button>
            </div>
            <div id="ttag-tag-modal" class="modal-backdrop" data-ttag-tag-modal-context="media" hidden>
                <h2 id="ttag-tag-modal-title"></h2>
                <form id="ttag-tag-form" action="/ui/tags/save" data-ttag-media-tag-form>
                    <input id="ttag-tag-id" name="id">
                    <input id="ttag-tag-sort-order" name="sort_order">
                    <input id="ttag-tag-label" name="label">
                    <input id="ttag-tag-color" name="color">
                    <input id="ttag-tag-icon" name="icon">
                    <textarea id="ttag-tag-description" name="description"></textarea>
                    <span id="ttag-tag-key-help"></span>
                    <span id="ttag-tag-preview"></span>
                    <button id="ttag-color-trigger" type="button"><span id="ttag-color-trigger-symbol"></span></button>
                    <div id="ttag-color-popover" hidden></div>
                    <span data-ttag-message hidden></span>
                    <button type="submit">Save Tag</button>
                </form>
            </div>`;
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue({status: 200,
            ok: true,
            json: async () => ({
                ok: true,
                data: {
                    tag: {
                        id: 17,
                        tag_key: "needs-review",
                        label: "Needs review",
                        description: "Needs a human decision",
                        color: "style-violet",
                        icon: "fa-magnifying-glass",
                    },
                },
            }),
        }));

        initSharedTitleTagModal();
        initTitleTagEditorPicker();
        document.querySelector("[data-ttag-new-tag]").click();
        document.getElementById("ttag-tag-label").value = "Needs review";
        document.getElementById("ttag-tag-form").dispatchEvent(new Event("submit", {bubbles: true, cancelable: true}));

        // The new tag arrives as a token AND as the hidden input Save tags posts:
        // creating one from inside the editor without selecting it would look like
        // the create silently failed.
        await vi.waitFor(() => expect(
            document.querySelector('#title-tag-editor-picker input[type="hidden"][name]')?.value,
        ).toBe("17"));
        expect(document.querySelector("[data-title-tag-empty]")).toBeNull();
        expect(document.querySelector(".token-field-token")?.textContent).toContain("Needs review");
    });

    /**
     * A tag a rule owns shows up in the editor as a locked token. Dashed, naming
     * its rule, posting nothing. Its × is the "stop this rule for this title"
     * action that used to be a separate row of buttons under the list, so it must
     * reach the same endpoint with the same target and swap.
     */
    it("routes a locked rule token's × to the rule exclusion, not to a deselect", () => {
        document.body.innerHTML = `
            <div class="title-tag-dialog-backdrop">
                <div id="title-tag-editor-picker"></div>
                <script type="application/json" id="title-tag-editor-config">{"name":"tag_ids[]",
                    "options":[{"id":7,"label":"Anime","color":"","icon":""}],
                    "selected":[],
                    "locked":[{"id":7,"reason":"Rule: Anime titles","rule_id":4,"origin":"rule","origin_label":""}],
                    "exclude_url":"/ui/title/42/tags/exclude-rule",
                    "target":"#title-tags-42","csrf":"csrf-token"}</script>
            </div>`;
        const ajax = vi.fn();
        vi.stubGlobal("htmx", {ajax});

        initTitleTagEditorPicker();

        const token = document.querySelector("#title-tag-editor-picker .token-field-token");
        expect(token.classList.contains("is-automatic")).toBe(true);
        expect(token.dataset.tooltip).toBe("Rule: Anime titles");
        // It is not the user's assignment, so it must not be posted as one.
        expect(document.querySelector('#title-tag-editor-picker input[type="hidden"][name]')).toBeNull();

        token.querySelector(".token-field-remove").click();

        expect(ajax).toHaveBeenCalledTimes(1);
        const [method, url, options] = ajax.mock.calls[0];
        expect(method).toBe("POST");
        expect(url).toBe("/ui/title/42/tags/exclude-rule");
        expect(options.target).toBe("#title-tags-42");
        expect(options.swap).toBe("outerHTML");
        expect(options.values.rule_id).toBe("4");
    });

    it("closes the picker's open menu on the first Escape and the dialog on the second", async () => {
        document.body.innerHTML = `
            <div id="title-tag-dialog-mount"><div class="title-tag-dialog-backdrop">
                <div id="title-tag-editor-picker"></div>
                <script type="application/json" id="title-tag-editor-config">{"name":"tag_ids[]",
                    "options":[{"id":7,"label":"Anime","color":"","icon":""}],
                    "selected":[], "locked":[]}</script>
            </div></div>`;
        initTitleTagPanel();
        // The dialog arrives as a swap into its mount, which is what builds the picker and
        // puts the dialog on the Escape stack.
        document.getElementById("title-tag-dialog-mount").dispatchEvent(new CustomEvent("htmx:afterSwap", {bubbles: true}));
        const input = document.querySelector("#title-tag-editor-picker .token-field-text");
        const menu = document.querySelector("#title-tag-editor-picker .token-field-menu");
        let pageHeard = 0;
        const page = () => {
            pageHeard += 1;
        };
        document.addEventListener("keydown", page, true);
        document.addEventListener("keydown", page);
        input.focus();
        await vi.waitFor(() => expect(menu.hidden).toBe(false));

        input.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}));
        expect(menu.hidden).toBe(true);
        expect(document.querySelector(".title-tag-dialog-backdrop")).not.toBeNull();

        input.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}));
        document.removeEventListener("keydown", page, true);
        document.removeEventListener("keydown", page);
        expect(document.querySelector(".title-tag-dialog-backdrop")).toBeNull();
        expect(pageHeard).toBe(0);
    });

    it("keeps the dialog open on a save that answers with the editor again, and closes it on a save that stuck", () => {
        document.body.innerHTML = `
            <div id="title-tag-dialog-mount"><div class="title-tag-dialog-backdrop">
                <form class="title-tag-editor-form"><div id="title-tag-editor-picker"></div></form>
                <script type="application/json" id="title-tag-editor-config">{"name":"tag_ids[]","options":[],"selected":[],"locked":[]}</script>
            </div></div>`;
        initTitleTagPanel();
        const form = document.querySelector(".title-tag-editor-form");
        const answer = (retarget) => form.dispatchEvent(new CustomEvent("htmx:afterRequest", {
            bubbles: true,
            detail: {elt: form, xhr: {status: 200, getResponseHeader: (name) => (name === "HX-Retarget" ? retarget : null)}},
        }));

        answer("#title-tag-dialog-mount");
        expect(document.querySelector(".title-tag-dialog-backdrop")).not.toBeNull();

        answer(null);
        expect(document.querySelector(".title-tag-dialog-backdrop")).toBeNull();
    });

    it("says in the footer why the server refused a save, and stays open", () => {
        document.body.innerHTML = `
            <div id="title-tag-dialog-mount"><div class="title-tag-dialog-backdrop">
                <form class="title-tag-editor-form"><div id="title-tag-editor-picker"></div>
                    <div class="inline-status inline-status--sm" role="alert" data-title-tag-save-status></div></form>
                <script type="application/json" id="title-tag-editor-config">{"name":"tag_ids[]","options":[],"selected":[],"locked":[]}</script>
            </div></div>`;
        initTitleTagPanel();
        const form = document.querySelector(".title-tag-editor-form");

        form.dispatchEvent(new CustomEvent("htmx:afterRequest", {
            bubbles: true,
            detail: {elt: form, xhr: {status: 422, responseText: "<div class=\"empty-state\"><p>Sonarr Main does not reach this title.</p></div>", getResponseHeader: () => null}},
        }));

        expect(document.querySelector(".title-tag-dialog-backdrop")).not.toBeNull();
        expect(document.querySelector("[data-title-tag-save-status]")?.textContent).toBe("Sonarr Main does not reach this title.");
    });

    /** An integration-owned tag has no per-title exclusion, so it gets no × at all. */
    it("gives an integration-owned locked token no remove control", () => {
        document.body.innerHTML = `
            <div class="title-tag-dialog-backdrop">
                <div id="title-tag-editor-picker"></div>
                <script type="application/json" id="title-tag-editor-config">{"name":"tag_ids[]",
                    "options":[{"id":8,"label":"Kids","color":"","icon":""}],
                    "selected":[],
                    "locked":[{"id":8,"reason":"Sonarr: kids","rule_id":0}],
                    "exclude_url":"/ui/title/42/tags/exclude-rule",
                    "target":"#title-tags-42","csrf":"csrf-token"}</script>
            </div>`;

        initTitleTagEditorPicker();

        expect(document.querySelector("#title-tag-editor-picker .token-field-token")).not.toBeNull();
        expect(document.querySelector("#title-tag-editor-picker .token-field-remove")).toBeNull();
    });

    it("opens Move Title with the title operation mode selected", () => {
        document.body.innerHTML = titleButton() + '<div id="ctx-dialog-anchor"></div>';
        const ajax = vi.fn();
        vi.stubGlobal("htmx", {ajax});

        choose(openMenu(), '[data-action="move-title"]');

        expect(ajax).toHaveBeenCalledTimes(1);
        const url = dialogAddress(ajax.mock.calls[0]);
        expect(url).toContain("operation_mode=titles");
        expect(url, "Move Title never offers Files or Folders").toContain("title_locked=1");
        expect(url).toContain("folder_paths");
        expect(decodeURIComponent(url.replace(/\+/g, " "))).toContain("/media/Series/Show (2020)");
    });

    it.each([
        ["/media/Series/Show (2020)", "/media/Series-LQ", "/media/Series-LQ/Show (2020)"],
        ["/media/Series/AC\\DC (2020)", "/media/Series-LQ", "/media/Series-LQ/AC\\DC (2020)"],
        ["C:/media/Series/Show (2020)", "C:\\media\\Series-LQ", "C:\\media\\Series-LQ\\Show (2020)"],
        ["C:/media/Series/Show (2020)", "C:\\", "C:\\Show (2020)"],
        ["//nas/media/Series/Show (2020)", "\\\\nas\\media\\Series-LQ\\", "\\\\nas\\media\\Series-LQ\\Show (2020)"],
    ])("follows the completed title move from %s to %s", async (source, destination, target) => {
        vi.mocked(pathNavJumpTo).mockClear();
        vi.mocked(pathNavOpenTitle).mockClear();
        document.body.innerHTML = `<input id="filter-path" value="${source}">`
            + titleButton({"data-title-path": source})
            + '<div id="ctx-dialog-anchor"></div>';
        vi.stubGlobal("htmx", {ajax: vi.fn()});
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ok: true, status: 200,
            json: async () => ({ok: true, data: {job: {status: "running"}}}),
        }));

        initTitleTagPanel();
        choose(openMenu(), '[data-action="move-title"]');
        document.body.dispatchEvent(new CustomEvent("ctx:pathMoved", {detail: {
            folderPaths: [source],
            destinationPath: destination,
            jobId: 42,
        }}));
        await vi.waitFor(() => expect(fetch).toHaveBeenCalledWith("/ui/tasks/42", {credentials: "same-origin", cache: "no-store", method: "GET", headers: {}}));

        window.dispatchEvent(new CustomEvent("task-progress-event", {detail: JSON.stringify({
            task_job_id: 42,
            status: "completed",
        })}));
        // The moved title opens again, now in its new folder.
        expect(pathNavOpenTitle).toHaveBeenCalledExactlyOnceWith(42, "Severance", target);
        expect(pathNavJumpTo).not.toHaveBeenCalled();
    });
});
