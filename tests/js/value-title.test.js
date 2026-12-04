/**
 * The one way a script sets a native `title`, for a value a reader sees clipped.
 *
 * The `tabularr/no-native-title` lint rule refuses every other spelling, and tests/js/setup.js
 * fails a test whose document ends with a `title` that carries no mark, so these cases are
 * what the rest of the suite leans on.
 */

import {
    VALUE_TITLE_MARK,
    setValueTitle,
    setValueTitleWhenClipped,
    valueTitleHtml,
} from "app/value-title";

describe("setValueTitle", () => {
    it("sets the title and marks the element as one that shows a value", () => {
        const cell = document.createElement("span");
        setValueTitle(cell, "A Very Long Episode Name.mkv");

        expect(cell.getAttribute("title")).toBe("A Very Long Episode Name.mkv");
        expect(cell.hasAttribute(VALUE_TITLE_MARK)).toBe(true);
    });

    it("removes both the title and the mark for an empty value", () => {
        const cell = document.createElement("span");
        setValueTitle(cell, "name.mkv");
        setValueTitle(cell, "");

        expect(cell.hasAttribute("title")).toBe(false);
        expect(cell.hasAttribute(VALUE_TITLE_MARK)).toBe(false);
    });

    it("treats null and undefined as no value", () => {
        const cell = document.createElement("span");
        setValueTitle(cell, null);
        setValueTitle(cell, undefined);

        expect(cell.hasAttribute("title")).toBe(false);
    });
});

describe("setValueTitleWhenClipped", () => {
    /**
     * jsdom lays nothing out, so the widths a clipped element reports are set by hand.
     *
     * @param {number} scrollWidth
     * @param {number} clientWidth
     */
    function sized(scrollWidth, clientWidth) {
        const cell = document.createElement("span");
        cell.textContent = "Season 01/Episode 01 - The Beginning.mkv";
        Object.defineProperty(cell, "scrollWidth", {value: scrollWidth});
        Object.defineProperty(cell, "clientWidth", {value: clientWidth});

        return cell;
    }

    it("shows the text as the title when the element clips it", () => {
        const cell = sized(400, 120);
        setValueTitleWhenClipped(cell);

        expect(cell.getAttribute("title")).toBe("Season 01/Episode 01 - The Beginning.mkv");
        expect(cell.hasAttribute(VALUE_TITLE_MARK)).toBe(true);
    });

    it("takes an explicit value in place of the element's text", () => {
        const cell = sized(400, 120);
        setValueTitleWhenClipped(cell, "/media/tv/Show/Season 01/Episode 01.mkv");

        expect(cell.getAttribute("title")).toBe("/media/tv/Show/Season 01/Episode 01.mkv");
    });

    it("clears an earlier title once the whole value fits", () => {
        const cell = sized(100, 120);
        cell.setAttribute("title", "stale");
        cell.setAttribute(VALUE_TITLE_MARK, "");
        setValueTitleWhenClipped(cell);

        expect(cell.hasAttribute("title")).toBe(false);
        expect(cell.hasAttribute(VALUE_TITLE_MARK)).toBe(false);
    });
});

describe("valueTitleHtml", () => {
    it("writes the escaped title and the mark for markup", () => {
        expect(valueTitleHtml('Tom & "Jerry" <1>.mkv'))
            .toBe(' title="Tom &amp; &quot;Jerry&quot; &lt;1&gt;.mkv" data-title-value');
    });

    it("writes nothing for an empty value", () => {
        expect(valueTitleHtml("")).toBe("");
    });

    it("writes markup that parses into a marked element", () => {
        const host = document.createElement("div");
        host.innerHTML = `<span${valueTitleHtml("x.mkv")}>x.mkv</span>`;
        const span = /** @type {HTMLElement} */ (host.firstElementChild);

        expect(span.title).toBe("x.mkv");
        expect(span.hasAttribute(VALUE_TITLE_MARK)).toBe(true);
    });
});
