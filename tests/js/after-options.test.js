/**
 * The after options of a dialog footer: the Options popover, the line saying what follows
 * the action, and the changed mark.
 *
 * Mirrors: web/assets/js/app/after-options.js
 *
 * The footer is built as `partials/ctx-dialog-after-options.php` renders it, with Ask
 * Connections to Rescan checked by default and the rename under it not.
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it} from "vitest";
import {installAfterOptions} from "app/after-options";
import {resetEscapeLayersForTests} from "app/escape-layers";

function footer() {
    document.body.innerHTML = `
        <div class="ctx-dialog-after" data-after-options>
            <span data-after-options-summary>Ask connections to rescan</span>
            <button type="button" data-after-options-toggle aria-expanded="false">
                Options <span class="state-dot" data-after-options-changed hidden></span>
            </button>
            <div class="popover popover--fixed" data-after-options-popover hidden>
                <label><input type="checkbox" name="ask_connections_to_rescan" checked data-after-summary="ask connections to rescan"> Ask Connections to Rescan</label>
                <label><input type="checkbox" name="rename_in_media_manager" data-after-summary="rename in Sonarr" data-after-requires="ask_connections_to_rescan"> Rename in Sonarr</label>
                <label><input type="checkbox" name="check_file_use" checked> Skip files in use</label>
            </div>
        </div>
        <p id="outside">Elsewhere</p>`;
}

/** @param {string} selector */
function el(selector) {
    const found = document.querySelector(selector);
    if (!(found instanceof HTMLElement)) {
        throw new Error("Missing " + selector);
    }
    return found;
}

/** @param {string} name */
function toggleBox(name) {
    const box = /** @type {HTMLInputElement} */ (el(`input[name="${name}"]`));
    box.checked = !box.checked;
    box.dispatchEvent(new Event("change", {bubbles: true}));
}

beforeAll(() => {
    installAfterOptions();
});

beforeEach(() => {
    footer();
});

afterEach(() => {
    el("#outside").click();
    resetEscapeLayersForTests();
    document.body.innerHTML = "";
});

describe("after options", () => {
    it("opens the popover from the Options button and closes it on a second press", () => {
        el("[data-after-options-toggle]").click();

        expect(el("[data-after-options-popover]").hidden).toBe(false);
        expect(el("[data-after-options-toggle]").getAttribute("aria-expanded")).toBe("true");

        el("[data-after-options-toggle]").click();

        expect(el("[data-after-options-popover]").hidden).toBe(true);
        expect(el("[data-after-options-toggle]").getAttribute("aria-expanded")).toBe("false");
    });

    it("closes on a click outside and stays open on a click inside", () => {
        el("[data-after-options-toggle]").click();

        el('input[name="check_file_use"]').click();
        expect(el("[data-after-options-popover]").hidden).toBe(false);

        el("#outside").click();
        expect(el("[data-after-options-popover]").hidden).toBe(true);
    });

    it("names each checked push in the line and leaves the file use box out", () => {
        toggleBox("check_file_use");
        expect(el("[data-after-options-summary]").textContent).toBe("Ask connections to rescan");

        toggleBox("ask_connections_to_rescan");

        expect(el("[data-after-options-summary]").textContent).toBe("");
    });

    it("keeps a rename live only while its rescan is checked, and names it after the rescan", () => {
        toggleBox("rename_in_media_manager");
        expect(el("[data-after-options-summary]").textContent).toBe("Ask connections to rescan, rename in Sonarr");

        toggleBox("ask_connections_to_rescan");
        const rename = /** @type {HTMLInputElement} */ (el('input[name="rename_in_media_manager"]'));
        expect(rename.disabled).toBe(true);
        expect(rename.closest("label")?.classList.contains("is-disabled")).toBe(true);
        expect(el("[data-after-options-summary]").textContent).toBe("");

        toggleBox("ask_connections_to_rescan");
        expect(rename.disabled).toBe(false);
        expect(el("[data-after-options-summary]").textContent).toBe("Ask connections to rescan, rename in Sonarr");
    });

    it("marks a choice that differs from how the dialog opened, and clears the mark when it is undone", () => {
        toggleBox("check_file_use");
        expect(el("[data-after-options-changed]").hidden).toBe(false);

        toggleBox("check_file_use");
        expect(el("[data-after-options-changed]").hidden).toBe(true);
    });
});
