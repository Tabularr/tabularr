/**
 * The Title Tags page's dialog plumbing: row menus, a dialog form's outcome, dismissal, the
 * pane state an action posts, and the tags the dialogs read.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {any} */ let dialogs;
/** @type {any} */ let combobox;

/** A fresh module graph and body, because the module binds delegated listeners once. */
async function load() {
    vi.resetModules();
    document.body.replaceWith(document.createElement("body"));
    combobox = await import("app/combobox");
    dialogs = await import("app/settings-title-tags-dialogs");
}

function menuRow(id, kind, options, extra) {
    return `<table><tbody><tr data-tag-id="${id}" ${extra || ""}><td>
        <div id="menu-${id}" class="ttag-actions-combo" data-ttag-menu="${kind}"
             data-ttag-combo='${JSON.stringify({options: options})}'></div>
    </td></tr></tbody></table>`;
}

/** The labels a token picker offers once its suggestion pass has run. */
async function offeredTags(hostId) {
    const host = document.getElementById(hostId);
    const input = host.querySelector(".token-field-text");
    input.value = "";
    input.focus();
    await new Promise((resolve) => setTimeout(resolve, 0));
    const panel = host.querySelector(".token-field-menu");
    if (!panel || panel.hidden) {
        return [];
    }

    return Array.from(panel.querySelectorAll("[role='option'] .menu-item-label"), (item) => item.textContent);
}

const PANE_STATE = `
<section id="ttag-pane">
  <input id="ttag-pane-search" name="q" value="anime">
  <div id="ttag-pane-state" hidden>
    <input type="hidden" name="view" value="rules">
    <input type="hidden" name="page" value="2">
  </div>
</section>`;

const RULE_FORM = `
<div id="ttag-rule-modal" class="modal-backdrop">
  <div class="modal-content">
    <form id="ttag-rule-form" data-ttag-modal-form hx-post="/ui/tags/rules/save">
      <button type="button" id="inner" hx-post="/ui/tags/rules/preview">Preview</button>
      <button type="button" data-ttag-close>Cancel</button>
      <div class="inline-status" data-ttag-message></div>
    </form>
  </div>
</div>`;

function afterRequest(elt, status, responseText) {
    document.body.dispatchEvent(new CustomEvent("htmx:afterRequest", {
        bubbles: false,
        detail: {elt: elt, xhr: {status: status, responseText: responseText || ""}},
    }));
}

beforeEach(async () => {
    await load();
});

afterEach(() => {
    delete window.htmx;
    vi.restoreAllMocks();
});

it("sorts the title modal by files and reverses the order on a second click", () => {
    document.body.innerHTML = `<table class="ttag-titles"><thead><tr>
        <th aria-sort="ascending"><button data-ttag-title-sort="title">Title</button></th>
        <th aria-sort="none"><button data-ttag-title-sort="files">Files</button></th>
    </tr></thead><tbody>
        <tr data-id="1" data-title="Alpha" data-files="2"><td><a href="/media?title_id=1">Alpha</a></td><td>2</td></tr>
        <tr data-id="2" data-title="Beta" data-files="5"><td><a href="/media?title_id=2">Beta</a></td><td>5</td></tr>
    </tbody></table>`;
    dialogs.initTitleTagDialogs();
    const button = document.querySelector('[data-ttag-title-sort="files"]');

    button.click();
    expect(Array.from(document.querySelectorAll("tbody tr"), (row) => row.dataset.id)).toEqual(["1", "2"]);
    expect(button.closest("th").getAttribute("aria-sort")).toBe("ascending");
    button.click();
    expect(Array.from(document.querySelectorAll("tbody tr"), (row) => row.dataset.id)).toEqual(["2", "1"]);
    expect(document.querySelector('tbody tr:first-child a').getAttribute("href")).toBe("/media?title_id=2");
});

