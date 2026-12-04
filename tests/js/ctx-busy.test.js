import {afterEach, describe, expect, it, vi} from "vitest";
import {beginDelayedButtonBusy, beginDelayedDialogBusy} from "app/ctx-busy";
import {pushLayer, resetEscapeLayersForTests} from "app/escape-layers";

afterEach(() => {
    vi.useRealTimers();
    resetEscapeLayersForTests();
    document.body.innerHTML = "";
});

const pressEscape = () => window.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}));

describe("CTX pending feedback", () => {
    it("disables immediately and skips the spinner for a quick button request", () => {
        vi.useFakeTimers();
        document.body.innerHTML = '<button type="button">Rename</button>';
        const button = document.querySelector("button");
        const endBusy = beginDelayedButtonBusy(button);

        expect(button.disabled).toBe(true);
        expect(button.getAttribute("aria-busy")).toBe("true");
        vi.advanceTimersByTime(100);
        endBusy();
        vi.advanceTimersByTime(300);

        expect(button.querySelector(".ctx-button-spinner")).toBeNull();
        expect(button.disabled).toBe(false);
        expect(button.hasAttribute("aria-busy")).toBe(false);
    });

    it("shows a spinner inside a button after the delay and removes it on completion", () => {
        vi.useFakeTimers();
        document.body.innerHTML = '<button type="button">Rename</button>';
        const button = document.querySelector("button");
        const endBusy = beginDelayedButtonBusy(button);

        vi.advanceTimersByTime(299);
        expect(button.querySelector(".ctx-button-spinner")).toBeNull();
        vi.advanceTimersByTime(1);
        expect(button.querySelector(".ctx-button-spinner.fa-spin")).not.toBeNull();
        expect(button.textContent).toBe("Rename");

        endBusy();
        expect(button.querySelector(".ctx-button-spinner")).toBeNull();
    });

    it("shows a delayed loader while a dialog partial opens", () => {
        vi.useFakeTimers();
        document.body.innerHTML = '<div id="ctx-dialog-anchor"></div>';
        const endBusy = beginDelayedDialogBusy();

        vi.advanceTimersByTime(299);
        expect(document.querySelector(".ctx-dialog-loader")).toBeNull();
        vi.advanceTimersByTime(1);
        expect(document.querySelector(".ctx-dialog-loader [role='status']")).not.toBeNull();

        endBusy();
        expect(document.querySelector(".ctx-dialog-loader")).toBeNull();
    });

    it("shows the loader in the mount a dialog arrives in", () => {
        vi.useFakeTimers();
        document.body.innerHTML = '<div id="ctx-dialog-anchor"></div><div id="title-tag-dialog-mount"></div>';
        const mount = document.getElementById("title-tag-dialog-mount");
        const endBusy = beginDelayedDialogBusy(mount);

        vi.advanceTimersByTime(300);
        expect(mount.querySelector(".ctx-dialog-loader")).not.toBeNull();
        expect(document.querySelector("#ctx-dialog-anchor .ctx-dialog-loader")).toBeNull();

        endBusy();
        expect(mount.querySelector(".ctx-dialog-loader")).toBeNull();
    });

    it("does not reopen a loader after the dialog is dismissed", () => {
        vi.useFakeTimers();
        document.body.innerHTML = '<div id="ctx-dialog-anchor"></div>';
        beginDelayedDialogBusy();

        document.getElementById("ctx-dialog-anchor").dispatchEvent(new Event("ctx:dialogDismissed"));
        vi.advanceTimersByTime(300);

        expect(document.querySelector(".ctx-dialog-loader")).toBeNull();
    });

    it("keeps Escape from closing the surface under a dialog that is still loading", () => {
        vi.useFakeTimers();
        document.body.innerHTML = '<div id="ctx-dialog-anchor"></div>';
        const closePanel = vi.fn();
        pushLayer({dismiss: closePanel, background: true});
        const endBusy = beginDelayedDialogBusy();

        pressEscape();
        vi.advanceTimersByTime(300);
        pressEscape();
        expect(closePanel).not.toHaveBeenCalled();

        endBusy();
        pressEscape();
        expect(closePanel).toHaveBeenCalledTimes(1);
    });

    it("gives Escape back once the dialog is dismissed before it loads", () => {
        document.body.innerHTML = '<div id="ctx-dialog-anchor"></div>';
        const closePanel = vi.fn();
        pushLayer({dismiss: closePanel, background: true});
        beginDelayedDialogBusy();

        document.getElementById("ctx-dialog-anchor").dispatchEvent(new Event("ctx:dialogDismissed"));
        pressEscape();

        expect(closePanel).toHaveBeenCalledTimes(1);
    });
});
