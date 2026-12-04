import {describe, expect, it} from "vitest";
import {modalCloseHtml, modalHelpHtml, modalTitleHtml} from "app/modal-chrome";
import {iconHtml} from "app/icons";

describe("modal chrome", () => {
    it("draws the title as an h2 with the icon before its escaped words", () => {
        expect(modalTitleHtml("a <b>", {icon: "close", id: "t", extra: "modal-title--sm"}))
            .toBe(`<h2 class="modal-title modal-title--sm" id="t">${iconHtml("close")}a &lt;b&gt;</h2>`);
    });

    it("draws a plain title with no icon, id or extra class", () => {
        expect(modalTitleHtml("History")).toBe('<h2 class="modal-title">History</h2>');
    });

    it("draws the close button with the close icon, its label and hook classes", () => {
        expect(modalCloseHtml({label: "Close preview", extra: "preview-modal-close"}))
            .toBe(`<button type="button" class="modal-close preview-modal-close" aria-label="Close preview">${iconHtml("close")}</button>`);
    });

    it("labels the close button Close by default", () => {
        expect(modalCloseHtml()).toBe(`<button type="button" class="modal-close" aria-label="Close">${iconHtml("close")}</button>`);
    });

    it("names the action that closes the dialog", () => {
        expect(modalCloseHtml({label: "Close help", action: "help.close"}))
            .toBe(`<button type="button" class="modal-close" aria-label="Close help" data-action="help.close">${iconHtml("close")}</button>`);
    });

    it("draws no help button for a dialog no help page claims", () => {
        expect(modalHelpHtml("directory-picker")).toBe("");
    });
});
