import {describe, expect, it} from "vitest";
import {busyTitleHtml, emptyLineClass, emptyLineHtml, emptyStateHtml, emptyStateTextHtml, loadingStateHtml} from "app/empty-state";
import {iconHtml} from "app/icons";
import {spinnerHtml} from "app/spinner";

describe("empty state", () => {
    it("draws the default box with its icon, title and hint, escaping both lines", () => {
        expect(emptyStateHtml("No <tags>", {hint: "Add \"one\".", icon: "error-alert"}))
            .toBe(`<div class="empty-state">${iconHtml("error-alert", "empty-state__icon")}`
                + '<div class="empty-state__text"><p class="empty-state__title">No &lt;tags&gt;</p><p class="empty-state__hint">Add &quot;one&quot;.</p></div></div>');
    });

    it("keeps the heading and the line under it in one group, as text or as markup the caller built", () => {
        expect(emptyStateTextHtml("<b>", "Run \"it\"."))
            .toBe('<div class="empty-state__text"><p class="empty-state__title">&lt;b&gt;</p><p class="empty-state__hint">Run &quot;it&quot;.</p></div>');
        expect(emptyStateTextHtml("Alone")).toBe('<div class="empty-state__text"><p class="empty-state__title">Alone</p></div>');
        expect(emptyStateTextHtml("Path", "<q>x</q><br>gone", {markup: true}))
            .toBe('<div class="empty-state__text"><p class="empty-state__title">Path</p><p class="empty-state__hint"><q>x</q><br>gone</p></div>');
        expect(emptyStateTextHtml("Scanning…", "Wait.", {busy: true}))
            .toBe(`<div class="empty-state__text">${busyTitleHtml("Scanning…")}<p class="empty-state__hint">Wait.</p></div>`);
    });

    it("carries the large, plain and error modifiers", () => {
        expect(emptyStateHtml("Failed", {large: true, plain: true, error: true}))
            .toBe('<div class="empty-state empty-state--lg empty-state--plain empty-state--error"><div class="empty-state__text"><p class="empty-state__title">Failed</p></div></div>');
    });

    it("draws a line at the small size, as text or as markup the caller built", () => {
        expect(emptyLineHtml("<b>", {extra: "hook"}))
            .toBe('<div class="empty-state empty-state--sm hook"><span>&lt;b&gt;</span></div>');
        expect(emptyLineHtml("a<br>b", {markup: true, error: true}))
            .toBe('<div class="empty-state empty-state--sm empty-state--error"><span>a<br>b</span></div>');
    });

    it("gives a script that builds the element the line's classes", () => {
        expect(emptyLineClass()).toBe("empty-state empty-state--sm");
        expect(emptyLineClass({error: true, fill: true, extra: "hook"}))
            .toBe("empty-state empty-state--sm empty-state--error empty-state--fill hook");
    });

    it("draws the loading state as a status line led by the spinner", () => {
        expect(loadingStateHtml())
            .toBe(`<div class="empty-state empty-state--sm" role="status">${spinnerHtml()}<span>Loading…</span></div>`);
        expect(loadingStateHtml("Loading player…", {fill: true}))
            .toBe(`<div class="empty-state empty-state--sm empty-state--fill" role="status">${spinnerHtml()}<span>Loading player…</span></div>`);
    });

    it("draws a busy title as the large spinner beside the escaped title", () => {
        expect(busyTitleHtml("<b>"))
            .toBe(`<span class="empty-state__busy">${spinnerHtml({large: true})}<span class="empty-state__title">&lt;b&gt;</span></span>`);
    });

    it("matches the spinner the server draws", () => {
        expect(spinnerHtml({large: true, extra: "hook"}))
            .toBe('<span class="spinner spinner--lg hook" aria-hidden="true">'
                + '<span class="spinner__cell"></span>'.repeat(9) + "</span>");
    });
});
