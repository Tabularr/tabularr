/**
 * The Escape authority: one press closes the topmost layer and nothing else.
 *
 * Mirrors: web/assets/js/app/escape-layers.js
 *
 * Every case runs against competing page listeners on `document`, in the capture and the
 * bubble phase, registered before the authority installs its own. That is the real page,
 * where some module always listened first, and an isolated test passed while one press
 * closed a popover and the dialog under it. Keys are dispatched on the focused element,
 * as a real keypress is, never on `document` itself.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {typeof import("app/escape-layers")} */
let layers;
/** @type {string[]} */
let heard;

/** @param {KeyboardEvent} event */
function competitor(event) {
    if (event.key === "Escape") {
        heard.push(event.eventPhase === Event.CAPTURING_PHASE ? "capture" : "bubble");
    }
}

beforeEach(async () => {
    heard = [];
    document.body.innerHTML = "";
    document.addEventListener("keydown", competitor, true);
    document.addEventListener("keydown", competitor);
    // A fresh module installs its window listener after the competitors above.
    vi.resetModules();
    layers = await import("app/escape-layers");
});

afterEach(() => {
    layers.resetEscapeLayersForTests();
    layers.uninstallEscapeLayersForTests();
    document.removeEventListener("keydown", competitor, true);
    document.removeEventListener("keydown", competitor);
});

/** Presses Escape where focus is, as a real keypress arrives. */
function pressEscape() {
    const target = document.activeElement instanceof HTMLElement ? document.activeElement : document.body;
    const event = new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true});
    target.dispatchEvent(event);
    return event;
}

/**
 * A surface with a trigger: the trigger opens it, and closing it releases its layer.
 *
 * @param {HTMLElement} parent
 * @param {string} name
 */
function surface(parent, name) {
    const trigger = document.createElement("button");
    trigger.textContent = name + " trigger";
    const panel = document.createElement("div");
    panel.dataset.surface = name;
    panel.innerHTML = `<input aria-label="${name} field">`;
    panel.hidden = true;
    parent.append(trigger, panel);
    /** @type {import("app/escape-layers").EscapeLayer|null} */
    let layer = null;
    const close = vi.fn(() => {
        panel.hidden = true;
        layer?.release();
    });
    return {
        trigger,
        panel,
        close,
        open() {
            trigger.focus();
            panel.hidden = false;
            layer = layers.pushLayer({element: panel, dismiss: close, returnFocus: trigger});
            /** @type {HTMLElement} */ (panel.querySelector("input")).focus();
        },
    };
}

describe("nested popovers inside a modal", () => {
    it("closes one layer per press, returns focus to each opener, and no page listener hears it", () => {
        const modal = surface(document.body, "modal");
        modal.open();
        const popover = surface(modal.panel, "popover");
        popover.open();
        const inner = surface(popover.panel, "inner");
        inner.open();

        pressEscape();
        expect([inner.panel.hidden, popover.panel.hidden, modal.panel.hidden]).toEqual([true, false, false]);
        expect(document.activeElement).toBe(inner.trigger);

        pressEscape();
        expect([popover.panel.hidden, modal.panel.hidden]).toEqual([true, false]);
        expect(document.activeElement).toBe(popover.trigger);

        pressEscape();
        expect(modal.panel.hidden).toBe(true);
        expect(document.activeElement).toBe(modal.trigger);

        expect(heard).toEqual([]);
    });

    it("prevents the default of a press it takes", () => {
        surface(document.body, "modal").open();

        expect(pressEscape().defaultPrevented).toBe(true);
    });

    it("lets the press through to the page once nothing is open", () => {
        const event = pressEscape();

        expect(heard).toEqual(["capture", "bubble"]);
        expect(event.defaultPrevented).toBe(false);
    });

    it("leaves every other key to the page", () => {
        surface(document.body, "modal").open();
        document.body.dispatchEvent(new KeyboardEvent("keydown", {key: "Enter", bubbles: true}));

        expect(document.querySelector("[data-surface=modal]")?.hasAttribute("hidden")).toBe(false);
    });

    it("leaves a press that is composing text to the input method", () => {
        const modal = surface(document.body, "modal");
        modal.open();
        document.activeElement?.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, isComposing: true}));

        expect(modal.panel.hidden).toBe(false);
        expect(modal.close).not.toHaveBeenCalled();
    });
});

