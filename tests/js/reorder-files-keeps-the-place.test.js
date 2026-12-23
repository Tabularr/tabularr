/**
 * Reorder Files draws itself again after each choice, and the answer patches the open dialog, so the
 * list keeps its scroll, the tile the person used keeps its place on the screen, its list keeps the
 * focus, and a choice made before the answer came is kept.
 *
 * Mirrors: web/assets/js/app/live-morph.js
 */

import {beforeEach, describe, expect, it} from "vitest";
import {initComboboxAuto} from "app/combobox";
import {patchLiveRegion} from "app/live-morph";

/** Whether the lists of the drawn dialog rest until they are used, as the server draws them. */
let rests = false;

const EPISODES = JSON.stringify([1, 2, 3, 4].map((number) => ({value: String(number), label: `Episode ${number}`})));

/**
 * The dialog's body and footer as the server draws them.
 *
 * @param {Record<number, string>} chosen what the server draws each file set to
 * @param {Record<number, string>} sent what each list held when the request was sent
 * @param {{footer?: string, notes?: Record<number, string>, extra?: string}} [parts]
 */
function dialog(chosen, sent, {footer = "Reorder Files", notes = {}, extra = ""} = {}) {
    const tile = (/** @type {number} */ id) => `<div role="listitem" data-morph-key="file-${id}"><div data-combo='${JSON.stringify({name: `choice[${id}]`, value: chosen[id], searchable: true, optionsFrom: "eps", openAt: "1", ...(rests ? {rests} : {})})}' data-combo-sent="${sent[id]}" hx-post="/x" hx-trigger="change"></div>${notes[id] ? `<p>${notes[id]}</p>` : ""}</div>`;
    return `<div id="form" data-live-morph hx-select="#form" hx-select-oob="#footer"><div id="eps" hidden data-combo-options='${EPISODES}'></div><div id="list" data-holds-place>${[1, 2, 3].map(tile).join("")}</div>${extra}</div>
        <div id="footer"><button type="button" data-morph-key="reorder">${footer}</button></div>`;
}

const field = (/** @type {number} */ id) => /** @type {HTMLInputElement} */ (document.querySelector(`[data-morph-key="file-${id}"] .combobox-input`));
const value = (/** @type {number} */ id) => /** @type {HTMLInputElement} */ (document.querySelector(`input[name="choice[${id}]"]`)).value;

/** @param {number} id @param {string} episode */
function choose(id, episode) {
    field(id).click();
    /** @type {HTMLElement} */ (document.querySelector(`[data-morph-key="file-${id}"] [data-value="${episode}"]`)).click();
}

/** @param {string} html */
function answer(html) {
    const form = /** @type {HTMLElement} */ (document.getElementById("form"));
    expect(patchLiveRegion(form, html, "#form")).toBe(true);
    initComboboxAuto();
}

