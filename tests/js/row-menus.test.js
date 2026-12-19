/**
 * Tests for app/row-menus, the right-click menus of the rows outside the Media Table, and for
 * the keys of the context menu it opens with.
 *
 * Mirrors: web/assets/js/app/row-menus.js, web/assets/js/app/row-menu-lists.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/clipboard", () => ({copyText: vi.fn(() => Promise.resolve(true))}));
vi.mock("app/toast", () => ({toast: {success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn()}}));

import {copyText} from "app/clipboard";
import {createComboBox} from "app/combobox";
import {pathCopyLines} from "app/context-menus";
import {pushLayer, resetEscapeLayersForTests} from "app/escape-layers";
import {keepsBrowserMenu} from "app/row-menus";
import "app/row-menu-lists";
import {toast} from "app/toast";
import {installShortcuts} from "app/shortcuts";
import {KEYBOARD_SHORTCUTS} from "./support/keyboard-shortcuts-fixture.js";

// The bindings the app ships, without the reset that would drop the handler app/row-menus
// registered on import.
installShortcuts(KEYBOARD_SHORTCUTS);

/** @param {string} selector @returns {HTMLElement} */
const el = (selector) => /** @type {HTMLElement} */ (document.querySelector(selector));

/** The open row menu, or null. */
const menu = () => /** @type {HTMLElement | null} */ (document.querySelector(".ctx-menu"));

/** The name a menu row shows, without the rows of its submenu. @param {Element | null} row */
const nameOf = (row) => [...(row?.childNodes ?? [])]
    .filter((node) => !(node instanceof Element && node.classList.contains("ctx-submenu")))
    .map((node) => node.textContent).join("").trim();

/** The names of the open menu's own rows and headings, in order, with "|" for a separator. */
function shape() {
    const open = menu();
    if (open === null) {
        return [];
    }
    return [...open.children].map((child) => child.classList.contains("menu-sep") ? "|" : nameOf(child));
}

/**
 * Right-clicks an element and says whether the page kept the browser's menu.
 *
 * @param {Element} target
 * @param {MouseEventInit} [init]
 * @returns {boolean} whether the event was left alone
 */
function rightClick(target, init = {}) {
    return target.dispatchEvent(new MouseEvent("contextmenu", {bubbles: true, cancelable: true, clientX: 20, clientY: 30, ...init}));
}

/** @param {string} key @param {KeyboardEventInit} [init] @param {Element | null} [target] */
function press(key, init = {}, target = document.activeElement) {
    (target ?? document.body).dispatchEvent(new KeyboardEvent("keydown", {key, bubbles: true, cancelable: true, ...init}));
}

/** A task run's row of the Tasks page, with what a failed run offers. */
function taskRow({paths = true, retryOff = false, foldersOnly = false} = {}) {
    const rowPaths = foldersOnly
        ? '[{"path":"/library/Show","folder":true},{"path":"/library/Show (2019)","folder":true}]'
        : '[{"path":"/library/Show/Season 01","folder":true},{"path":"/library/Movie/Movie.mkv","folder":false}]';
    document.body.innerHTML = `
        <div class="td-list">
            <div id="run" data-row-menu="task-run" data-row-name="Convert to MKV #41"
                 ${paths ? `data-row-paths='${rowPaths}'` : ""}>
                <span class="title">Convert to MKV <a href="/tasks?job=40">#40</a></span>
                <input type="text" class="note" value="note">
                <button type="button" data-row-action="run-again" title="${retryOff ? "Library Access is read only" : "Run Again"}" ${retryOff ? "disabled" : ""}><i class="fa-solid fa-rotate-right"></i></button>
                <button type="button" data-row-action="monitor" title="Per-file progress"><i class="fa-solid fa-chart-line"></i></button>
                <button type="button" data-row-action="log" title="View Log"><i class="fa-solid fa-file-lines"></i></button>
            </div>
        </div>`;
}

