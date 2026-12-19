/**
 * The one rule for a dialog that covers the page: Tab stays inside the topmost one, the page
 * behind is inert, and the focus goes back where it was when it closes.
 *
 * Mirrors: web/assets/js/app/modal-focus.js
 *
 * Keys are dispatched on the focused element, as a real keypress is. The observer hands its
 * changes over in a microtask, so a case awaits one before it reads the page.
 */

import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {resetModalFocusForTests, syncModalFocus, topModalDialog} from "app/modal-focus";

/** Lets the observer read the page. */
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

/**
 * Presses Tab on the focused element and says whether the rule took the key.
 *
 * @param {boolean} [shiftKey]
 * @returns {boolean}
 */
function tab(shiftKey = false) {
    const event = new KeyboardEvent("keydown", {key: "Tab", shiftKey, bubbles: true, cancelable: true});
    (document.activeElement ?? document.body).dispatchEvent(event);
    return event.defaultPrevented;
}

/** @param {string} id @returns {HTMLElement} */
const byId = (id) => /** @type {HTMLElement} */ (document.getElementById(id));

const PAGE = `
    <header class="topbar"><button id="search">Search</button></header>
    <div class="app-layout"><main><button id="opener">Open</button><div id="list"><button data-action="row.open">Row</button></div></main></div>
    <aside id="help-panel" role="dialog" aria-modal="false" hidden><button id="help-back">Back</button></aside>
    <div id="anchor"></div>`;

/**
 * A dialog the way the app draws one.
 *
 * @param {string} id
 * @param {string} [inner]
 * @returns {string}
 */
function dialogHtml(id, inner = "") {
    return `<div class="modal-backdrop" id="${id}-backdrop"><div class="modal-content" id="${id}" role="dialog" aria-modal="true">`
        + `<input id="${id}-first">${inner}<button id="${id}-last">Save</button></div></div>`;
}

beforeEach(() => {
    resetModalFocusForTests();
    document.body.innerHTML = PAGE;
});

afterEach(() => {
    document.body.innerHTML = "";
    resetModalFocusForTests();
});

describe("Tab", () => {
    it("stays inside the open dialog both ways, past a hidden part", async () => {
        byId("anchor").innerHTML = dialogHtml("one", '<div hidden><button id="tucked">Tucked</button></div><button id="gone" hidden>Gone</button>');
        await settle();

        byId("one-last").focus();
        expect(tab()).toBe(true);
        expect(document.activeElement?.id).toBe("one-first");
        expect(tab(true)).toBe(true);
        expect(document.activeElement?.id).toBe("one-last");

        byId("one-first").focus();
        expect(tab()).toBe(false);
    });

    it("goes from the dialog itself, which holds the focus as it opens, to its last stop on Shift+Tab", async () => {
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();

        expect(document.activeElement?.id).toBe("one");
        expect(tab(true)).toBe(true);
        expect(document.activeElement?.id).toBe("one-last");
    });

    it("counts a group of radio buttons as one stop, its checked one", async () => {
        byId("anchor").innerHTML = '<div class="modal-backdrop"><div class="modal-content" id="radios" role="dialog" aria-modal="true">'
            + '<input type="radio" name="kind" id="kind-a"><input type="radio" name="kind" id="kind-b" checked></div></div>';
        await settle();

        byId("kind-b").focus();
        expect(tab()).toBe(true);
        expect(document.activeElement?.id).toBe("kind-b");
    });

    it("leaves Tab alone in the help panel, which is not modal", async () => {
        byId("anchor").innerHTML = dialogHtml("one");
        byId("help-panel").hidden = false;
        await settle();

        byId("help-back").focus();
        expect(tab()).toBe(false);
        expect(byId("help-panel").hasAttribute("inert")).toBe(false);
    });

    it("leaves the help panel its focus when a dialog opens beside it", async () => {
        byId("help-panel").hidden = false;
        byId("help-back").focus();
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();

        expect(document.activeElement?.id).toBe("help-back");
    });

    it("leaves a key another module took alone", async () => {
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();
        byId("one-last").addEventListener("keydown", (event) => event.preventDefault());

        byId("one-last").focus();
        tab();
        expect(document.activeElement?.id).toBe("one-last");
    });
});

