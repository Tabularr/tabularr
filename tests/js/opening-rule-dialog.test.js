/**
 * Tests for opening-rule-dialog.js: the dialog that adds, edits, and deletes a Default Apps rule.
 *
 * Mirrors: web/assets/js/app/opening-rule-dialog.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/confirm", () => ({confirmDialog: vi.fn()}));

import {installActionDelegation} from "app/actions";
import {getCombobox} from "app/combobox";
import {confirmDialog} from "app/confirm";
import {installDesktopShell, resetDesktopShellForTests} from "app/desktop-shell";
import "app/opening-rule-dialog";

const GROUPS = [
    {name: "video", title: "Video", extensions: ["mkv", "mp4"], usedBy: ["Only These Extensions under MediaInfo and Matching"]},
    {name: "image", title: "Image", extensions: ["jpg", "png"], usedBy: []},
    {name: "photos", title: "Photos", extensions: ["jpg", "png", "heic"], usedBy: []},
];

const VIDEO = {id: "r1", group: "video", title: "Video", kind: "default_app", browser: "preview", app: "", isLast: false, opensNothing: false};
const IMAGE = {id: "r2", group: "image", title: "Image", kind: "preview", browser: "", app: "", isLast: false, opensNothing: false};
const LAST = {id: "everything_else", group: "everything_else", title: "Everything Else", kind: "preview", browser: "", app: "", isLast: true, opensNothing: false};

function cardOf(rules) {
    const rows = rules.map((rule) => `<div data-rule-item data-rule-id="${rule.id}" data-opening-rule='${JSON.stringify(rule)}'><button id="opening-rule-${rule.id}-edit" data-action="opening-rule.edit"></button></div>`);
    return `<div id="opening-rules-settings" data-opening-groups='${JSON.stringify(GROUPS)}'><div data-rule-list>${rows.join("")}</div></div>`;
}

const KINDS = ["preview", "subtitle_manager", "default_app", "ask", "user_app"];

/** The dialog as `opening-rule-modal.php` renders it. */
const MODAL = `<div id="opening-rule-modal" class="modal-backdrop" hidden><div class="modal-content">
    <h2 class="modal-title"><i></i>Edit Rule</h2>
    <div id="opening-rule-group"></div>
    <p id="opening-rule-fixed" hidden></p>
    <p id="opening-rule-files-desc" hidden><span id="opening-rule-used-by"></span></p><div id="opening-rule-files" hidden><p id="opening-rule-extensions"></p></div>
    ${KINDS.map((kind) => `<label class="choice-card" data-opening-choice="${kind}"><input type="radio" name="opening-rule-kind" value="${kind}" data-action-change="opening-rule.kind-changed"><span${kind === "user_app" ? " data-browser-text=\"Needs the desktop app.\"" : ""}>Opens a program.</span></label>`).join("")}
    <div id="opening-rule-app-row" hidden><div id="opening-rule-app"></div><div id="opening-rule-missing-app"></div></div>
    <div id="opening-rule-browser-row" hidden>${["preview", "subtitle_manager", ""].map((view) => `<input type="radio" name="opening-rule-browser" value="${view}" data-action-change="opening-rule.browser-changed">`).join("")}</div>
    <button id="opening-rule-delete" data-action="opening-rule.delete"></button>
    <span id="opening-rule-status"></span>
    <button data-action="opening-rule.close" id="cancel"></button>
    <button id="opening-rule-save" data-action="opening-rule.save">Save</button>
</div></div>`;

/** @param {any[]} [rules] */
function page(rules = [VIDEO, IMAGE, LAST]) {
    document.body.innerHTML = `<div id="opening-rules-status"></div><button id="opening-rules-add" data-action="opening-rule.add"></button>${cardOf(rules)}${MODAL}`;
}