describe.each([false, true])("Reorder Files after a choice, its lists at rest: %s", (atRest) => {
    beforeEach(() => {
        rests = atRest;
        document.body.innerHTML = dialog({1: "1", 2: "2", 3: "3"}, {1: "1", 2: "2", 3: "3"});
        initComboboxAuto();
    });

    it("keeps the list, the focus, and the field the person used, and draws only what changed", () => {
        const list = document.getElementById("list");
        choose(2, "4");
        const used = field(2);
        expect(document.activeElement).toBe(used);

        answer(dialog({1: "1", 2: "4", 3: "3"}, {1: "1", 2: "4", 3: "3"}, {footer: "Reorder 1 File", notes: {1: "Shares its episode"}}));

        expect(document.getElementById("list")).toBe(list);
        expect(document.activeElement).toBe(used);
        expect([used.value, value(2)]).toEqual(["Episode 4", "4"]);
        expect(document.querySelector('[data-morph-key="file-1"] p')?.textContent).toBe("Shares its episode");
        expect(document.getElementById("footer")?.textContent).toBe("Reorder 1 File");
    });

    it("keeps a second choice made before the first answer came, and a list the person opened meanwhile", () => {
        choose(1, "4");
        const first = dialog({1: "4", 2: "2", 3: "3"}, {1: "4", 2: "2", 3: "3"});
        choose(2, "1");
        field(3).click();
        const search = /** @type {HTMLInputElement} */ (document.querySelector('[data-morph-key="file-3"] .combobox-search'));
        search.value = "Episode 3";
        search.dispatchEvent(new Event("input", {bubbles: true}));

        answer(first);

        expect([value(1), value(2), value(3)]).toEqual(["4", "1", "3"]);
        expect(field(3).getAttribute("aria-expanded")).toBe("true");
        expect(search.isConnected && search.value).toBe("Episode 3");
        expect(document.querySelectorAll('[data-morph-key="file-3"] .combobox-option')).toHaveLength(1);
    });

    it("takes the values Auto Match by Title sets into the lists nobody changed since", () => {
        const kept = field(1);
        choose(2, "1");
        answer(dialog({1: "", 2: "2", 3: "4"}, {1: "1", 2: "2", 3: "3"}));

        expect([value(1), value(2), value(3)]).toEqual(["", "1", "4"]);
        expect(field(1)).toBe(kept);
    });

    it("keeps the tile the person used at its place on the screen when a tile above it grows", () => {
        const list = /** @type {HTMLElement} */ (document.getElementById("list"));
        const tops = {list: 100, "file-1": 60, "file-2": 160, "file-3": 260};
        const rect = (/** @type {number} */ top, /** @type {number} */ height) => /** @type {DOMRect} */ ({top, bottom: top + height, height});
        let grown = 0;
        list.getBoundingClientRect = () => rect(tops.list, 400);
        list.scrollTop = 500;
        for (const key of ["file-1", "file-2", "file-3"]) {
            const tile = /** @type {HTMLElement} */ (document.querySelector(`[data-morph-key="${key}"]`));
            tile.getBoundingClientRect = () => rect(tops[key] + (key === "file-1" ? 0 : grown) - (list.scrollTop - 500), 100);
        }
        choose(2, "4");
        new MutationObserver(() => {}).observe(list, {childList: true, subtree: true});
        const tile = /** @type {HTMLElement} */ (document.querySelector('[data-morph-key="file-1"]'));
        const append = tile.insertBefore.bind(tile);
        tile.insertBefore = (/** @type {any} */ node, /** @type {any} */ before) => {
            grown = 24;
            return append(node, before);
        };

        answer(dialog({1: "1", 2: "4", 3: "3"}, {1: "1", 2: "4", 3: "3"}, {notes: {1: "Shares its episode"}}));

        expect(list.scrollTop).toBe(524);
        expect(document.querySelector('[data-morph-key="file-2"]')?.getBoundingClientRect().top).toBe(160);
    });
});

/**
 * A series can have hundreds of files, and building the list under Set To of each as the dialog opened took
 * seconds, so a list is built on its first use. Until then its field shows the same value, takes the
 * focus, and sends its choice.
 */
describe("a list of Reorder Files before its first use", () => {
    const built = () => document.querySelectorAll("#list [data-combobox]").length;

    beforeEach(() => {
        rests = true;
        document.body.innerHTML = `<form>${dialog({1: "1", 2: "", 3: "3"}, {1: "1", 2: "", 3: "3"})}</form>`;
        initComboboxAuto();
    });

    it("is not built, shows its value, and is sent with the form", () => {
        expect(built()).toBe(0);
        expect([field(1).value, field(2).value, field(3).value]).toEqual(["Episode 1", "", "Episode 3"]);
        const sent = new FormData(/** @type {HTMLFormElement} */ (document.querySelector("form")));
        expect(Object.fromEntries(sent)).toEqual({"choice[1]": "1", "choice[2]": "", "choice[3]": "3"});
        field(3).focus();
        expect([document.activeElement, built()]).toEqual([field(3), 0]);
    });

    it("is built alone by a click, which opens it", () => {
        field(3).click();
        expect(built()).toBe(1);
        expect(field(3).getAttribute("aria-expanded")).toBe("true");
        expect(document.querySelectorAll('[data-morph-key="file-3"] .combobox-option')).toHaveLength(4);
    });

    it("opens a blank list at the file's episode by an arrow key", () => {
        field(2).focus();
        field(2).dispatchEvent(new KeyboardEvent("keydown", {key: "ArrowDown", bubbles: true, cancelable: true}));
        expect(built()).toBe(1);
        expect(field(2).getAttribute("aria-expanded")).toBe("true");
        expect(value(2)).toBe("");
    });

    it("takes the value of Auto Match by Title and stays at rest", () => {
        answer(dialog({1: "", 2: "2", 3: "4"}, {1: "1", 2: "", 3: "3"}));
        expect([value(1), value(2), value(3)]).toEqual(["", "2", "4"]);
        expect([field(1).value, field(2).value, field(3).value]).toEqual(["", "Episode 2", "Episode 4"]);
        expect(built()).toBe(0);
    });
});
