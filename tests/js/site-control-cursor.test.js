// @vitest-environment jsdom
import {readFileSync} from "node:fs";
import path from "node:path";
import {describe, expect, it} from "vitest";

/**
 * Every clickable control on tabularr.com and on the preset website shows the hand: the close button
 * of the screenshot viewer, every button of the Send to My Tabularr box, and every button, menu, and
 * summary a page draws, even one whose own rule forgets to say so. The preset website loads
 * tabularr.com's stylesheet before its own, so the two are read together, in that order.
 *
 * Mirrors: site/public/assets/site.css, presets/public/assets/presets.css
 */

const ROOT = process.cwd();
const read = (file) => readFileSync(path.join(ROOT, file), "utf8");
const SITE_CSS = read("site/public/assets/site.css");
const PRESETS_CSS = read("presets/public/assets/presets.css");

/** The cursor each rule of the stylesheets sets, with its selector, in source order. */
function cursorRules(...sheets) {
    const rules = [];
    for (const css of sheets) {
        const style = document.createElement("style");
        style.textContent = css;
        document.head.append(style);
        const walk = (list) => {
            for (const rule of Array.from(list)) {
                if (rule.cssRules) {
                    walk(rule.cssRules);
                }
                if (rule.selectorText && rule.style && rule.style.getPropertyValue("cursor") !== "") {
                    rules.push({selector: rule.selectorText, cursor: rule.style.getPropertyValue("cursor")});
                }
            }
        };
        walk(style.sheet.cssRules);
        style.remove();
    }

    return rules;
}

/** The screenshot viewer, as site/templates/layout.php writes it. */
function lightbox() {
    const match = read("site/templates/layout.php").match(/<dialog id="lightbox"[\s\S]*?<\/dialog>/);
    expect(match, "layout.php has moved its screenshot viewer").not.toBeNull();

    return match[0];
}

/** The Send to My Tabularr box, as presets/templates/send.php writes it, with its PHP left out. */
function sendBox() {
    return read("presets/templates/send.php").replace(/<\?php[\s\S]*?\?>/g, "").replace(/<\?=[\s\S]*?\?>/g, "x");
}

/** What each control in the markup takes from the rules, where that is anything but the hand. */
function controlsWithoutTheHand(html, rules) {
    document.body.innerHTML = html;
    const wrong = [];
    for (const control of Array.from(document.body.querySelectorAll("button, a[href], select, summary, [role='button']"))) {
        const name = control.getAttribute("aria-label") || control.textContent.trim().slice(0, 30) || control.tagName.toLowerCase();
        const cursors = rules.filter((rule) => control.matches(rule.selector)).map((rule) => rule.cursor);
        if (!cursors.includes("pointer")) {
            wrong.push(`${name}: no rule gives it the hand`);
        }
        for (const cursor of cursors.filter((value) => value !== "pointer")) {
            wrong.push(`${name}: a rule gives it ${cursor}`);
        }
    }
    document.body.innerHTML = "";

    return wrong;
}

describe("the pointer over a website's controls", () => {
    const site = cursorRules(SITE_CSS);
    const presets = cursorRules(SITE_CSS, PRESETS_CSS);

    it("reads the stylesheets' cursor rules", () => {
        expect(site.some((rule) => rule.selector.includes("lightbox-close"))).toBe(true);
        expect(presets.some((rule) => rule.selector.includes("ps-text-btn"))).toBe(true);
    });

    it("shows the hand over the screenshot viewer's close button on both websites", () => {
        expect(controlsWithoutTheHand(lightbox(), site)).toEqual([]);
        expect(controlsWithoutTheHand(lightbox(), presets)).toEqual([]);
    });

    it("shows the hand over every button of the Send to My Tabularr box", () => {
        expect(controlsWithoutTheHand(sendBox(), presets)).toEqual([]);
    });

    it("shows the hand over a button, a menu, and a summary that no rule of their own names", () => {
        const html = '<button type="button" class="made-up">Copy ID</button>'
            + '<select class="made-up"><option>Newest</option></select>'
            + '<details><summary class="made-up">More</summary></details>'
            + '<span class="made-up" role="button" tabindex="0">Close</span>';

        expect(controlsWithoutTheHand(html, site)).toEqual([]);
        expect(controlsWithoutTheHand(html, presets)).toEqual([]);
    });

    it("shows the hand over the preset website's Sort by menu", () => {
        const match = read("presets/templates/gallery.php").match(/<label>Sort by[\s\S]*?<\/select>/);
        expect(match, "gallery.php has moved its Sort by menu").not.toBeNull();
        const html = `<div class="ps-tools">${match[0].replace(/<\?php[\s\S]*?\?>/g, "").replace(/<\?=[\s\S]*?\?>/g, "x")}</label></div>`;

        expect(controlsWithoutTheHand(html, presets)).toEqual([]);
    });
});