const el = (id) => /** @type {HTMLElement} */ (document.getElementById(id));
const button = (id) => /** @type {HTMLButtonElement} */ (document.getElementById(id));
const isOpen = () => !el("opening-rule-modal").hidden;
const kindInput = (kind) => /** @type {HTMLInputElement} */ (document.querySelector(`input[name='opening-rule-kind'][value='${kind}']`));
const browserValue = () => /** @type {HTMLInputElement} */ (document.querySelector("input[name='opening-rule-browser']:checked"))?.value;
const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

function openOn(id) {
    const opener = el(id);
    opener.focus();
    opener.click();
}

function choose(kind) {
    const input = kindInput(kind);
    input.checked = true;
    input.dispatchEvent(new Event("change", {bubbles: true}));
}

function pick(list, value) {
    getCombobox(list).setValue(value);
}

function answering(answer) {
    const calls = [];
    vi.stubGlobal("fetch", vi.fn((url, init) => {
        calls.push({url, method: init.method, fields: new URLSearchParams(String(init.body))});
        return Promise.resolve({ok: (answer.status ?? 200) < 400, status: answer.status ?? 200, text: () => Promise.resolve(answer.body)});
    }));
    return calls;
}

/** Puts this computer's apps where the dialog reads them, as the shell's event does. */
function namedApps(names) {
    let handler = /** @type {(event: any) => void} */ (() => {});
    installDesktopShell(/** @type {any} */ ({
        core: {invoke: () => Promise.resolve(null)},
        event: {listen: (event, heard) => {
            if (event === "user-apps-changed") {
                handler = heard;
            }
            return Promise.resolve(() => {});
        }},
    }));
    handler({payload: names.map((name) => ({name, program: `C:/${name}.exe`, missing: false}))});
}

beforeAll(() => {
    installActionDelegation();
});

beforeEach(() => {
    vi.mocked(confirmDialog).mockReset();
    resetDesktopShellForTests();
    window.htmx = /** @type {any} */ ({process: vi.fn()});
    page();
});

afterEach(() => {
    if (isOpen()) {
        vi.mocked(confirmDialog).mockResolvedValue(true);
        el("cancel").click();
    }
    resetDesktopShellForTests();
    vi.unstubAllGlobals();
});