describe("row menus", () => {
    it("calls the handler of the menu's kind with its row, then returns the menu to its icon", () => {
        document.body.innerHTML = menuRow(7, "tag", [{value: "edit", label: "Edit tag"}]);
        const handler = vi.fn();
        dialogs.registerRowMenu("tag", handler);
        dialogs.initTitleTagDialogs();

        combobox.getCombobox("menu-7").setValue("edit");

        expect(handler).toHaveBeenCalledWith(document.querySelector("tr[data-tag-id='7']"), "edit");
        expect(combobox.getCombobox("menu-7").getValue()).toBe("");
    });

    it("skips a menu whose options will not parse instead of throwing", () => {
        document.body.innerHTML = `<table><tbody><tr><td>
            <div id="menu-7" class="ttag-actions-combo" data-ttag-menu="tag" data-ttag-combo='{not json'></div>
        </td></tr></tbody></table>`;

        expect(() => dialogs.initTitleTagDialogs()).not.toThrow();
        expect(combobox.getCombobox("menu-7")).toBeFalsy();
    });

    it("builds a menu once, so a pane swap cannot stack two on a row", () => {
        document.body.innerHTML = menuRow(7, "tag", [{value: "edit", label: "Edit tag"}]);
        dialogs.initTitleTagDialogs();

        document.body.dispatchEvent(new CustomEvent("htmx:afterSettle"));

        expect(document.querySelectorAll("#menu-7 .combobox").length).toBe(1);
    });

    it("builds the menus a swap brings in", () => {
        dialogs.initTitleTagDialogs();
        document.body.innerHTML = menuRow(8, "tag", [{value: "edit", label: "Edit tag"}]);

        document.body.dispatchEvent(new CustomEvent("htmx:afterSettle"));

        expect(combobox.getCombobox("menu-8")).toBeTruthy();
    });
});

describe("posting to the pane", () => {
    it("posts the action with the pane's state and search, so the answer is the same pane", () => {
        const ajax = vi.fn();
        window.htmx = {ajax: ajax};
        document.body.innerHTML = PANE_STATE;

        dialogs.postToPane("/ui/tags/rules/run", {id: "3"});

        expect(ajax).toHaveBeenCalledWith("POST", "/ui/tags/rules/run", {
            target: "#ttag-pane",
            swap: "outerHTML",
            values: expect.objectContaining({id: "3", view: "rules", page: "2", q: "anime"}),
        });
    });

    it("lands in another target when one is named", () => {
        const ajax = vi.fn();
        window.htmx = {ajax: ajax};
        document.body.innerHTML = PANE_STATE;

        dialogs.postToPane("/ui/tags/rules/preview", {id: "3"}, {target: "#slot", swap: "innerHTML"});

        expect(ajax).toHaveBeenCalledWith("POST", "/ui/tags/rules/preview", expect.objectContaining({target: "#slot", swap: "innerHTML"}));
    });
});

describe("a dialog form's outcome", () => {
    beforeEach(() => {
        document.body.innerHTML = RULE_FORM;
        dialogs.initTitleTagDialogs();
    });

    it("closes the dialog when its own request succeeds", () => {
        afterRequest(document.getElementById("ttag-rule-form"), 200, "<section></section>");

        expect(document.getElementById("ttag-rule-modal").hidden).toBe(true);
    });

    /** htmx swaps no 4xx, so without the footer the save would seem not to have happened. */
    it("shows a JSON refusal's reason in the footer and keeps the dialog open", () => {
        afterRequest(document.getElementById("ttag-rule-form"), 422, JSON.stringify({ok: false, error: "Choose at least one output tag."}));

        expect(document.querySelector("[data-ttag-message]").textContent).toBe("Choose at least one output tag.");
        expect(document.getElementById("ttag-rule-modal").hidden).toBe(false);
    });

    it("reads the reason out of a pane's error strip too", () => {
        afterRequest(document.getElementById("ttag-rule-form"), 422, '<div class="inline-status--error"><i></i><span>Pick a tag.</span></div>');

        expect(document.querySelector("[data-ttag-message]").textContent).toBe("Pick a tag.");
    });

    it("still says something when the refusal has no body", () => {
        afterRequest(document.getElementById("ttag-rule-form"), 500, "");

        expect(document.querySelector("[data-ttag-message]").textContent).toBe("Save failed.");
    });

    it("leaves the dialog alone for a request of a control inside the form", () => {
        afterRequest(document.getElementById("inner"), 200, "");

        expect(document.getElementById("ttag-rule-modal").hidden).toBe(false);
    });
});

