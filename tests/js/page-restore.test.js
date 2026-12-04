/**
 * A page restored from the back/forward cache loads again.
 *
 * Mirrors: web/assets/js/app/page-restore.js
 */

import {describe, expect, it, vi} from "vitest";

import {installPageRestoreReload} from "app/page-restore";

/** A window stand-in whose reload a test can count. */
function fakeWindow() {
    const target = new EventTarget();
    return Object.assign(target, {location: {reload: vi.fn()}});
}

/** @param {boolean} persisted */
function pageShow(persisted) {
    const event = new Event("pageshow");
    Object.defineProperty(event, "persisted", {value: persisted});
    return event;
}

describe("installPageRestoreReload", () => {
    it("loads a page WebKit restored from its cache again", () => {
        const win = fakeWindow();
        installPageRestoreReload(/** @type {any} */ (win));

        win.dispatchEvent(pageShow(true));

        expect(win.location.reload).toHaveBeenCalledTimes(1);
    });

    it("leaves a page the server just sent alone", () => {
        const win = fakeWindow();
        installPageRestoreReload(/** @type {any} */ (win));

        win.dispatchEvent(pageShow(false));

        expect(win.location.reload).not.toHaveBeenCalled();
    });
});
