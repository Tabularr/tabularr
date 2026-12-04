/**
 * Mirrors: web/assets/js/app/track-preset-rank.js
 */
import {afterEach, beforeAll, describe, expect, it, vi} from "vitest";
import {destinationIndex, installTrackPresetRank, requestMove} from "app/track-preset-rank";

function mountRules() {
    document.body.innerHTML = `
        <div data-tpb-rank-list>
            <div class="shared-builder-row" id="r0" data-tpb-rank-item><button type="button" id="h0" draggable="true">grip</button><select id="s0"></select></div>
            <div class="shared-builder-row" id="r1" data-tpb-rank-item><button type="button" id="h1" draggable="true">grip</button><select id="s1"></select></div>
            <div class="shared-builder-row" id="r2" data-tpb-rank-item><button type="button" id="h2" draggable="true">grip</button><select id="s2"></select></div>
        </div>`;
    return ["r0", "r1", "r2", "h0", "h1", "h2", "s0"].map((id) => /** @type {HTMLElement} */ (document.getElementById(id)));
}

/** A drag event jsdom can carry, at a point the handler reads. */
function drag(type, target, point = {}) {
    const event = new Event(type, {bubbles: true, cancelable: true});
    Object.assign(event, {clientX: point.x ?? 0, clientY: point.y ?? 0, dataTransfer: {setData: vi.fn(), effectAllowed: "", dropEffect: ""}});
    target.dispatchEvent(event);
    return event;
}

function box(element, left, top, width, height) {
    element.getBoundingClientRect = () => /** @type {DOMRect} */ ({left, top, width, height, right: left + width, bottom: top + height, x: left, y: top, toJSON() {}});
}

/** The destination each tpb-move carried, by the element that fired it. */
function moves() {
    const seen = [];
    document.addEventListener("tpb-move", (event) => seen.push([event.target.id, event.target.dataset.tpbMoveTo]), {once: false});
    return seen;
}

beforeAll(() => {
    installTrackPresetRank();
});

afterEach(() => {
    document.body.innerHTML = "";
});

describe("destinationIndex", () => {
    it("counts the gap the item leaves when it moves down", () => {
        expect(destinationIndex(0, 2, "after")).toBe(2);
        expect(destinationIndex(0, 2, "before")).toBe(1);
        expect(destinationIndex(2, 0, "before")).toBe(0);
        expect(destinationIndex(2, 0, "after")).toBe(1);
        expect(destinationIndex(1, 1, "after")).toBe(1);
    });
});

describe("moving a ranked rule", () => {
    it("fires the move edit with its destination, and nothing for a place outside the list", () => {
        const [, , , first, , last] = mountRules();
        const seen = moves();
        requestMove(last, 0);
        requestMove(first, 3);
        requestMove(first, 0);
        requestMove(first, -1);
        expect(seen).toEqual([["h2", "0"]]);
    });

    it("moves a rule one place on Alt and an arrow key from its handle, not from its other controls", () => {
        const [, , , firstHandle, middleHandle, , select] = mountRules();
        const seen = moves();
        const up = new KeyboardEvent("keydown", {key: "ArrowUp", altKey: true, bubbles: true, cancelable: true});
        middleHandle.dispatchEvent(up);
        expect(up.defaultPrevented).toBe(true);
        firstHandle.dispatchEvent(new KeyboardEvent("keydown", {key: "ArrowDown", altKey: true, bubbles: true}));
        select.dispatchEvent(new KeyboardEvent("keydown", {key: "ArrowDown", altKey: true, bubbles: true}));
        middleHandle.dispatchEvent(new KeyboardEvent("keydown", {key: "ArrowDown", bubbles: true}));
        expect(seen).toEqual([["h1", "0"], ["h0", "1"]]);
    });

    it("leaves a rule alone when the rule itself is focused and draggable, because only its handle moves it", () => {
        const [firstRow] = mountRules();
        firstRow.setAttribute("draggable", "true");
        firstRow.tabIndex = 0;
        const seen = moves();
        const down = new KeyboardEvent("keydown", {key: "ArrowDown", altKey: true, bubbles: true, cancelable: true});
        firstRow.dispatchEvent(down);
        drag("dragstart", firstRow);

        expect(down.defaultPrevented).toBe(false);
        expect(firstRow.classList.contains("is-dragging")).toBe(false);
        expect(seen).toEqual([]);
    });

    it("sends the destination with the request and forgets it after", () => {
        const [, , , , middleHandle] = mountRules();
        middleHandle.dataset.tpbMoveTo = "2";
        const parameters = {};
        document.dispatchEvent(new CustomEvent("htmx:configRequest", {detail: {elt: middleHandle, parameters}}));
        expect(parameters).toEqual({_to: "2"});
        expect(middleHandle.dataset.tpbMoveTo).toBeUndefined();

        const other = {};
        document.dispatchEvent(new CustomEvent("htmx:configRequest", {detail: {elt: middleHandle, parameters: other}}));
        expect(other).toEqual({});
    });
});

describe("dragging", () => {
    it("drops a rule above or below the row under the pointer, from its handle", () => {
        const [firstRow, secondRow, , firstHandle, , lastHandle] = mountRules();
        box(firstRow, 0, 0, 300, 40);
        box(secondRow, 0, 40, 300, 40);
        const seen = moves();

        drag("dragstart", firstHandle);
        expect(firstRow.classList.contains("is-dragging")).toBe(true);
        drag("dragover", secondRow, {x: 10, y: 75});
        expect(secondRow.classList.contains("is-drag-over-after")).toBe(true);
        drag("drop", secondRow, {x: 10, y: 75});
        drag("dragend", firstHandle);
        expect(seen).toEqual([["h0", "1"]]);
        expect(secondRow.className).not.toContain("is-drag-over");
        expect(firstRow.classList.contains("is-dragging")).toBe(false);

        drag("dragstart", lastHandle);
        const over = drag("dragover", firstRow, {x: 290, y: 5});
        expect(over.defaultPrevented).toBe(true);
        expect(firstRow.classList.contains("is-drag-over-before")).toBe(true);
        drag("drop", firstRow, {x: 290, y: 5});
        drag("dragend", lastHandle);
        expect(seen).toEqual([["h0", "1"], ["h2", "0"]]);
    });

    it("ignores a drag over another list or over the dragged rule itself", () => {
        const [firstRow, secondRow, , firstHandle] = mountRules();
        document.body.insertAdjacentHTML("beforeend", '<div data-tpb-rank-list><div id="far" data-tpb-rank-item><button type="button" draggable="true">grip</button></div></div>');
        const far = /** @type {HTMLElement} */ (document.getElementById("far"));
        const seen = moves();

        drag("dragstart", firstHandle);
        expect(drag("dragover", far, {x: 1, y: 1}).defaultPrevented).toBe(false);
        expect(drag("dragover", firstRow, {x: 1, y: 1}).defaultPrevented).toBe(false);
        drag("drop", secondRow);
        drag("dragend", firstHandle);

        expect(seen).toEqual([]);
    });
});
