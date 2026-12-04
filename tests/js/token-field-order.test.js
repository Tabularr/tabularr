/**
 * Mirrors: web/assets/js/app/token-field-order.js
 */
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {mount, press, resetTokenFieldFixture, stubCatalogFetch} from "./support/token-field-fixture.js";

beforeEach(() => {
    stubCatalogFetch();
});

afterEach(() => {
    resetTokenFieldFixture();
});

describe("an orderable field", () => {
    it("moves a focused token with Alt and an arrow key", () => {
        const onChange = vi.fn();
        const {field, host} = mount({orderable: true, values: ["a", "b", "c"], onChange});
        const first = /** @type {HTMLElement} */ (host.querySelector(".token-field-token"));
        expect(first.draggable).toBe(true);
        first.focus();

        press(first, "ArrowRight", {altKey: true});
        expect(field.getValues()).toEqual(["b", "a", "c"]);
        expect(/** @type {HTMLElement} */ (document.activeElement).dataset.value).toBe("a");

        press(/** @type {HTMLElement} */ (document.activeElement), "ArrowUp", {altKey: true});
        expect(field.getValues()).toEqual(["a", "b", "c"]);
        expect(onChange).toHaveBeenCalledTimes(2);
    });

    it("moves values past fixed tokens and keeps the focus on the moved one", () => {
        const fixed = document.createElement("span");
        fixed.className = "token-field-token";
        fixed.tabIndex = 0;
        const {field, host} = mount({orderable: true, values: ["a", "b"], fixedTokens: [fixed]});
        const second = /** @type {HTMLElement} */ (host.querySelector(".token-field-token[data-value='b']"));
        second.focus();

        press(second, "ArrowLeft", {altKey: true});
        expect(field.getValues()).toEqual(["b", "a"]);
        expect(/** @type {HTMLElement} */ (document.activeElement).dataset.value).toBe("b");

        const event = press(fixed, "ArrowRight", {altKey: true});
        expect(event.defaultPrevented).toBe(false);
        expect(field.getValues()).toEqual(["b", "a"]);
    });

    it("reorders by drag and marks the side the drop lands on", () => {
        const {field, host} = mount({orderable: true, values: ["a", "b", "c"]});
        const [a, , c] = /** @type {HTMLElement[]} */ ([...host.querySelectorAll(".token-field-token")]);
        c.getBoundingClientRect = () => /** @type {DOMRect} */ ({left: 100, width: 40, top: 0, height: 20, right: 140, bottom: 20});

        const drag = (type, target, clientX = 0) => {
            const event = new MouseEvent(type, {bubbles: true, cancelable: true, clientX});
            target.dispatchEvent(event);
            return event;
        };
        drag("dragstart", a);
        expect(a.classList.contains("is-dragging")).toBe(true);
        expect(drag("dragover", c, 130).defaultPrevented).toBe(true);
        expect(c.classList.contains("is-drag-over-after")).toBe(true);
        drag("drop", c, 130);
        drag("dragend", a);

        expect(field.getValues()).toEqual(["b", "c", "a"]);
        expect(host.querySelector(".is-drag-over-after, .is-dragging")).toBeNull();
    });

    it("does not drag in a field that is not orderable", () => {
        const {host} = mount({values: ["a", "b"]});
        const first = /** @type {HTMLElement} */ (host.querySelector(".token-field-token"));
        expect(first.draggable).toBe(false);
        expect(first.tabIndex).toBe(-1);
        expect(first.hasAttribute("tabindex")).toBe(true);
    });
});
