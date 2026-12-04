// @vitest-environment jsdom
import {readFileSync} from "node:fs";
import path from "node:path";
import {describe, expect, it} from "vitest";

/**
 * Every clickable control in a dialog's header shows the hand, over its box and over the icon
 * inside it. The header of a large dialog is a drag surface, and modals.css gives the words in it
 * the text cursor, so the rule that does that must reach no control and nothing inside one, or
 * the pointer turns into the arrow over the close button's X and the Copy task ID button's icon.
 */

const MODALS_CSS = readFileSync(path.join(process.cwd(), "web/assets/css/app/modals.css"), "utf8");

/** The cursor each rule of the stylesheet sets, with its selector, in source order. */
function cursorRules(css) {
    const style = document.createElement("style");
    style.textContent = css;
    document.head.append(style);
    const rules = [];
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

    return rules;
}

/** The Task Monitor's header, as partials/task-monitor-modal.php draws it, in a large dialog. */
function taskMonitorHeader() {
    document.body.innerHTML = `
        <div class="modal-content modal-size--wide">
            <div class="modal-header">
                <div class="modal-header__main">
                    <i class="fa-solid fa-list-check modal-title-icon"></i>
                    <h2 class="modal-title" id="task-monitor-title-text">Library Scan</h2>
                    <span class="task-monitor-job-id">Task #12</span>
                    <button class="btn btn--ghost btn--icon btn--xs btn--quiet task-monitor-job-id-copy" type="button"
                            aria-label="Copy task ID"><i class="fa-regular fa-copy"></i></button>
                    <span class="badge badge--info"><i class="fa-solid fa-flask"></i> Dry run</span>
                </div>
                <div class="modal-header__actions">
                    <button class="btn btn--ghost tm-side-toggle" type="button"><i class="fa-solid fa-table-columns"></i> Run Info</button>
                    <a class="btn btn--ghost btn--icon modal-help" href="/help/task-monitor" aria-label="Help"><i class="fa-regular fa-circle-question"></i></a>
                    <button type="button" class="modal-close" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
                </div>
            </div>
        </div>`;

    return document.querySelector(".modal-header");
}

describe("the cursor in a dialog's header", () => {
    const rules = cursorRules(MODALS_CSS);

    it("reads the stylesheet's cursor rules", () => {
        expect(rules.some((rule) => rule.cursor === "auto")).toBe(true);
    });

    it("leaves every control and everything inside one to the control's own pointer", () => {
        const header = taskMonitorHeader();
        const reached = [];
        for (const control of Array.from(header.querySelectorAll("button, a[href]"))) {
            for (const element of [control, ...Array.from(control.querySelectorAll("*"))]) {
                for (const rule of rules) {
                    if (rule.cursor !== "pointer" && element.matches(rule.selector)) {
                        reached.push(`${control.getAttribute("aria-label") || control.textContent.trim()}: ${element.tagName.toLowerCase()} takes ${rule.cursor}`);
                    }
                }
            }
        }

        expect(reached).toEqual([]);
    });

    it("still gives the title and the other words the text cursor", () => {
        const header = taskMonitorHeader();
        const auto = rules.filter((rule) => rule.cursor === "auto");
        for (const selector of [".modal-title", ".task-monitor-job-id", ".badge"]) {
            const element = header.querySelector(selector);
            expect(auto.some((rule) => element.matches(rule.selector)), selector).toBe(true);
        }
    });
});