describe("editing a rule", () => {
    it("opens on the stored rule, with nothing to save yet", () => {
        openOn("opening-rule-r1-edit");

        expect(isOpen()).toBe(true);
        expect(document.querySelector(".modal-title")?.textContent).toBe("Edit Rule");
        expect(getCombobox("opening-rule-group-list").getValue()).toBe("video");
        expect(kindInput("default_app").checked).toBe(true);
        expect(document.activeElement).toBe(kindInput("default_app"));
        expect(browserValue()).toBe("preview");
        expect(el("opening-rule-extensions").textContent).toBe("2 extensions: mkv, mp4.");
        expect(el("opening-rule-used-by").textContent).toBe("Scanning uses this group too, in Only These Extensions under MediaInfo and Matching.");
        expect(button("opening-rule-save").disabled).toBe(true);
        expect(el("opening-rule-delete").hidden).toBe(false);
    });

    it("sends the whole rule and returns to the row's Edit", async () => {
        const changed = {...VIDEO, kind: "ask"};
        const calls = answering({body: cardOf([changed, IMAGE, LAST])});
        openOn("opening-rule-r1-edit");
        choose("ask");
        await tick();
        expect(button("opening-rule-save").disabled).toBe(false);

        el("opening-rule-save").click();

        await vi.waitFor(() => expect(isOpen()).toBe(false));
        expect(calls[0]).toMatchObject({url: "/ui/settings/opening-rules/r1", method: "PUT"});
        expect(Object.fromEntries(calls[0].fields)).toMatchObject({group: "video", kind: "ask", browser_fallback: "preview", user_app_name: ""});
        expect(document.activeElement?.id).toBe("opening-rule-r1-edit");
    });

    it("stays open with the reason when the save is refused, and keeps what was chosen", async () => {
        answering({status: 422, body: JSON.stringify({ok: false, error: {message: "Group \"video\" does not exist."}})});
        openOn("opening-rule-r1-edit");
        choose("ask");
        await tick();

        el("opening-rule-save").click();

        await vi.waitFor(() => expect(el("opening-rule-status").textContent).toBe("Group \"video\" does not exist."));
        expect(isOpen()).toBe(true);
        expect(kindInput("ask").checked).toBe(true);
        expect(button("opening-rule-save").disabled).toBe(false);
    });

    it("asks what a browser does only for a choice a browser cannot carry out", () => {
        openOn("opening-rule-r2-edit");
        expect(el("opening-rule-browser-row").hidden).toBe(true);

        choose("default_app");
        expect(el("opening-rule-browser-row").hidden).toBe(false);
        expect(browserValue()).toBe("preview");

        choose("subtitle_manager");
        expect(el("opening-rule-browser-row").hidden).toBe(true);
    });

    it("says what the rules above leave of the group", () => {
        page([VIDEO, IMAGE, {...VIDEO, id: "r3", group: "photos", title: "Photos"}, LAST]);
        openOn("opening-rule-r3-edit");
        expect(el("opening-rule-extensions").textContent).toBe("1 extension: heic. Rules above open jpg and png.");

        pick("opening-rule-group-list", "image");
        expect(el("opening-rule-extensions").textContent).toBe("Opens nothing. The image rule above opens jpg and png.");
    });

    it("shows each group's token after its title in the Files list", () => {
        openOn("opening-rule-r1-edit");
        getCombobox("opening-rule-group-list").open();

        const rows = [...el("opening-rule-group").querySelectorAll(".combobox-option")]
            .map((option) => [option.querySelector(".menu-item-label")?.textContent, option.querySelector("[data-option-hint]")?.textContent]);
        expect(rows).toEqual([["Video", "@video"], ["Image", "@image"], ["Photos", "@photos"]]);
    });

    it("keeps the group of a rule whose group is gone, and says it opens nothing", () => {
        page([{...VIDEO, id: "r4", group: "gone", title: "Gone", opensNothing: true}, LAST]);
        openOn("opening-rule-r4-edit");

        expect(getCombobox("opening-rule-group-list").getValue()).toBe("gone");
        expect(el("opening-rule-extensions").textContent).toBe("Opens nothing. The group gone no longer exists.");
    });

    it("keeps Everything Else's files and offers no delete", () => {
        openOn("opening-rule-everything_else-edit");

        expect(el("opening-rule-fixed").hidden).toBe(false);
        expect(el("opening-rule-group").hidden).toBe(true);
        expect(el("opening-rule-files").hidden).toBe(true);
        expect(el("opening-rule-files-desc").hidden).toBe(true);
        expect(el("opening-rule-delete").hidden).toBe(true);
        expect(el("opening-rule-status").textContent).toBe("");
    });
});

describe("adding a rule", () => {
    it("waits for the files, and says so", async () => {
        openOn("opening-rules-add");

        expect(document.querySelector(".modal-title")?.textContent).toBe("Add Rule");
        expect(el("opening-rule-save").textContent).toBe("Add");
        expect(document.activeElement?.id).toBe("opening-rule-group-list-input");
        expect(el("opening-rule-status").textContent).toBe("Choose the files to open.");
        expect(button("opening-rule-save").disabled).toBe(true);

        pick("opening-rule-group-list", "photos");
        await tick();
        expect(el("opening-rule-status").textContent).toBe("");
        expect(button("opening-rule-save").disabled).toBe(false);
    });

    it("sends the rule and moves to the new row", async () => {
        const calls = answering({body: cardOf([VIDEO, IMAGE, {...IMAGE, id: "new", group: "photos"}, LAST])});
        openOn("opening-rules-add");
        pick("opening-rule-group-list", "photos");
        await tick();

        el("opening-rule-save").click();

        await vi.waitFor(() => expect(isOpen()).toBe(false));
        expect(calls[0]).toMatchObject({url: "/ui/settings/opening-rules", method: "POST"});
        expect(calls[0].fields.get("group")).toBe("photos");
        expect(document.activeElement?.id).toBe("opening-rule-new-edit");
    });
});