describe("a row's right-click menu", () => {
    afterEach(() => {
        if (document.querySelector(".ctx-menu")) {
            press("Escape", {}, document.body);
        }
        document.body.innerHTML = "";
        delete document.body.dataset.clientMounts;
        window.getSelection()?.removeAllRanges();
        vi.clearAllMocks();
    });

    it("opens the row's actions at the mouse, in the Media Table's groups", () => {
        taskRow();

        expect(rightClick(el("#run .title"))).toBe(false);

        expect(shape()).toEqual(["Convert to MKV #41", "|", "Open Task Monitor", "View Log", "|", "Run Again", "|", "Copy Full Path", "Copy Folder Path"]);
        // The two copy rows stand in the menu itself, with no Copy submenu to open.
        expect(menu()?.querySelector(".ctx-submenu")).toBeNull();
        // A screen reader names the menu by its row, as it names a menu by the button it hangs from.
        expect(menu()?.getAttribute("aria-label")).toBe("Convert to MKV #41");
        expect(menu()?.style.left).toBe("20px");
        expect(el("#run").classList.contains("is-menu-row")).toBe(true);
    });

    it("offers Retry Blocked Files on a run with blocked files, between the failed and the deferred ones", () => {
        taskRow({paths: false});
        el("#run").insertAdjacentHTML("beforeend", `
            <button type="button" data-row-action="retry-deferred" title="Retry 2 deferred files"></button>
            <button type="button" data-row-action="retry-blocked" title="Retry 1,328 blocked files"></button>
            <button type="button" data-row-action="retry-failed" title="Retry failed files"></button>`);

        rightClick(el("#run .title"));

        expect(shape()).toEqual(["Convert to MKV #41", "|", "Open Task Monitor", "View Log", "|", "Run Again", "Retry Failed Files", "Retry Blocked Files", "Retry Deferred Files"]);
    });

    it("draws a destroying item red, whether or not what it removes comes back", () => {
        document.body.innerHTML = `
            <div data-row-menu="staged-file" data-row-name="Movie.mkv">
                <span class="name">Movie.mkv</span>
                <button type="button" class="btn btn--danger sf-reject" data-row-action="reject" aria-label="Reject Movie.mkv"></button>
            </div>`;
        rightClick(el(".name"));
        const red = /** @type {HTMLElement} */ (menu()?.querySelector(".menu-item"));
        expect([red.textContent?.trim(), red.classList.contains("menu-item--warning"), red.classList.contains("menu-item--danger")])
            .toEqual(["Reject", false, true]);
    });

    it("offers no item for a control the row does not show", () => {
        taskRow({paths: false});
        el('[data-row-action="log"]').remove();

        rightClick(el("#run"));

        expect(shape()).toEqual(["Convert to MKV #41", "|", "Open Task Monitor", "|", "Run Again"]);
    });

    it("runs an item by clicking the row's control", () => {
        taskRow();
        const clicked = vi.fn();
        el('[data-row-action="monitor"]').addEventListener("click", clicked);

        rightClick(el("#run"));
        /** @type {HTMLElement} */ ([...(menu()?.querySelectorAll(".menu-item") ?? [])].find((item) => item.textContent?.includes("Open Task Monitor"))).click();

        expect(clicked).toHaveBeenCalledOnce();
        expect(menu()).toBeNull();
        expect(el("#run").classList.contains("is-menu-row")).toBe(false);
    });

    it("runs an item on the row that took its row's place while the menu was open", () => {
        taskRow();
        const before = vi.fn();
        el('[data-row-action="log"]').addEventListener("click", before);
        rightClick(el("#run .title"));

        // A live refresh draws the row again under the open menu, as the Tasks page does twice
        // a second during a run.
        el("#run").outerHTML = el("#run").outerHTML;
        const after = vi.fn();
        el('[data-row-action="log"]').addEventListener("click", after);
        /** @type {HTMLElement} */ ([...(menu()?.querySelectorAll(".menu-item") ?? [])].find((item) => item.textContent?.includes("View Log"))).click();

        expect(after).toHaveBeenCalledOnce();
        expect(before).not.toHaveBeenCalled();
    });

    it("runs nothing and says so when its row has gone, or no longer offers the item", () => {
        taskRow();
        const clicked = vi.fn();
        el('[data-row-action="log"]').addEventListener("click", clicked);
        rightClick(el("#run .title"));
        el("#run").remove();

        /** @type {HTMLElement} */ ([...(menu()?.querySelectorAll(".menu-item") ?? [])].find((item) => item.textContent?.includes("View Log"))).click();

        expect(clicked).not.toHaveBeenCalled();
        expect(toast.info).toHaveBeenCalledOnce();

        taskRow();
        rightClick(el("#run .title"));
        el("#run").outerHTML = el("#run").outerHTML.replace(/<button[^>]*data-row-action="log"[\s\S]*?<\/button>/, "");
        /** @type {HTMLElement} */ ([...(menu()?.querySelectorAll(".menu-item") ?? [])].find((item) => item.textContent?.includes("View Log"))).click();

        expect(toast.info).toHaveBeenCalledTimes(2);
    });

    it("leaves the focus on the row's control after an item picked with the mouse, for the dialog it opens to give back", () => {
        taskRow();
        rightClick(el("#run .title"));

        /** @type {HTMLElement} */ ([...(menu()?.querySelectorAll(".menu-item") ?? [])].find((item) => item.textContent?.includes("View Log"))).click();

        expect(document.activeElement).toBe(el('[data-row-action="log"]'));
    });

    it("grays out the item of a control that is off, with the control's reason", () => {
        taskRow({retryOff: true});

        rightClick(el("#run"));
        const item = /** @type {HTMLElement} */ ([...(menu()?.querySelectorAll(".menu-item") ?? [])].find((row) => row.textContent?.includes("Run Again")));

        expect(item.classList.contains("is-disabled")).toBe(true);
        expect(item.dataset.tooltip).toBe("Library Access is read only");
    });

    it("keeps the browser's menu on a link, a field, a player, selected text, and with Shift", () => {
        taskRow();

        expect(rightClick(el("#run a"))).toBe(true);
        expect(rightClick(el("#run .note"))).toBe(true);
        el("#run").insertAdjacentHTML("beforeend", "<video class=\"player\"></video>");
        expect(rightClick(el("#run .player"))).toBe(true);
        expect(rightClick(el("#run .title"), {shiftKey: true})).toBe(true);
        const range = document.createRange();
        range.selectNodeContents(el("#run .title"));
        window.getSelection()?.addRange(range);
        expect(keepsBrowserMenu(el("#run .title"))).toBe(true);
        expect(rightClick(el("#run .title"))).toBe(true);

        expect(menu()).toBeNull();
    });

    it("keeps the browser's menu outside every declared row", () => {
        taskRow();

        expect(rightClick(el(".td-list"))).toBe(true);
    });

    it("opens under the row from the Menu key with its first item focused, and Escape gives the focus back", () => {
        taskRow();
        const control = el('[data-row-action="log"]');
        control.focus();

        press("ContextMenu");

        expect(menu()).not.toBeNull();
        expect(nameOf(document.activeElement)).toBe("Open Task Monitor");
        // The contextmenu event the key fires after its keydown opens no second menu.
        expect(rightClick(control)).toBe(false);
        expect(document.querySelectorAll(".ctx-menu")).toHaveLength(1);

        press("Escape");

        expect(menu()).toBeNull();
        expect(document.activeElement).toBe(control);
    });

    it("opens from Shift+F10 too", () => {
        taskRow();
        el('[data-row-action="monitor"]').focus();

        press("F10", {shiftKey: true});

        expect(menu()).not.toBeNull();
    });

    it("moves through the menu to the copy rows with the arrow keys", () => {
        taskRow();
        el('[data-row-action="log"]').focus();
        press("ContextMenu");

        press("ArrowDown");
        expect(nameOf(document.activeElement)).toBe("View Log");
        press("ArrowDown");
        expect(nameOf(document.activeElement)).toBe("Run Again");
        press("ArrowDown");
        expect(nameOf(document.activeElement)).toBe("Copy Full Path");
        press("ArrowDown");
        expect(nameOf(document.activeElement)).toBe("Copy Folder Path");
        press("ArrowUp");
        expect(nameOf(document.activeElement)).toBe("Copy Full Path");
    });

    it("puts the client's copy rows under the client heading, in the same order", () => {
        document.body.dataset.clientMounts = JSON.stringify({"Z:": "/library"});
        taskRow();
        rightClick(el("#run"));

        const rows = shape();
        expect(rows.slice(rows.indexOf("Run Again"))).toEqual([
            "Run Again", "|", "Copy Full Path", "Copy Folder Path", "|", expect.stringMatching(/^Client/), "Copy Full Path", "Copy Folder Path",
        ]);
        const actions = [...(menu()?.querySelectorAll('[data-action^="copy-"]') ?? [])].map((row) => row.getAttribute("data-action"));
        expect(actions).toEqual(["copy-paths", "copy-basepath", "copy-paths-client", "copy-basepath-client"]);
    });

    // Copy Full Path of a folder copies the same text as Copy Folder Path, so a row whose every
    // path is a folder, as each row of Metadata Matches is, offers Copy Folder Path alone.
    it("offers Copy Folder Path alone when every path of the row is a folder", async () => {
        taskRow({foldersOnly: true});
        rightClick(el("#run"));

        const rows = shape();
        expect(rows.slice(rows.indexOf("Run Again"))).toEqual(["Run Again", "|", "Copy Folder Path"]);

        /** @type {HTMLElement} */ (menu()?.querySelector('[data-action="copy-basepath"]')).click();
        await vi.waitFor(() => expect(copyText).toHaveBeenCalled());
        expect(copyText).toHaveBeenCalledWith("/library/Show\n/library/Show (2019)");
    });

    it("offers the client's Copy Folder Path alone too when every path of the row is a folder", () => {
        document.body.dataset.clientMounts = JSON.stringify({"Z:": "/library"});
        taskRow({foldersOnly: true});
        rightClick(el("#run"));

        const rows = shape();
        expect(rows.slice(rows.indexOf("Run Again"))).toEqual(["Run Again", "|", "Copy Folder Path", "|", expect.stringMatching(/^Client/), "Copy Folder Path"]);
        const actions = [...(menu()?.querySelectorAll('[data-action^="copy-"]') ?? [])].map((row) => row.getAttribute("data-action"));
        expect(actions).toEqual(["copy-basepath", "copy-basepath-client"]);
    });

    it("copies a file's folder and a folder itself for Folder Path, one a line", async () => {
        taskRow();
        rightClick(el("#run"));

        /** @type {HTMLElement} */ (menu()?.querySelector('[data-action="copy-basepath"]')).click();
        await vi.waitFor(() => expect(copyText).toHaveBeenCalled());

        expect(copyText).toHaveBeenCalledWith("/library/Movie\n/library/Show/Season 01");
        expect(toast.success).toHaveBeenCalledWith("Copied 2 folder paths to clipboard.");
    });

    it("copies the paths as this computer sees them from the client rows", async () => {
        document.body.dataset.clientMounts = JSON.stringify({"Z:": "/library"});
        taskRow();
        rightClick(el("#run"));

        /** @type {HTMLElement} */ (menu()?.querySelector('[data-action="copy-paths-client"]')).click();
        await vi.waitFor(() => expect(copyText).toHaveBeenCalled());

        expect(copyText).toHaveBeenCalledWith("Z:\\Movie\\Movie.mkv\nZ:\\Show\\Season 01");
    });

    it("reads a run's paths from its URL", async () => {
        document.body.innerHTML = `<div id="run" data-row-menu="task-run" data-row-name="Scan #9" data-row-paths-url="/ui/tasks/9/paths">
            <button type="button" data-row-action="monitor"></button></div>`;
        const fetchMock = vi.fn(() => Promise.resolve(new Response(JSON.stringify({ok: true, data: {paths: [{path: "/library/Show", folder: true}]}}), {headers: {"Content-Type": "application/json"}})));
        vi.stubGlobal("fetch", fetchMock);
        rightClick(el("#run"));

        /** @type {HTMLElement} */ (menu()?.querySelector('[data-action="copy-paths"]')).click();
        await vi.waitFor(() => expect(copyText).toHaveBeenCalled());

        expect(fetchMock.mock.calls[0][0]).toBe("/ui/tasks/9/paths");
        expect(copyText).toHaveBeenCalledWith("/library/Show");
        vi.unstubAllGlobals();
    });
});

