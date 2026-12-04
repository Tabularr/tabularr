/**
 * Tests for the callout a script builds or fills.
 *
 * Mirrors: web/assets/js/app/callout.js
 */
import {describe, expect, it} from "vitest";
import {calloutContent, calloutHtml, setCallout, setCalloutText, toggleCallout} from "app/callout";
import {iconHtml} from "app/icons";

describe("calloutHtml()", () => {
    it("draws the accent callout with its body in a span", () => {
        expect(calloutHtml("Saved.")).toBe('<div class="callout"><span>Saved.</span></div>');
    });

    it("writes each option's class in the presenter's order", () => {
        expect(calloutHtml("Saved.", {tone: "warning", icon: "status-warning", small: true, breakAll: true, extra: "hook", attributes: {role: "note"}, tag: "aside"}))
            .toBe('<aside class="callout callout--warning callout--sm callout--break hook" role="note">'
                + iconHtml("status-warning") + "<span>Saved.</span></aside>");
    });

    it("writes each tone's modifier", () => {
        expect(calloutHtml("x", {tone: "info"})).toContain('class="callout callout--info"');
        expect(calloutHtml("x", {tone: "success"})).toContain('class="callout callout--success"');
        expect(calloutHtml("x", {tone: "danger"})).toContain('class="callout callout--danger"');
        expect(calloutHtml("x", {tone: "guide"})).toContain('class="callout callout--guide"');
    });

    it("escapes text and an attribute, and passes markup the caller built", () => {
        expect(calloutHtml("<b>", {attributes: {"aria-label": '"A" & B'}}))
            .toBe('<div class="callout" aria-label="&quot;A&quot; &amp; B"><span>&lt;b&gt;</span></div>');
        expect(calloutContent("<b>x</b>", {markup: true, bodyTag: ""})).toBe("<b>x</b>");
    });

    it("draws an empty body with no icon as a holder", () => {
        expect(calloutHtml("", {small: true})).toBe('<div class="callout callout--sm"></div>');
    });

    it("joins the body as the presenter does", () => {
        expect(calloutHtml("It is instant. A copy is not. It holds 55.8 MB."))
            .toBe('<div class="callout"><span>It is instant. A&nbsp;copy is not. It&nbsp;holds 55.8&nbsp;MB.</span></div>');
    });

    it("draws a tip with its key and the X that hides it, as the presenter does", () => {
        const tip = {id: "bulk-rename.tokens", key: "help.bulk-rename.tokens"};

        expect(calloutHtml("Click a token.", {tone: "guide", icon: "guide", small: true, extra: "hook", tip}))
            .toBe('<div class="callout callout--guide callout--sm callout--tip hook" data-help-tip="bulk-rename.tokens">'
                + iconHtml("guide")
                + '<button type="button" class="btn btn--icon btn--xs btn--quiet callout-hide" data-action="tip.hide"'
                + ' data-notice-key="help.bulk-rename.tokens" aria-label="Hide this tip"'
                + ' data-tooltip="Hide this tip for good. Show Hidden Tips Again on Settings → General brings it back.">'
                + iconHtml("close") + "</button><span>Click a token.</span></div>");
    });

    it("leads a busy callout with a spinning icon", () => {
        expect(calloutContent("Checking…", {busy: true, icon: "status-success"}))
            .toBe(iconHtml("busy-spinner", "fa-spin") + "<span>Checking…</span>");
    });
});

describe("setCallout()", () => {
    it("rewrites the element's classes and body, keeping the hook classes it is given", () => {
        const el = document.createElement("div");
        el.className = "callout callout--danger stale";
        setCallout(el, "Saved. A copy stays.", {tone: "success", icon: "status-success", small: true, extra: "hook"});
        expect(el.className).toBe("callout callout--success callout--sm hook");
        expect(el.innerHTML).toBe(iconHtml("status-success") + "<span>Saved. A&nbsp;copy stays.</span>");
    });

    it("ignores a missing element", () => {
        expect(() => setCallout(null, "x")).not.toThrow();
    });
});

describe("setCalloutText()", () => {
    it("writes escaped text with its words joined", () => {
        const el = document.createElement("span");
        setCalloutText(el, "Rename <all>. 3 files remain.");
        expect(el.innerHTML).toBe("Rename &lt;all&gt;. 3&nbsp;files remain.");
    });
});

describe("toggleCallout()", () => {
    it("makes an element a callout of a tone and takes the classes off again, keeping its own", () => {
        const el = document.createElement("span");
        el.className = "sm-foot-note is-running";
        el.innerHTML = "<span>Clean Subtitles is running.</span>";

        toggleCallout(el, true, {tone: "info", small: true});
        expect(el.className).toBe("sm-foot-note is-running callout callout--info callout--sm");
        toggleCallout(el, true, {tone: "warning", small: true});
        expect(el.className).toBe("sm-foot-note is-running callout callout--warning callout--sm");
        toggleCallout(el, false);
        expect(el.className).toBe("sm-foot-note is-running");
        expect(el.innerHTML).toBe("<span>Clean Subtitles is running.</span>");
    });
});
