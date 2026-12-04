import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The OR divider of the connection dialog is shown and hidden with the `hidden` attribute, because
 * only a connection with two ways to sign in has something to choose between. Every rule that gives
 * `.shared-builder-divider` a display of its own outranks the browser's bare `[hidden]`, so each
 * such selector needs a later rule that hides it again under `[hidden]`, or the dialog of a
 * connection with an API key alone shows an OR with nothing above it.
 */
const sheet = "web/assets/css/app/shared-builder.css";

describe("a hidden OR divider stays hidden", () => {
    it("restates display: none after every rule that gives the divider a display", () => {
        const rules = [];
        postcss.parse(readFileSync(sheet, "utf8")).walkRules((rule) => {
            const display = rule.nodes.find((node) => node.type === "decl" && node.prop === "display");
            if (display) {
                rule.selectors.forEach((selector) => rules.push({selector, value: display.value}));
            }
        });
        const shown = rules
            .map((rule, index) => ({...rule, index}))
            .filter((rule) => /\.shared-builder-divider(--[a-z]+)?$/.test(rule.selector) && rule.value !== "none");
        const missing = shown
            .filter((rule) => !rules.slice(rule.index + 1).some((later) => later.selector === rule.selector + "[hidden]" && later.value === "none"))
            .map((rule) => rule.selector);

        expect(shown.length).toBeGreaterThan(0);
        expect(missing).toEqual([]);
    });
});