describe("dismissal", () => {
    beforeEach(() => {
        document.body.innerHTML = RULE_FORM;
        dialogs.initTitleTagDialogs();
    });

    it("closes from its own Cancel button", () => {
        document.querySelector("[data-ttag-close]").click();

        expect(document.getElementById("ttag-rule-modal").hidden).toBe(true);
    });

    it("closes when a press and release both land on the backdrop", () => {
        const backdrop = document.getElementById("ttag-rule-modal");
        backdrop.dispatchEvent(new MouseEvent("mousedown", {bubbles: true}));
        backdrop.dispatchEvent(new MouseEvent("mouseup", {bubbles: true}));

        expect(backdrop.hidden).toBe(true);
    });

    it("closes on Escape, but not while a confirm dialog above it owns the key", async () => {
        const backdrop = document.getElementById("ttag-rule-modal");
        backdrop.hidden = true;
        dialogs.openDialog("ttag-rule-modal");
        const {confirmAsk} = await import("app/confirm");
        const answer = confirmAsk({title: "Delete the rule?"});
        backdrop.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        expect((await answer).confirmed).toBe(false);
        expect(backdrop.hidden).toBe(false);

        backdrop.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        expect(backdrop.hidden).toBe(true);
    });

    it("stays open when a press starts inside the dialog and ends on the backdrop", () => {
        const backdrop = document.getElementById("ttag-rule-modal");
        document.querySelector(".modal-content").dispatchEvent(new MouseEvent("mousedown", {bubbles: true}));
        backdrop.dispatchEvent(new MouseEvent("mouseup", {bubbles: true}));

        expect(backdrop.hidden).toBe(false);
    });
});

