import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A dialog's section heading is shown and hidden with the `hidden` attribute, as the Permissions
 * heading of the connection dialog is. Every rule that gives `.modal-form-section` a display of its
 * own outranks the browser's bare `[hidden]`, so each such selector needs a later rule that hides
 * it again under `[hidden]`, or a hidden heading stays on screen.
 */
const sheet = "web/assets/css/app/modals.css";

describe("a hidden dialog section stays hidden", () => {
    it("restates display: none after every rule that gives a section a display", () => {
        const rules = [];
        postcss.parse(readFileSync(sheet, "utf8")).walkRules((rule) => {
            const display = rule.nodes.find((node) => node.type === "decl" && node.prop === "display");
            if (display) {
                rule.selectors.forEach((selector) => rules.push({selector, value: display.value}));
            }
        });
        const missing = rules
            .map((rule, index) => ({...rule, index}))
            .filter((rule) => /\.modal-form-section$/.test(rule.selector) && rule.value !== "none")
            .filter((rule) => !rules.slice(rule.index + 1).some((later) => later.selector === rule.selector + "[hidden]" && later.value === "none"))
            .map((rule) => rule.selector);

        expect(missing).toEqual([]);
    });
});
