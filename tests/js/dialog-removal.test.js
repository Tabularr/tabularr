import {afterEach, describe, expect, it, vi} from "vitest";
import {watchDialogRemoval} from "app/dialog-removal";

const observers = [];
afterEach(() => {
    observers.splice(0).forEach(observer => observer?.disconnect());
    document.body.replaceChildren();
    vi.restoreAllMocks();
});

/** Mounts a dialog with the surface button nested beneath its anchor. */
function mount() {
    const anchor = document.createElement("div");
    anchor.id = "ctx-dialog-anchor";
    const dialog = document.createElement("div");
    const button = document.createElement("button");
    dialog.append(button);
    anchor.append(dialog);
    document.body.append(anchor);
    return {anchor, dialog, button};
}

/** Retains each observer for cleanup after the test. */
function watch(button, close, previous) {
    const observer = watchDialogRemoval(button, close, previous);
    observers.push(observer);
    return observer;
}

describe("watchDialogRemoval", () => {
    it("ignores mutations while the button remains connected and closes after a nested removal", async () => {
        const {anchor, dialog, button} = mount();
        const close = vi.fn();
        watch(() => button, close);
        anchor.append(document.createElement("span"));
        await Promise.resolve();
        expect(close).not.toHaveBeenCalled();
        dialog.remove();
        await Promise.resolve();
        expect(close).toHaveBeenCalledOnce();
    });

    it("lets the surface disconnect the observer when closing", async () => {
        const {anchor, button} = mount();
        const close = vi.fn(() => observer.disconnect());
        const observer = watch(() => button, close);
        button.remove();
        await Promise.resolve();
        anchor.append(document.createElement("span"));
        await Promise.resolve();
        expect(close).toHaveBeenCalledOnce();
    });

    it("disconnects a previous observer before replacing it", async () => {
        const {anchor, button} = mount();
        const firstClose = vi.fn();
        const first = watch(() => button, firstClose);
        const secondButton = document.createElement("button");
        anchor.append(secondButton);
        const secondClose = vi.fn();
        watch(() => secondButton, secondClose, first);
        button.remove();
        await Promise.resolve();
        expect(firstClose).not.toHaveBeenCalled();
        expect(secondClose).not.toHaveBeenCalled();
        secondButton.remove();
        await Promise.resolve();
        expect(secondClose).toHaveBeenCalledOnce();
    });

    it("keeps independent surfaces observing when no previous observer is passed", async () => {
        const {anchor, button} = mount();
        const other = document.createElement("button");
        anchor.append(other);
        const firstClose = vi.fn();
        const secondClose = vi.fn();
        watch(() => button, firstClose);
        watch(() => other, secondClose);
        button.remove();
        other.remove();
        await Promise.resolve();
        expect(firstClose).toHaveBeenCalledOnce();
        expect(secondClose).toHaveBeenCalledOnce();
    });

    it("reads the current button and ignores a cleared button", async () => {
        const {anchor, button} = mount();
        let current = button;
        const close = vi.fn();
        watch(() => current, close);
        current = null;
        button.remove();
        await Promise.resolve();
        expect(close).not.toHaveBeenCalled();
        current = button;
        anchor.append(document.createElement("span"));
        await Promise.resolve();
        expect(close).toHaveBeenCalledOnce();
    });

    it("returns null when the dialog anchor is missing", () => {
        expect(watch(() => null, vi.fn())).toBeNull();
    });

    it("rejects a non-HTML dialog anchor", () => {
        const anchor = document.createElementNS("http://www.w3.org/2000/svg", "svg");
        anchor.id = "ctx-dialog-anchor";
        document.body.append(anchor);
        expect(watch(() => null, vi.fn())).toBeNull();
    });

    it("disconnects the previous observer even when the anchor is missing", async () => {
        const {anchor, button} = mount();
        const close = vi.fn();
        const previous = watch(() => button, close);
        anchor.id = "different-anchor";
        expect(watch(() => button, close, previous)).toBe(previous);
        button.remove();
        await Promise.resolve();
        expect(close).not.toHaveBeenCalled();
    });
});
