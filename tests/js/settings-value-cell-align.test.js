import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * Text in the right-hand value cell of a Settings row lines up at the cell's right edge, as the
 * controls above and below it do, so a value that wraps, such as FFmpeg's license on About, keeps
 * every line against that edge. A stacked cell, a card too narrow for two tracks, and the text of
 * a field or the status line under it keep their start alignment.
 */
const sheet = postcss.parse(readFileSync(path.resolve("web/assets/css/app/settings-shell.css"), "utf8"));

/** The value of one property in the rules that name this exact selector. */
function declared(selector, property) {
    let value;
    sheet.walkRules((rule) => {
        if (rule.selectors.includes(selector)) {
            rule.walkDecls(property, (decl) => {
                value = decl.value;
            });
        }
    });
    return value;
}

describe("text in a Settings value cell", () => {
    it("lines up at the right edge of the cell", () => {
        expect(declared(".settings-page .settings-row-value", "text-align")).toBe("end");
    });

    it("keeps the start in a stacked cell and in a card too narrow for two tracks", () => {
        expect(declared(".settings-page .settings-row-value--stack", "text-align")).toBe("start");
        expect(declared(".settings-page .settings-stack .settings-row-value", "text-align")).toBe("start");
    });

    it("leaves a field and the status line under it at the start", () => {
        let reset;
        sheet.walkRules((rule) => {
            if (rule.selector.startsWith(".settings-page .settings-row-value :where(")) {
                rule.walkDecls("text-align", (decl) => {
                    reset = {selector: rule.selector, value: decl.value};
                });
            }
        });
        expect(reset?.value).toBe("start");
        for (const field of ["input", "textarea", "select"]) {
            expect(reset?.selector).toContain(field);
        }

        let status;
        postcss.parse(readFileSync(path.resolve("web/assets/css/app/settings.css"), "utf8")).walkRules(".dir-status", (rule) => {
            rule.walkDecls("text-align", (decl) => {
                status = decl.value;
            });
        });
        expect(status).toBe("start");
    });
});