describe("the page behind", () => {
    it("is inert while a dialog is open and live again once it closes", async () => {
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();

        expect(document.querySelector(".topbar")?.hasAttribute("inert")).toBe(true);
        expect(document.querySelector(".app-layout")?.hasAttribute("inert")).toBe(true);
        expect(byId("one-backdrop").closest("[inert]")).toBeNull();

        byId("one-backdrop").remove();
        await settle();
        expect(document.querySelectorAll("[inert]")).toHaveLength(0);
    });

    it("makes the siblings inert of a dialog that lives inside the page", async () => {
        byId("list").insertAdjacentHTML("afterend", dialogHtml("inner"));
        await settle();

        expect(byId("opener").closest("[inert]")).not.toBeNull();
        expect(byId("inner").closest("[inert]")).toBeNull();
    });

    it("never touches what another module made inert", async () => {
        byId("list").setAttribute("inert", "");
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();
        byId("one-backdrop").remove();
        await settle();

        expect(byId("list").hasAttribute("inert")).toBe(true);
    });
});

describe("the topmost dialog", () => {
    it("wins, and the dialog under it is inert until it closes", async () => {
        byId("anchor").innerHTML = dialogHtml("lower");
        await settle();
        byId("lower-last").focus();
        document.body.insertAdjacentHTML("beforeend", dialogHtml("upper"));
        await settle();

        expect(topModalDialog()?.id).toBe("upper");
        expect(byId("lower-backdrop").hasAttribute("inert")).toBe(true);
        expect(document.activeElement?.id).toBe("upper");

        byId("upper-last").focus();
        tab();
        expect(document.activeElement?.id).toBe("upper-first");

        byId("upper-backdrop").remove();
        await settle();
        expect(byId("lower-backdrop").hasAttribute("inert")).toBe(false);
        expect(document.activeElement?.id).toBe("lower-last");
    });

    it("waits under a dialog that stands in for it", async () => {
        byId("anchor").innerHTML = dialogHtml("lower");
        await settle();
        byId("lower-backdrop").setAttribute("inert", "");
        byId("lower-backdrop").classList.add("is-replaced");
        document.body.insertAdjacentHTML("beforeend", dialogHtml("builder"));
        await settle();

        expect(topModalDialog()?.id).toBe("builder");
    });
});

