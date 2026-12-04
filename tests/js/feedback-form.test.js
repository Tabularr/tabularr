/**
 * Tests for the feedback form's Tabularr Details field.
 *
 * Mirrors: feedback/public/assets/feedback.js
 */

import {readFileSync} from "node:fs";
import {beforeEach, describe, expect, it, vi} from "vitest";

const source = readFileSync("feedback/public/assets/feedback.js", "utf8");

/** Runs feedback.js as the form's page does, opened by a link with this part behind the #. */
function open(hash, value = "") {
    document.body.innerHTML = '<div class="fb-refused" id="reason" tabindex="-1"></div><form><input id="app"><button id="app-clear" type="button" hidden></button></form>';
    document.getElementById("app").value = value;
    document.getElementById("reason").scrollIntoView = vi.fn();
    window.history.replaceState(null, "", "/" + hash);
    window.eval(source);
    return {field: document.getElementById("app"), clear: document.getElementById("app-clear")};
}

describe("feedback form", () => {
    beforeEach(() => { window.history.replaceState(null, "", "/"); });

    it("fills Tabularr Details from the link and takes it out of the address", () => {
        const {field, clear} = open("#version=0.1.0.12600-beta&system=Debian%20GNU%2FLinux%2013%20%28trixie%29&install=.deb%20package");

        expect(field.value).toBe("Tabularr 0.1.0.12600-beta, Debian GNU/Linux 13 (trixie), .deb package");
        expect(clear.hidden).toBe(false);
        expect(window.location.hash).toBe("");
    });

    it("leaves the field empty without a link", () => {
        const {field, clear} = open("");

        expect(field.value).toBe("");
        expect(clear.hidden).toBe(true);
    });

    it("keeps what the form already holds", () => {
        expect(open("#version=9.9", "Mine").field.value).toBe("Mine");
    });

    it("takes no value the app does not write", () => {
        expect(open("#version=%3Cb%3E&system=" + "a".repeat(61) + "&install=Docker&other=x").field.value).toBe("Docker");
        expect(open("#version=1%0A2&system=&install=%00").field.value).toBe("");
        expect(open("#%E0%A4%A&&&=").field.value).toBe("");
    });

    it("clears the field and hides Clear", () => {
        const {field, clear} = open("#install=Docker");
        clear.click();

        expect(field.value).toBe("");
        expect(clear.hidden).toBe(true);
        expect(document.activeElement).toBe(field);

        field.value = "typed";
        field.dispatchEvent(new Event("input"));
        expect(clear.hidden).toBe(false);
    });

    it("sends once for two presses, and again after the page comes back", () => {
        const {field} = open("");
        const press = () => field.form.dispatchEvent(new Event("submit", {cancelable: true}));

        expect([press(), press()]).toEqual([true, false]);
        window.dispatchEvent(new Event("pageshow"));
        expect(press()).toBe(true);
    });

    it("puts the reader at the reason a form was refused", () => {
        open("#reason");
        expect(document.activeElement?.id).toBe("reason");
        expect(document.getElementById("reason").scrollIntoView).toHaveBeenCalledOnce();
        expect(window.location.hash).toBe("#reason");
    });

    it("does nothing on a page without the form", () => {
        document.body.innerHTML = "";
        window.history.replaceState(null, "", "/sent#x=y");
        expect(() => window.eval(source)).not.toThrow();
    });
});
