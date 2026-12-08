import {readFileSync} from "node:fs";
import path from "node:path";
import postcss from "postcss";
import {describe, expect, it} from "vitest";

/**
 * A file's name in a task monitor row is one line in two parts: the head, which holds the show,
 * the episode number, and the quality tags, and the tail, which holds the episode title or the
 * part a rename changed. A tail can be wider than the row, as a rename that changed a character
 * early in the name is at 1024 pixels, so each part takes its own width while it fits, and each
 * shares the row with the other and ends in an ellipsis when it does not. The tail that could not
 * shrink pushed the head out of the row and ran under the Files button.
 *
 * Mirrors: web/assets/css/app/task-monitor.css
 */
const sheet = postcss.parse(readFileSync(path.resolve("web/assets/css/app/task-monitor.css"), "utf8"));

/** The value the last rule of exactly this selector declares for a property, or null. */
function declared(selector, prop) {
    let value = null;
    sheet.walkRules((rule) => {
        if (rule.selectors.includes(selector)) {
            rule.walkDecls(prop, (decl) => {
                value = decl.value;
            });
        }
    });
    return value;
}

describe("the name of a task monitor row", () => {
    it("gives each part its own width while it fits and shares the row when it does not", () => {
        expect(declared(".tmr-name", "display")).toBe("grid");
        expect(declared(".tmr-name", "grid-template-columns")).toBe("minmax(0, max-content) minmax(0, max-content)");
    });

    it.each([".tmr-name-head", ".tmr-name-tail"])("cuts %s with an ellipsis inside its own width", (part) => {
        expect(declared(part, "min-width")).toBe("0");
        expect(declared(part, "overflow")).toBe("hidden");
        expect(declared(part, "text-overflow")).toBe("ellipsis");
        expect(declared(part, "white-space")).toBe("pre");
    });

    it("never keeps the tail from shrinking", () => {
        expect(declared(".tmr-name-tail", "flex-shrink")).toBeNull();
    });

    it("shows a name the result is about whole, wrapping", () => {
        expect(declared(".tmr-name--whole", "display")).toBe("block");
    });
});