describe("the focus", () => {
    it("goes to a control that asks for it as its dialog opens", async () => {
        byId("opener").focus();
        byId("anchor").innerHTML = dialogHtml("one", '<input id="asked" autofocus>');
        await settle();

        expect(document.activeElement?.id).toBe("asked");
    });

    it("goes into a dialog as it opens and back to its opener as it closes", async () => {
        byId("opener").focus();
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();
        expect(document.activeElement?.id).toBe("one");

        byId("one-backdrop").hidden = true;
        await settle();
        expect(document.activeElement?.id).toBe("opener");
    });

    it("goes to the opener drawn again when the first one has gone", async () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('[data-action="row.open"]'));
        row.focus();
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();

        byId("list").innerHTML = '<button data-action="row.other">Other</button><button data-action="row.open">Row</button>';
        byId("one-backdrop").remove();
        await settle();

        expect(document.activeElement).toBe(document.querySelector('[data-action="row.open"]'));
    });

    it("goes to the button of the menu its opener sat in once that menu has closed", async () => {
        byId("list").innerHTML = '<button id="other">Other</button><button id="files" aria-haspopup="true" aria-controls="files-menu">Files</button>'
            + '<div id="files-menu" role="menu"><button role="menuitem" id="compare">Compare with Original Track</button></div>';
        byId("compare").focus();
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();

        byId("files-menu").hidden = true;
        byId("one-backdrop").remove();
        await settle();

        expect(document.activeElement?.id).toBe("files");
    });

    it("goes to the first stop of the opener's place when nothing like it is left", async () => {
        const row = /** @type {HTMLElement} */ (document.querySelector('[data-action="row.open"]'));
        row.focus();
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();

        byId("list").innerHTML = '<a href="#x" id="replacement">Elsewhere</a>';
        byId("one-backdrop").remove();
        await settle();

        expect(document.activeElement?.id).toBe("replacement");
    });

    it("goes back without moving the page when the dialog's action disabled its opener", async () => {
        byId("list").innerHTML = '<article id="card"><button id="card-first">Compare Episodes</button><p>Season table</p><button id="set-in-plex">Set in Plex</button></article>';
        byId("set-in-plex").focus();
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();

        /** @type {Array<{id: string, options: FocusOptions|undefined}>} */
        const focused = [];
        const focus = HTMLElement.prototype.focus;
        HTMLElement.prototype.focus = function (options) {
            focused.push({id: this.id, options});
            focus.call(this, options);
        };
        try {
            // Set Order closes the dialog and marks its opener busy and disabled in the same turn.
            byId("one-backdrop").remove();
            /** @type {HTMLButtonElement} */ (byId("set-in-plex")).disabled = true;
            await settle();
        } finally {
            HTMLElement.prototype.focus = focus;
        }

        expect(document.activeElement?.id).toBe("card-first");
        expect(focused.at(-1)?.options?.preventScroll).toBe(true);
    });

    /** A list of three rows, each with its own menu button, the way a settings list draws one. */
    function rows() {
        byId("list").innerHTML = '<p>Groups</p><ul id="rows">'
            + ["a", "b", "c"].map((key) => `<li id="row-${key}"><span>${key}</span><button class="kebab" aria-label="Actions for ${key}" id="kebab-${key}">Actions</button></li>`).join("")
            + "</ul>";
    }

    it("goes to the next row's control like the opener when the dialog's action took the opener's row", async () => {
        rows();
        byId("kebab-b").focus();
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();

        byId("row-b").remove();
        byId("one-backdrop").remove();
        await settle();

        expect(document.activeElement?.id).toBe("kebab-c");
    });

    it("goes to the next row's control, not the first row's, when every row's control has the same label", async () => {
        byId("list").innerHTML = '<ul id="rows">'
            + ["a", "b", "c"].map((key) => `<li id="row-${key}"><span>${key}</span><button class="btn" data-action="row.revoke">Revoke</button></li>`).join("")
            + "</ul>";
        /** @type {HTMLElement} */ (document.querySelector("#row-b button")).focus();
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();

        byId("row-b").remove();
        byId("one-backdrop").remove();
        await settle();

        expect(document.activeElement?.closest("li")?.id).toBe("row-c");
    });

    it("goes to the previous row's control when the opener's row was the last", async () => {
        rows();
        byId("kebab-c").focus();
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();

        byId("row-c").remove();
        byId("one-backdrop").remove();
        await settle();

        expect(document.activeElement?.id).toBe("kebab-b");
    });

    it("goes to the opener's container when its row was the only one", async () => {
        byId("list").innerHTML = '<button id="add-group">Add Group</button><ul id="rows"><li id="row-a"><button id="kebab-a">Actions</button></li></ul>';
        byId("kebab-a").focus();
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();

        byId("row-a").remove();
        byId("one-backdrop").remove();
        await settle();

        expect(document.activeElement?.id).toBe("add-group");
    });

    it("goes to the place of the first dialog's opener when a confirm over it closes after the dialog went", async () => {
        // The Title Tags page's Delete Group: Edit Group opens the group dialog, its Delete Group
        // opens a confirm over it, and the answer closes the group dialog first, then the confirm,
        // then draws the pane again without Edit Group.
        byId("list").innerHTML = '<section id="pane"><h2>Studios</h2><button id="edit-group">Edit Group</button><input id="find" type="search"></section>';
        byId("edit-group").focus();
        byId("anchor").innerHTML = dialogHtml("group", '<button id="delete-group">Delete Group</button>');
        await settle();
        byId("delete-group").focus();
        document.body.insertAdjacentHTML("beforeend", dialogHtml("confirm"));
        await settle();

        byId("group-backdrop").remove();
        await settle();
        byId("pane").innerHTML = '<h2>Ungrouped</h2><input id="find-ungrouped" type="search">';
        byId("confirm-backdrop").remove();
        await settle();

        expect(document.activeElement?.id).toBe("find-ungrouped");
    });

    it("stays with a module that moved it after the dialog closed", async () => {
        byId("opener").focus();
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();

        byId("one-backdrop").remove();
        syncModalFocus();
        byId("search").focus();
        await settle();

        expect(document.activeElement?.id).toBe("search");
    });

    it("stays where a click left it inside the dialog", async () => {
        byId("anchor").innerHTML = dialogHtml("one", '<p id="words">Words</p>');
        await settle();
        byId("one-last").focus();
        byId("one-last").blur();

        byId("words").append(document.createElement("span"));
        await settle();

        expect(document.activeElement).toBe(document.body);
    });
});

describe("a dialog a swap replaces", () => {
    it("keeps the opener, the place, and the trap of the one before", async () => {
        byId("opener").focus();
        byId("anchor").innerHTML = dialogHtml("step-1");
        await settle();
        byId("step-1-last").focus();

        byId("anchor").innerHTML = dialogHtml("step-2");
        await settle();
        expect(document.activeElement?.id).toBe("step-2");

        byId("step-2-last").focus();
        expect(tab()).toBe(true);
        expect(document.activeElement?.id).toBe("step-2-first");

        byId("anchor").innerHTML = "";
        await settle();
        expect(document.activeElement?.id).toBe("opener");
    });

    it("stays open while the help panel holds the focus", async () => {
        byId("anchor").innerHTML = dialogHtml("one");
        await settle();
        const dialog = byId("one");
        dialog.setAttribute("data-modal-demoted", "");
        dialog.setAttribute("aria-modal", "false");
        await settle();

        expect(topModalDialog()).toBe(dialog);
        expect(document.querySelector(".app-layout")?.hasAttribute("inert")).toBe(true);
    });
});