// The Task Monitor's file paths, which task-monitor-row.php draws, each its own row of the list.
describe("a path of the Task Monitor", () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div class="modal-backdrop task-monitor-backdrop" data-row-menus-raised><div class="task-monitor-row tmr-row">
                <div class="tmr-paths">
                    <div class="tmr-path-line">
                        <span class="tmr-path-label">Before</span>
                        <span class="tmr-path-text" tabindex="0" data-row-menu="task-path" data-row-name="E01.eng.srt"
                              data-row-paths='[{"path":"/library/Show/E01.eng.srt","folder":false}]'>/library/Show/E01.eng.srt</span>
                    </div>
                </div>
            </div></div>`;
    });

    afterEach(() => {
        if (document.querySelector(".ctx-menu")) {
            press("Escape", {}, document.body);
        }
        document.body.innerHTML = "";
        vi.clearAllMocks();
    });

    // The Task Monitor's backdrop sits above every other dialog and above a context menu's own
    // layer, so a menu opened from inside it is raised over it, and no other menu is.
    it("opens above the Task Monitor, and a row elsewhere opens on the menu's own layer", () => {
        rightClick(el(".tmr-path-text"));
        expect(menu()?.classList.contains("menu--raised")).toBe(true);
        press("Escape", {}, document.body);

        taskRow();
        rightClick(el("#run .title"));
        expect(menu()?.classList.contains("menu--raised")).toBe(false);
    });

    it("opens Copy Full Path and Copy Folder Path under the file's name on a right-click, and copies the path", async () => {
        expect(rightClick(el(".tmr-path-text"))).toBe(false);

        expect(shape()).toEqual(["E01.eng.srt", "|", "Copy Full Path", "Copy Folder Path"]);
        /** @type {HTMLElement} */ (menu()?.querySelector('[data-action="copy-paths"]')).click();
        await vi.waitFor(() => expect(copyText).toHaveBeenCalledWith("/library/Show/E01.eng.srt"));
    });

    // The Task Monitor is a dialog, which stops most shortcuts, but a row inside the dialog in
    // front still opens its menu from the Row Menu key, and a row behind it does not.
    it("opens from the Menu key inside the Task Monitor's dialog, and not for a row behind it", () => {
        const layer = pushLayer({element: el(".task-monitor-backdrop"), dismiss: () => {}});
        el(".tmr-path-text").focus();

        press("ContextMenu");

        expect(nameOf(document.activeElement)).toBe("Copy Full Path");
        press("Escape");
        layer.release();

        taskRow();
        const dialog = document.body.appendChild(document.createElement("div"));
        pushLayer({element: dialog, dismiss: () => {}});
        el('[data-row-action="log"]').focus();
        press("ContextMenu");
        expect(menu()).toBeNull();
        resetEscapeLayersForTests();
    });

    it("opens from the Menu key on the focused path, and Escape gives the focus back", () => {
        const path = el(".tmr-path-text");
        path.focus();
        expect(document.activeElement).toBe(path);

        press("ContextMenu");

        expect(nameOf(document.activeElement)).toBe("Copy Full Path");
        press("Escape");
        expect(menu()).toBeNull();
        expect(document.activeElement).toBe(path);
    });
});

describe("a row whose actions are a three-dot menu", () => {
    /** @type {ReturnType<typeof vi.fn>} */
    let chosen;

    beforeEach(() => {
        document.body.innerHTML = `<table><tbody><tr data-row-menu="actions" data-row-name="Nightly Scan">
            <td class="name">Nightly Scan</td><td><div id="kebab"></div></td></tr></tbody></table>`;
        chosen = vi.fn();
        createComboBox({
            container: el("#kebab"),
            options: [
                {value: "edit", label: "Edit", icon: "fa-solid fa-pen"},
                {value: "run", label: "Run Now", disabled: true, title: "Library Access is read only"},
                {value: "delete", label: "Delete", optClass: "menu-item--danger"},
                {value: "trash", label: "Move to Trash", optClass: "menu-item--danger"},
            ],
            selectedValue: "",
            closeOnSelect: true,
            separators: ["run"],
            onChange: (value) => {
                chosen(value);
            },
        });
    });

    afterEach(() => {
        if (document.querySelector(".ctx-menu")) {
            press("Escape", {}, document.body);
        }
        document.body.innerHTML = "";
    });

    it("opens that menu's options, divided as it divides them", () => {
        rightClick(el(".name"));

        expect(shape()).toEqual(["Nightly Scan", "|", "Edit", "Run Now", "|", "Delete", "Move to Trash"]);
        const off = /** @type {HTMLElement} */ (menu()?.querySelectorAll(".menu-item")[1]);
        expect(off.classList.contains("is-disabled")).toBe(true);
        expect(off.dataset.tooltip).toBe("Library Access is read only");
        const tones = [...(menu()?.querySelectorAll(".menu-item") ?? [])].slice(2)
            .map((item) => ["menu-item--danger", "menu-item--warning"].filter((name) => item.classList.contains(name)));
        expect(tones).toEqual([["menu-item--danger"], ["menu-item--danger"]]);
    });

    it("runs an option as picking it in the three-dot menu does, twice in a row", () => {
        rightClick(el(".name"));
        /** @type {HTMLElement} */ (menu()?.querySelector(".menu-item")).click();
        rightClick(el(".name"));
        /** @type {HTMLElement} */ (menu()?.querySelector(".menu-item")).click();

        expect(chosen.mock.calls).toEqual([["edit"], ["edit"]]);
    });

    it("runs an option on the three-dot menu of the row drawn again while the menu was open", () => {
        rightClick(el(".name"));
        const row = el("tr");
        const again = /** @type {HTMLElement} */ (row.cloneNode(false));
        again.innerHTML = '<td class="name">Nightly Scan</td><td><div id="kebab-2"></div></td>';
        row.replaceWith(again);
        const redrawn = vi.fn();
        createComboBox({
            container: el("#kebab-2"),
            options: [{value: "edit", label: "Edit"}],
            selectedValue: "",
            closeOnSelect: true,
            onChange: (value) => {
                redrawn(value);
            },
        });

        /** @type {HTMLElement} */ (menu()?.querySelector(".menu-item")).click();

        expect(redrawn.mock.calls).toEqual([["edit"]]);
        expect(chosen).not.toHaveBeenCalled();
    });

    it("opens from the three-dot control itself", () => {
        expect(rightClick(el(".combobox-input"))).toBe(false);
        expect(menu()).not.toBeNull();
    });
});

describe("the lines a path Copy row copies", () => {
    const entries = [
        {path: "/library/B/b.mkv", folder: false},
        {path: "/library/B/c.mkv", folder: false},
        {path: "/library/A", folder: true},
    ];

    it("copies each path for Full Path", () => {
        expect(pathCopyLines(entries, "copy-paths")).toEqual(["/library/A", "/library/B/b.mkv", "/library/B/c.mkv"]);
    });

    it("copies each folder once for Folder Path", () => {
        expect(pathCopyLines(entries, "copy-basepath")).toEqual(["/library/A", "/library/B"]);
    });
});