describe("deleting a rule", () => {
    it("sends the delete, closes, and moves to Add Rule", async () => {
        const calls = answering({body: cardOf([IMAGE, LAST])});
        openOn("opening-rule-r1-edit");

        el("opening-rule-delete").click();

        await vi.waitFor(() => expect(isOpen()).toBe(false));
        expect(calls[0]).toMatchObject({url: "/ui/settings/opening-rules/r1", method: "DELETE"});
        expect(document.activeElement?.id).toBe("opening-rules-add");
    });
});

describe("leaving the dialog", () => {
    it("closes at once when nothing changed, back on what opened it", async () => {
        openOn("opening-rule-r1-edit");

        el("cancel").click();
        await tick();

        expect(isOpen()).toBe(false);
        expect(confirmDialog).not.toHaveBeenCalled();
        expect(document.activeElement?.id).toBe("opening-rule-r1-edit");
    });

    it("asks before it drops a change, and stays on Cancel", async () => {
        vi.mocked(confirmDialog).mockResolvedValue(false);
        openOn("opening-rule-r1-edit");
        choose("ask");

        el("cancel").click();
        await tick();

        expect(confirmDialog).toHaveBeenCalled();
        expect(isOpen()).toBe(true);
    });
});

describe("One of Your Apps", () => {
    it("is unavailable in a browser while no rule names an app", () => {
        openOn("opening-rule-r1-edit");

        expect(kindInput("user_app").disabled).toBe(true);
        const card = document.querySelector("[data-opening-choice='user_app']");
        expect(card?.classList.contains("is-unavailable")).toBe(true);
        expect(card?.textContent).toContain("Needs the desktop app.");
    });

    it("offers a browser the names rules already use", () => {
        page([VIDEO, {...IMAGE, kind: "user_app", app: "VLC"}, LAST]);
        openOn("opening-rule-r1-edit");

        expect(kindInput("user_app").disabled).toBe(false);
        choose("user_app");
        pick("opening-rule-app-list", "VLC");
        expect(getCombobox("opening-rule-app-list").getValue()).toBe("VLC");
    });

    it("waits for an app in the desktop app, and points at Your Apps when there is none", async () => {
        namedApps([]);
        openOn("opening-rule-r1-edit");
        expect(kindInput("user_app").disabled).toBe(false);

        choose("user_app");
        await tick();

        expect(el("opening-rule-app-row").hidden).toBe(false);
        expect(el("opening-rule-status").textContent).toBe("Name an app under Your Apps first.");
        expect(button("opening-rule-save").disabled).toBe(true);
    });

    it("says in the open App list that there are no apps yet, and where to add one", async () => {
        namedApps([]);
        openOn("opening-rule-r1-edit");
        choose("user_app");
        await tick();

        getCombobox("opening-rule-app-list").open();
        const empty = el("opening-rule-app").querySelector(".combobox-menu__empty");
        expect(empty?.textContent).toBe("You have no apps yet. Add one in the Your Apps section on this page.");
        expect(empty?.querySelector(".option-name")?.textContent).toBe("Your Apps");
    });

    it("says when the rule's app is not on this computer", () => {
        namedApps(["MPV"]);
        page([{...VIDEO, kind: "user_app", app: "VLC"}, LAST]);
        openOn("opening-rule-r1-edit");

        expect(el("opening-rule-missing-app").textContent).toBe("VLC is not on this computer, so here these files open in Preview.");
        expect(getCombobox("opening-rule-app-list").getValue()).toBe("VLC");
    });
});
