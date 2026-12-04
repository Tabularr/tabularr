import {readFileSync} from "node:fs";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * The trigger wizard's Set up step holds a panel for each of Sonarr, Radarr, and Lidarr and shows
 * only the trigger's own with the `hidden` attribute, and the footer's check lines are hidden the
 * same way while there are none. A rule that gives one of these classes a display of its own
 * outranks the browser's bare `[hidden]`, so each needs a later rule that hides it again under
 * `[hidden]`, or a Sonarr trigger also shows the Add to Radarr and Add to Lidarr panels.
 */
const sheet = "web/assets/css/app/settings-security.css";
const hiddenByAttribute = [".wizard-set-webhook", ".wizard-app-status"];

describe("a hidden trigger wizard panel stays hidden", () => {
    it("restates display: none after every rule that gives a panel a display", () => {
        const rules = [];
        postcss.parse(readFileSync(sheet, "utf8")).walkRules((rule) => {
            const display = rule.nodes.find((node) => node.type === "decl" && node.prop === "display");
            if (display) {
                rule.selectors.forEach((selector) => rules.push({selector, value: display.value}));
            }
        });
        const missing = rules
            .map((rule, index) => ({...rule, index}))
            .filter((rule) => hiddenByAttribute.includes(rule.selector) && rule.value !== "none")
            .filter((rule) => !rules.slice(rule.index + 1).some((later) => later.selector === rule.selector + "[hidden]" && later.value === "none"))
            .map((rule) => rule.selector);

        expect(missing).toEqual([]);
    });
});