describe("a dialog that put no layer on the stack", () => {
    /**
     * A dialog over the page as a swapped-in partial draws it, such as the task log, with a
     * Close button and a control inside.
     *
     * @param {{close?: boolean, closeOff?: boolean}} [shape]
     */
    function layerlessDialog({close = true, closeOff = false} = {}) {
        document.body.innerHTML = `<main><button id="opener">View Log</button></main>
            <div class="modal-backdrop" id="log"><div class="modal-content" role="dialog" aria-modal="true">
                <div class="modal-header">${close ? `<button type="button" class="modal-close" aria-label="Close"${closeOff ? " disabled" : ""}>x</button>` : ""}</div>
                <button id="inside">Copy Log</button>
            </div></div>`;
        const closed = vi.fn(() => document.getElementById("log")?.remove());
        document.querySelector(".modal-close")?.addEventListener("click", closed);
        /** @type {HTMLElement} */ (document.getElementById("inside")).focus();
        return closed;
    }

    it("closes by its own Close button, and no page listener hears the press", () => {
        const closed = layerlessDialog();

        const event = pressEscape();

        expect(closed).toHaveBeenCalledOnce();
        expect(event.defaultPrevented).toBe(true);
        expect(heard).toEqual([]);
        expect(document.getElementById("log")).toBeNull();
    });

    it("closes before a background layer under it does", () => {
        const background = vi.fn();
        layers.pushLayer({dismiss: background, background: true});
        const closed = layerlessDialog();

        pressEscape();

        expect(closed).toHaveBeenCalledOnce();
        expect(background).not.toHaveBeenCalled();
    });

    it("leaves the press to the page when it has no Close button, or its Close button is off", () => {
        layerlessDialog({close: false});
        pressEscape();
        expect(heard).toEqual(["capture", "bubble"]);

        heard = [];
        const closed = layerlessDialog({closeOff: true});
        pressEscape();
        expect(closed).not.toHaveBeenCalled();
        expect(heard).toEqual(["capture", "bubble"]);
    });

    it("waits under a surface that has a layer of its own", () => {
        const closed = layerlessDialog();
        const popover = vi.fn();
        layers.pushLayer({element: /** @type {HTMLElement} */ (document.getElementById("inside")), dismiss: popover});

        pressEscape();

        expect(popover).toHaveBeenCalledOnce();
        expect(closed).not.toHaveBeenCalled();
    });
});

describe("a layer that asks before closing", () => {
    it("takes the press, stays on the stack, and keeps focus where it is", () => {
        const modal = surface(document.body, "modal");
        modal.open();
        const field = /** @type {HTMLElement} */ (modal.panel.querySelector("input"));
        const ask = vi.fn();
        layers.pushLayer({element: field, dismiss: ask, returnFocus: modal.trigger});

        pressEscape();

        expect(ask).toHaveBeenCalledTimes(1);
        expect(modal.close).not.toHaveBeenCalled();
        expect(document.activeElement).toBe(field);
        expect(heard).toEqual([]);
    });
});

describe("stale layers", () => {
    it("skips a layer whose surface has left the page", () => {
        const modal = surface(document.body, "modal");
        modal.open();
        const swapped = document.createElement("div");
        modal.panel.append(swapped);
        const dismissSwapped = vi.fn();
        layers.pushLayer({element: swapped, dismiss: dismissSwapped});
        swapped.remove();

        pressEscape();

        expect(dismissSwapped).not.toHaveBeenCalled();
        expect(modal.close).toHaveBeenCalledTimes(1);
    });

    it("skips a layer whose surface was hidden without releasing it", () => {
        const modal = surface(document.body, "modal");
        modal.open();
        const popover = surface(modal.panel, "popover");
        popover.open();
        popover.panel.hidden = true;

        pressEscape();

        expect(popover.close).not.toHaveBeenCalled();
        expect(modal.close).toHaveBeenCalledTimes(1);
    });

    it("reports a layer whose surface has gone as no longer open", () => {
        const panel = document.createElement("div");
        document.body.append(panel);
        const layer = layers.pushLayer({element: panel, dismiss: () => {}});
        panel.remove();

        expect(layer.isOpen()).toBe(false);
        expect(layers.hasOpenLayer()).toBe(false);
    });
});

