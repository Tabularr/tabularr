import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {installActionDelegation} from "app/actions";
import {openOptionLines} from "app/option-lines";

/**
 * The fold of an option list. The markup is what `App\Web\Presenters\OptionLines` writes for
 * four options: two lines shown, two hidden, and the button that opens them.
 */
describe("option lines", () => {
    beforeEach(() => {
        installActionDelegation();
        document.body.innerHTML = `
            <span class="settings-row-desc"><span class="option-lines"><span class="option-lines__list" role="list">
                <span class="option-lines__line" role="listitem"><span class="option-name">Last Used</span> <span class="option-lines__effect">remembers.</span></span>
                <span class="option-lines__line" role="listitem"><span class="option-name">Flat</span> <span class="option-lines__effect">one list.</span></span>
                <span class="option-lines__line" role="listitem" hidden><span class="option-name">Folder</span> <span class="option-lines__effect">groups.</span></span>
                <span class="option-lines__line" role="listitem" hidden><span class="option-name">Tree</span> <span class="option-lines__effect">hierarchy.</span></span>
            </span><button type="button" class="btn btn--link option-lines__more" data-action="option-lines.open" aria-label="Show 2 more options">2 More</button></span></span>`;
    });

    afterEach(() => {
        document.body.innerHTML = "";
    });

    const hidden = () => document.querySelectorAll(".option-lines__line[hidden]");
    const more = () => document.querySelector(".option-lines__more");

    it("opens every folded line on a click and removes the button", () => {
        more().click();

        expect(hidden()).toHaveLength(0);
        expect(more()).toBeNull();
    });

    it("moves focus to the first name the click showed", () => {
        more().click();

        expect(document.activeElement?.textContent).toBe("Folder");
    });

    it("opens the lists inside an element without moving focus", () => {
        openOptionLines(document.querySelector(".settings-row-desc"));

        expect(hidden()).toHaveLength(0);
        expect(document.activeElement).toBe(document.body);
    });

    it("leaves the lines folded when the pointer only rests on the button", () => {
        more().dispatchEvent(new MouseEvent("mouseover", {bubbles: true}));

        expect(hidden()).toHaveLength(2);
    });
});
