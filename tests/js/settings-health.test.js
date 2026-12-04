/**
 * Tests for settings-health.js, the dismiss dialog of a task failure item on Settings → Status.
 *
 * Mirrors: web/assets/js/app/settings-health.js
 */

import {beforeAll, beforeEach, describe, expect, it} from "vitest";
import {installActionDelegation} from "app/actions";

beforeAll(async () => {
    installActionDelegation();
    await import("app/settings-health");
});

beforeEach(() => {
    document.body.innerHTML = ""
        + '<section id="health">'
        + '  <button type="button" class="status-health-dismiss" data-action="status.open-health-dismiss" data-dialog-id="health-dismiss-task-failures">x</button>'
        + '  <div class="modal-backdrop" id="health-dismiss-task-failures" hidden>'
        + '    <div class="modal-content">'
        + '      <form class="modal-form" data-hx-before-request="status.health-dismiss-sent">'
        + '        <input type="checkbox" name="remember" value="1">'
        + '        <div class="modal-footer">'
        + '          <button type="button" class="btn btn--ghost" data-action="status.close-health-dismiss">Cancel</button>'
        + '          <button type="submit" class="btn btn--secondary" name="choice" value="keep">Dismiss only</button>'
        + '          <button type="submit" class="btn btn--primary" name="choice" value="review">Mark reviewed</button>'
        + "        </div>"
        + "      </form>"
        + "    </div>"
        + "  </div>"
        + "</section>";
});

/** @returns {HTMLElement} */
function dialog() {
    return /** @type {HTMLElement} */ (document.getElementById("health-dismiss-task-failures"));
}

function open() {
    /** @type {HTMLElement} */ (document.querySelector(".status-health-dismiss")).click();
}

describe("the task alert dismiss dialog", () => {
    it("opens on the dismiss button with Remember unchecked and focus on Mark Reviewed", () => {
        /** @type {HTMLInputElement} */ (dialog().querySelector('input[name="remember"]')).checked = true;

        open();

        expect(dialog().hidden).toBe(false);
        expect(/** @type {HTMLInputElement} */ (dialog().querySelector('input[name="remember"]')).checked).toBe(false);
        expect(document.activeElement?.textContent).toBe("Mark reviewed");
    });

    it("closes on Cancel", () => {
        open();
        /** @type {HTMLElement} */ (dialog().querySelector('[data-action="status.close-health-dismiss"]')).click();

        expect(dialog().hidden).toBe(true);
    });

    it("closes on Escape", () => {
        open();
        document.activeElement?.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));

        expect(dialog().hidden).toBe(true);
    });

    it("closes before its form's request, because the response replaces the section", () => {
        open();
        dialog().querySelector("form")?.dispatchEvent(new CustomEvent("htmx:beforeRequest", {bubbles: true}));

        expect(dialog().hidden).toBe(true);
    });

    it("closes on a press and release on the backdrop", () => {
        open();
        dialog().dispatchEvent(new MouseEvent("mousedown", {bubbles: true}));
        dialog().dispatchEvent(new MouseEvent("mouseup", {bubbles: true}));

        expect(dialog().hidden).toBe(true);
    });
});
