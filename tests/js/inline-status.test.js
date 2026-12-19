/**
 * Tests for the status line a script builds or updates.
 *
 * Mirrors: web/assets/js/app/inline-status.js
 */
import {describe, expect, it} from "vitest";
import {inlineStatusContent, inlineStatusHtml, setInlineStatus} from "app/inline-status";
import {iconHtml} from "app/icons";
import {spinnerHtml} from "app/spinner";

describe("inlineStatusHtml()", () => {
    it("draws a neutral line with no icon", () => {
        expect(inlineStatusHtml("Testing connection…"))
            .toBe('<div class="inline-status"><span class="inline-status__text">Testing connection…</span></div>');
    });

    it("draws a name the message marks as a name and escapes the rest", () => {
        expect(inlineStatusHtml("Open <it> on the \u2061Metadata Matches\u2062 page."))
            .toBe('<div class="inline-status"><span class="inline-status__text">Open &lt;it&gt; on the '
                + '<span class="option-name">Metadata Matches</span> page.</span></div>');
    });

    it("leads a toned line with its icon and carries each modifier", () => {
        expect(inlineStatusHtml("Saved.", {tone: "success", small: true, fade: true, extra: "hook", role: "status"}))
            .toBe('<div class="inline-status inline-status--sm inline-status--success inline-status--fade hook" role="status">'
                + iconHtml("status-success", "inline-status__icon")
                + '<span class="inline-status__text">Saved.</span></div>');
    });

    it("draws news, a choice, or a limit in the info tone with the info icon, as the PHP twin does", () => {
        expect(inlineStatusHtml("Listing is off.", {tone: "info"}))
            .toBe('<div class="inline-status inline-status--info">'
                + iconHtml("status-info", "inline-status__icon")
                + '<span class="inline-status__text">Listing is off.</span></div>');
    });

    it("escapes text and passes markup the caller built", () => {
        expect(inlineStatusContent("<b>")).toBe('<span class="inline-status__text">&lt;b&gt;</span>');
        expect(inlineStatusContent("<b>x</b>", {markup: true})).toBe('<span class="inline-status__text"><b>x</b></span>');
    });

    it("leads a busy line with the spinner", () => {
        expect(inlineStatusContent("Queuing…", {busy: true, tone: "error"}))
            .toBe(spinnerHtml({extra: "inline-status__icon"}) + '<span class="inline-status__text">Queuing…</span>');
    });

    it("draws an empty message as an empty holder without tone, in the element it is given", () => {
        expect(inlineStatusHtml("", {tone: "error", fade: true, extra: "hook", role: "alert", tag: "p"}))
            .toBe('<p class="inline-status hook" role="alert"></p>');
        expect(inlineStatusHtml("", {small: true}))
            .toBe('<div class="inline-status inline-status--sm"></div>');
    });
});

describe("setInlineStatus()", () => {
    it("writes the tone and keeps the element's hooks", () => {
        const el = document.createElement("div");
        el.className = "hook inline-status--success";
        el.hidden = true;
        setInlineStatus(el, "Refused.", {tone: "error"});
        expect(el.className).toBe("hook inline-status inline-status--error");
        expect(el.hidden).toBe(false);
        expect(el.querySelector(".inline-status__icon")).not.toBeNull();
        expect(el.textContent).toBe("Refused.");
    });

    it("empties the line and drops its tone and fade", () => {
        const el = document.createElement("div");
        setInlineStatus(el, "Saved.", {tone: "success", fade: true});
        expect(el.classList.contains("inline-status--fade")).toBe(true);
        setInlineStatus(el, "", {tone: "success", fade: true});
        expect(el.className).toBe("inline-status");
        expect(el.innerHTML).toBe("");
    });

    it("tolerates a missing element", () => {
        expect(() => setInlineStatus(null, "x")).not.toThrow();
    });
});
