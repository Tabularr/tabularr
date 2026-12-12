// @vitest-environment jsdom
import {readFileSync} from "node:fs";
import path from "node:path";
import {afterEach, describe, expect, it} from "vitest";

/**
 * How the Files on Disk panel of an Episode Matching card lays out its first lines, read from
 * provider-match.css.
 *
 * Its badge, such as Not possible, stands on the panel's first line at the right of its name, as
 * the badge of every other panel does, and its Rename Files to Episode Order button stands on a
 * line of its own under them, because the badge and the button together are wider than a panel and
 * wrapped the whole state under the name. Every other panel keeps its state beside its name.
 */

const CSS = readFileSync(path.join(process.cwd(), "web/assets/css/app/provider-match.css"), "utf8");

afterEach(() => {
    document.head.innerHTML = "";
    document.body.innerHTML = "";
});

/**
 * The computed layout of a panel's head, its state, and the state's button.
 *
 * @param {string} reach The panel's place, such as files.
 * @returns {{head: CSSStyleDeclaration, state: CSSStyleDeclaration, button: CSSStyleDeclaration}}
 */
function layout(reach) {
    const style = document.createElement("style");
    style.textContent = CSS;
    document.head.append(style);
    document.body.innerHTML = `
        <ul class="pm-reach"><li class="pm-reach__panel is-not-possible" data-reach="${reach}">
            <div class="pm-reach__head">
                <p class="pm-reach__place"><span class="pm-reach__name">Files on Disk</span></p>
                <div class="pm-reach__state"><span class="badge">Not possible</span><button type="button" class="btn btn--sm" aria-disabled="true">Rename Files to Episode Order…</button></div>
            </div>
        </li></ul>`;
    const head = document.querySelector(".pm-reach__head");
    const state = document.querySelector(".pm-reach__state");
    const button = document.querySelector(".pm-reach__state > button");
    if (!(head instanceof HTMLElement) || !(state instanceof HTMLElement) || !(button instanceof HTMLElement)) {
        throw new Error("The fixture did not render.");
    }

    return {head: getComputedStyle(head), state: getComputedStyle(state), button: getComputedStyle(button)};
}

describe("The Files on Disk panel of an Episode Matching card", () => {
    it("keeps its badge beside its name and puts its button on a line of its own", () => {
        const {head, state, button} = layout("files");

        expect(head.display).toBe("grid");
        expect(state.display).toBe("contents");
        expect(button.gridColumn).toBe("1 / -1");
    });

    it("leaves every other panel's state beside its name", () => {
        const {head, state} = layout("plexmatch");

        expect(head.display).toBe("flex");
        expect(state.display).toBe("flex");
    });
});