describe("focus", () => {
    const STATIC_DIALOG = `
        <button id="opener">New rule</button>
        <div id="ttag-rule-modal" class="modal-backdrop" hidden>
          <div class="modal-content">
            <button type="button" class="modal-close" data-ttag-close>Close</button>
            <div class="modal-body"><input type="hidden" name="id"><input id="rule-name" type="text"></div>
            <div class="inline-status" data-ttag-message></div>
          </div>
        </div>`;

    /** jsdom lays nothing out, so a control counts as shown only when this says so. */
    function everythingShown() {
        vi.spyOn(Element.prototype, "getClientRects").mockReturnValue(/** @type {any} */ ([{}]));
    }

    it("opens a static dialog on its first field and gives focus back to its opener on Escape", async () => {
        document.body.innerHTML = STATIC_DIALOG;
        dialogs.initTitleTagDialogs();
        everythingShown();
        const page = vi.fn();
        document.addEventListener("keydown", page);
        document.getElementById("opener").focus();

        const modal = dialogs.openDialog("ttag-rule-modal");
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(document.activeElement?.id).toBe("rule-name");

        modal.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        document.removeEventListener("keydown", page);

        expect(modal.hidden).toBe(true);
        expect(document.activeElement?.id).toBe("opener");
        expect(page).not.toHaveBeenCalled();
    });

    it("focuses the close button of a dialog that shows no field", async () => {
        document.body.innerHTML = STATIC_DIALOG;
        dialogs.initTitleTagDialogs();

        dialogs.openDialog("ttag-rule-modal");
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(document.activeElement?.classList.contains("modal-close")).toBe(true);
    });

    it("moves into a dialog the server sends to the anchor and back to its opener when it is dismissed", () => {
        document.body.innerHTML = `
            <section id="ttag-pane"><button id="unlink">Unlink</button></section>
            <div id="ctx-dialog-anchor"></div>`;
        dialogs.initTitleTagDialogs();
        everythingShown();
        const opener = document.getElementById("unlink");
        const anchor = document.getElementById("ctx-dialog-anchor");
        opener.focus();

        document.body.dispatchEvent(new CustomEvent("htmx:beforeRequest", {detail: {elt: opener, target: anchor}}));
        anchor.innerHTML = `<div class="modal-backdrop"><div class="modal-content" aria-labelledby="ttag-unlink-title">
            <div class="modal-body"><input id="clear" type="checkbox"></div></div></div>`;
        anchor.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
        expect(document.activeElement?.id).toBe("clear");

        anchor.innerHTML = "";
        anchor.dispatchEvent(new Event("ctx:dialogDismissed"));
        expect(document.activeElement).toBe(opener);
    });

    it("leaves a dialog of another page in the anchor to that page", () => {
        document.body.innerHTML = '<button id="elsewhere">Rename</button><div id="ctx-dialog-anchor"></div>';
        dialogs.initTitleTagDialogs();
        everythingShown();
        const anchor = document.getElementById("ctx-dialog-anchor");
        document.getElementById("elsewhere").focus();

        anchor.innerHTML = `<div class="modal-backdrop"><div class="modal-content" aria-labelledby="rename-title">
            <div class="modal-body"><input id="name" type="text"></div></div></div>`;
        anchor.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));

        expect(document.activeElement?.id).toBe("elsewhere");
    });

    it("names each row menu after the row it acts on", () => {
        document.body.innerHTML = `<table><tbody><tr data-tag-id="7"><td><span class="ttag-name">Movies get 4K</span></td><td>
            <div id="menu-7" class="ttag-actions-combo" data-ttag-menu="rule"
                 data-ttag-combo='${JSON.stringify({options: [{value: "edit", label: "Edit rule"}]})}'></div>
        </td></tr></tbody></table>`;

        dialogs.initTitleTagDialogs();

        expect(document.querySelector("#menu-7 .combobox-input")?.getAttribute("aria-label")).toBe("Actions for Movies get 4K");
    });
});

describe("the dialogs' tags", () => {
    it("reads the tags and presets from the options route", async () => {
        const payload = {tags: [{id: 7, label: "Anime"}], columns: [{id: "c1", label: "Wide"}], styles: []};
        vi.spyOn(global, "fetch").mockResolvedValue({ok: true, json: () => Promise.resolve(payload)});

        const options = await dialogs.loadDialogOptions();

        expect(global.fetch).toHaveBeenCalledWith("/ui/tags/options", expect.anything());
        expect(options).toEqual(payload);
    });

    it("throws the route's reason when it refuses", async () => {
        vi.spyOn(global, "fetch").mockResolvedValue({ok: false, json: () => Promise.resolve({ok: false, error: "The database is busy."})});

        await expect(dialogs.loadDialogOptions()).rejects.toThrow("The database is busy.");
    });

    /** Archived tags travel with the options because Export offers them, so the filter is the reader's. */
    it("offers archived tags only to a picker that asks for them", async () => {
        document.body.innerHTML = '<div id="live"></div><div id="all"></div>';
        const tags = [{id: 7, label: "Anime"}, {id: 9, label: "Retired", archived: true}];

        dialogs.buildTagPicker("live", "tag_ids[]", tags);
        dialogs.buildTagPicker("all", "tag_ids[]", tags, {includeArchived: true});

        expect(await offeredTags("live")).toEqual(["Anime"]);
        expect(await offeredTags("all")).toEqual(["Anime", "Retired"]);
    });
});
