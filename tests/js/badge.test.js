/**
 * Tests for the badge a script builds.
 *
 * Mirrors: web/assets/js/app/badge.js
 */
import {describe, expect, it} from "vitest";
import {badgeClass, badgeHtml} from "app/badge";

describe("badgeClass()", () => {
    it("is the bare class for a neutral badge", () => {
        expect(badgeClass()).toBe("badge");
    });

    it("writes each modifier whole, in the presenter's order", () => {
        expect(badgeClass({tone: "accent", small: true, mono: true, extra: "hook"}))
            .toBe("badge badge--sm badge--accent badge--mono hook");
    });

    it("lets a badge fit its room, which a pill in a narrow column needs", () => {
        expect(badgeClass({mono: true, fit: true})).toBe("badge badge--mono badge--fit");
    });

    it("drops a tone it does not know", () => {
        expect(badgeClass({tone: /** @type {any} */ ("loud")})).toBe("badge");
    });
});

describe("badgeHtml()", () => {
    it("escapes the label", () => {
        expect(badgeHtml("<b>Default</b>", {small: true}))
            .toBe('<span class="badge badge--sm">&lt;b&gt;Default&lt;/b&gt;</span>');
    });

    it("writes its attributes escaped, and a true one bare", () => {
        expect(badgeHtml("", {tone: "warning", extra: "hook", attributes: {hidden: true, title: '"a"'}}))
            .toBe('<span class="badge badge--warning hook" hidden title="&quot;a&quot;"></span>');
    });

    it("puts a dot in a color token's color before the label", () => {
        expect(badgeHtml("Plex", {small: true, dotColor: "plex"})).toBe('<span class="badge badge--sm">'
            + '<span class="state-dot state-dot--data" aria-hidden="true" style="--state-dot-color: var(--plex, var(--accent))"></span>Plex</span>');
    });

    it("draws no dot for a color that is not a token's name", () => {
        expect(badgeHtml("Plex", {dotColor: "red;background:url(x)"})).toBe('<span class="badge">Plex</span>');
        expect(badgeHtml("Plex", {dotColor: ""})).toBe('<span class="badge">Plex</span>');
    });
});