describe("stack order", () => {
    it("keeps one entry for a surface opened twice and moves it to the top", () => {
        const first = surface(document.body, "first");
        first.open();
        const second = surface(document.body, "second");
        second.open();
        first.open();

        pressEscape();
        expect(first.close).toHaveBeenCalledTimes(1);
        expect(second.close).not.toHaveBeenCalled();

        pressEscape();
        expect(second.close).toHaveBeenCalledTimes(1);
        expect(first.close).toHaveBeenCalledTimes(1);
    });

    it("releases once, and a second release does nothing to the layers above", () => {
        const below = surface(document.body, "below");
        below.open();
        const panel = document.createElement("div");
        document.body.append(panel);
        const layer = layers.pushLayer({element: panel, dismiss: () => {}});
        const above = surface(document.body, "above");
        above.open();

        layer.release();
        layer.release();

        expect(layer.isOpen()).toBe(false);
        pressEscape();
        expect(above.close).toHaveBeenCalledTimes(1);
        pressEscape();
        expect(below.close).toHaveBeenCalledTimes(1);
    });

    it("keeps a background layer under surfaces opened before and after it", () => {
        const before = surface(document.body, "before");
        before.open();
        const leaveSelectMode = vi.fn();
        const background = layers.pushLayer({dismiss: () => {
            leaveSelectMode();
            background.release();
        }, background: true});
        const after = surface(document.body, "after");
        after.open();

        pressEscape();
        pressEscape();
        expect(after.close).toHaveBeenCalledTimes(1);
        expect(before.close).toHaveBeenCalledTimes(1);
        expect(leaveSelectMode).not.toHaveBeenCalled();

        pressEscape();
        expect(leaveSelectMode).toHaveBeenCalledTimes(1);
        expect(heard).toEqual([]);
    });
});

describe("passive layers", () => {
    it("close on a press that a surface above them takes", () => {
        const modal = surface(document.body, "modal");
        modal.open();
        const tooltip = document.createElement("div");
        document.body.append(tooltip);
        const hideTooltip = vi.fn();
        const hint = layers.pushLayer({element: tooltip, dismiss: () => {
            hideTooltip();
            hint.release();
        }, passive: true});

        pressEscape();

        expect(hideTooltip).toHaveBeenCalledTimes(1);
        expect(modal.close).toHaveBeenCalledTimes(1);
    });

    it("never take the press for themselves", () => {
        const tooltip = document.createElement("div");
        document.body.append(tooltip);
        const hideTooltip = vi.fn();
        layers.pushLayer({element: tooltip, dismiss: hideTooltip, passive: true});

        pressEscape();

        expect(hideTooltip).toHaveBeenCalledTimes(1);
        expect(heard).toEqual(["capture", "bubble"]);
        expect(layers.hasOpenLayer()).toBe(false);
    });
});

describe("focusedOpener()", () => {
    it("names the focused control, and nothing when focus rests on the page", () => {
        const button = document.createElement("button");
        document.body.append(button);
        button.focus();
        expect(layers.focusedOpener()).toBe(button);

        button.blur();
        expect(layers.focusedOpener()).toBeNull();
    });
});

describe("topSurfaceElement", () => {
    it("names the newest surface, passing over background and passive layers", () => {
        const dialog = document.createElement("div");
        const tooltip = document.createElement("div");
        const panel = document.createElement("div");
        document.body.append(dialog, tooltip, panel);

        expect(layers.topSurfaceElement()).toBeNull();
        layers.pushLayer({element: dialog, dismiss: () => {}});
        layers.pushLayer({element: tooltip, dismiss: () => {}, passive: true});
        layers.pushLayer({element: panel, dismiss: () => {}, background: true});

        expect(layers.topSurfaceElement()).toBe(dialog);
    });

    it("drops a surface that has been hidden", () => {
        const dialog = document.createElement("div");
        const popover = document.createElement("div");
        document.body.append(dialog, popover);
        layers.pushLayer({element: dialog, dismiss: () => {}});
        layers.pushLayer({element: popover, dismiss: () => {}});

        popover.hidden = true;

        expect(layers.topSurfaceElement()).toBe(dialog);
    });
});
