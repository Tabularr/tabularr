/** Tests for shared large-modal resize and drag interactions. */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {destroyModalInteractions, initModalInteractions} from "app/modal-resize";
import {createTokenField} from "app/token-field";

const RECT = {left: 300, top: 150, right: 900, bottom: 650, width: 600, height: 500};

/** @param {string} [sizeClass] */
function buildModal(sizeClass = "modal-size--standard") {
    const backdrop = document.createElement("div");
    backdrop.className = "modal-backdrop";
    const modal = document.createElement("div");
    modal.className = "modal-content " + sizeClass;
    const header = document.createElement("div");
    header.className = "modal-header";
    header.textContent = "Dialog title";
    Object.defineProperty(modal, "getBoundingClientRect", {value: () => RECT});
    Object.defineProperty(header, "getBoundingClientRect", {value: () => ({height: 50})});
    modal.appendChild(header);
    backdrop.appendChild(modal);
    document.body.appendChild(backdrop);
    return {backdrop, modal, header};
}

/** @param {EventTarget} target @param {string} type @param {number} x @param {number} y */
function mouse(target, type, x, y) {
    target.dispatchEvent(new MouseEvent(type, {bubbles: true, button: 0, clientX: x, clientY: y}));
}

describe("large modal interactions", () => {
    beforeEach(() => {
        Object.defineProperty(window, "innerWidth", {configurable: true, value: 1200});
        Object.defineProperty(window, "innerHeight", {configurable: true, value: 800});
        initModalInteractions();
    });

    afterEach(() => {
        destroyModalInteractions();
        document.body.replaceChildren();
        document.body.removeAttribute("class");
        document.body.removeAttribute("style");
    });

    it("shows the appropriate resize cursor only while hovering near an edge", () => {
        const {modal} = buildModal();

        mouse(modal, "mousemove", 899, 400);
        expect(modal.dataset.modalResizeEdge).toBe("e");

        mouse(modal, "mousemove", 600, 400);
        expect(modal.hasAttribute("data-modal-resize-edge")).toBe(false);
    });

    it("resizes symmetrically around the modal center from an edge", () => {
        const {modal} = buildModal();

        mouse(modal, "mousedown", 899, 400);
        mouse(document, "mousemove", 949, 400);

        expect(modal.style.width).toBe("700px");
        expect(modal.style.maxWidth).toBe("none");
        expect(document.body.classList.contains("is-modal-resizing")).toBe(true);

        mouse(document, "mouseup", 949, 400);
        expect(document.body.classList.contains("is-modal-resizing")).toBe(false);
    });

    it("resizes both dimensions from a corner", () => {
        const {modal} = buildModal();

        mouse(modal, "mousedown", 899, 649);
        mouse(document, "mousemove", 949, 674);

        expect(modal.style.width).toBe("700px");
        expect(modal.style.height).toBe("550px");
    });

    it.each([[600, 700], [600, 100], [250, 400], [950, 400], [600, 649]])(
        "lets a suggestion at %i, %i receive its click across a modal edge",
        (x, y) => {
            const {modal} = buildModal("modal-size--builder");
            const host = document.createElement("div");
            modal.appendChild(host);
            const field = createTokenField(host, {
                source: {entries: [{value: "dont-encode", label: "Dont Encode"}], library: null},
                label: "Value",
            });
            host.querySelector("input[type='text']").focus();
            const option = host.querySelector("[role='option']");
            expect(option).not.toBeNull();

            mouse(option, "mousemove", x, y);
            expect(modal.hasAttribute("data-modal-resize-edge")).toBe(false);
            mouse(option, "mousedown", x, y);
            mouse(document, "mousemove", x + 20, y + 20);

            expect(field.getValues()).toEqual(["dont-encode"]);
            expect(modal.style.height).toBe("");
            expect(document.body.classList.contains("is-modal-resizing")).toBe(false);
            field.destroy();
        },
    );

    it("does not resize for a descendant outside the modal bounds", () => {
        const {modal} = buildModal();
        const overflow = document.createElement("div");
        modal.appendChild(overflow);
        const received = vi.fn();
        overflow.addEventListener("mousedown", received);

        mouse(overflow, "mousemove", 600, 700);
        mouse(overflow, "mousedown", 600, 700);

        expect(received).toHaveBeenCalledOnce();
        expect(modal.hasAttribute("data-modal-resize-edge")).toBe(false);
        expect(document.body.classList.contains("is-modal-resizing")).toBe(false);
    });

    it("lets a color input overlap a resize edge without stealing its click", () => {
        const {modal} = buildModal();
        const popover = document.createElement("div");
        popover.className = "color-popover";
        const input = document.createElement("input");
        popover.appendChild(input);
        modal.appendChild(popover);

        mouse(input, "mousemove", 899, 400);
        expect(modal.hasAttribute("data-modal-resize-edge")).toBe(false);

        const down = new MouseEvent("mousedown", {bubbles: true, cancelable: true, button: 0, clientX: 899, clientY: 400});
        input.dispatchEvent(down);
        mouse(document, "mousemove", 949, 400);

        expect(down.defaultPrevented).toBe(false);
        expect(modal.style.width).toBe("");
        expect(document.body.classList.contains("is-modal-resizing")).toBe(false);
    });

    it("drags from a header and double-click re-centers the modal", () => {
        const {modal, header} = buildModal();

        mouse(header, "mousedown", 600, 175);
        mouse(document, "mousemove", 700, 235);

        expect(modal.style.left).toBe("100px");
        expect(modal.style.top).toBe("60px");
        expect(modal.style.translate).toBe("");
        expect(modal.classList.contains("is-modal-moved")).toBe(true);

        mouse(document, "mouseup", 700, 235);
        mouse(header, "dblclick", 700, 235);
        expect(modal.style.left).toBe("0px");
        expect(modal.style.top).toBe("0px");
        expect(modal.style.translate).toBe("");
        expect(modal.classList.contains("is-modal-moved")).toBe(false);
    });

    it("does not drag when the pointer starts on a header control", () => {
        const {modal, header} = buildModal();
        const button = document.createElement("button");
        header.appendChild(button);

        mouse(button, "mousedown", 600, 175);
        mouse(document, "mousemove", 700, 235);

        expect(modal.style.translate).toBe("");
        expect(document.body.classList.contains("is-modal-dragging")).toBe(false);
    });

    it("leaves the title and the words in the header to text selection", () => {
        const {modal, header} = buildModal();
        header.innerHTML = '<div class="modal-header__main"><h2 class="modal-title">Remux</h2><span class="job-id">Task #42</span></div>';

        for (const words of [header.querySelector(".modal-title"), header.querySelector(".job-id")]) {
            const press = new MouseEvent("mousedown", {bubbles: true, cancelable: true, button: 0, clientX: 600, clientY: 175});
            words.dispatchEvent(press);
            mouse(document, "mousemove", 700, 235);
            mouse(document, "mouseup", 700, 235);

            expect(press.defaultPrevented).toBe(false);
            expect(modal.style.left).toBe("");
            expect(document.body.classList.contains("is-modal-dragging")).toBe(false);
        }
    });

    it("drags from the empty part of the header's layout boxes", () => {
        const {modal, header} = buildModal();
        header.innerHTML = '<div class="modal-header__main"><h2 class="modal-title">Remux</h2></div><div class="modal-header__actions"></div>';

        mouse(header.querySelector(".modal-header__main"), "mousedown", 600, 175);
        mouse(document, "mousemove", 700, 235);

        expect(modal.style.left).toBe("100px");
    });

    it("drags from the empty part beside an art header's name, and not from the name", () => {
        const {modal, header} = buildModal();
        header.classList.add("modal-art");
        header.innerHTML = '<div class="modal-art__backdrop"></div><div class="modal-header__main"></div><div class="modal-art__id"><p class="modal-art__name">Show</p></div>';

        mouse(header.querySelector(".modal-art__name"), "mousedown", 600, 175);
        mouse(document, "mousemove", 700, 235);
        expect(modal.style.left).toBe("");
        mouse(document, "mouseup", 700, 235);

        mouse(header.querySelector(".modal-art__id"), "mousedown", 600, 175);
        mouse(document, "mousemove", 700, 235);
        expect(modal.style.left).toBe("100px");
    });

    it("keeps a moved dialog center close enough to resize safely", () => {
        const {modal, header} = buildModal();

        mouse(header, "mousedown", 600, 175);
        mouse(document, "mousemove", 2000, 175);

        expect(modal.style.left).toBe("344px");
        expect(modal.style.top).toBe("0px");
        expect(modal.style.translate).toBe("");
    });

    it("ignores small and medium dialogs", () => {
        const {modal} = buildModal("modal-size--md");

        mouse(modal, "mousemove", 899, 400);
        mouse(modal, "mousedown", 899, 400);
        mouse(document, "mousemove", 949, 400);

        expect(modal.hasAttribute("data-modal-resize-edge")).toBe(false);
        expect(modal.style.width).toBe("");
    });

    it("is idempotent and can be cleanly destroyed", () => {
        const {modal} = buildModal();
        initModalInteractions();
        destroyModalInteractions();

        mouse(modal, "mousemove", 899, 400);
        expect(modal.hasAttribute("data-modal-resize-edge")).toBe(false);
    });
});
