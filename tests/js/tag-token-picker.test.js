/**
 * The one control every "choose a set of tags" field now uses.
 *
 * The two facts worth pinning are what reaches the server and what does not: a
 * chosen tag emits a hidden input under the declared name, and a LOCKED one.
 * A tag a rule or a mapping owns. Emits nothing at all, because this control
 * edits the manual set and only the manual set. Get that wrong and saving the
 * editor silently claims an automatic assignment as a hand-made one.
 */

import {beforeEach, describe, expect, it, vi} from "vitest";

import {createTagTokenPicker} from "app/tag-token-picker";

const OPTIONS = [
    {id: 7, label: "Anime", color: "style-violet", icon: "fa-dragon"},
    {id: 9, label: "Kids", color: "", icon: ""},
    {id: 11, label: "Retired", color: "", icon: "", archived: true},
];

/** @returns {HTMLElement} */
function host() {
    document.body.replaceChildren();
    const node = document.createElement("div");
    document.body.appendChild(node);

    return node;
}

/** @returns {string[]} the values the form would post */
function postedValues(node) {
    return Array.from(node.querySelectorAll('input[type="hidden"][name]')).map((input) => input.value);
}

function tokenLabels(node) {
    return Array.from(node.querySelectorAll(".token-field-label"))
        .map((label) => label.textContent);
}

/**
 * The token field asks its library at once on the first focus and after a pause while
 * typing, so the assertion waits past that pause. An empty result closes the menu, which
 * is itself one of the answers under test.
 */
async function suggestFor(node, query) {
    const input = node.querySelector(".token-field-text");
    input.value = query;
    input.focus();
    input.dispatchEvent(new Event("input", {bubbles: true}));
    await new Promise((resolve) => {
        setTimeout(resolve, 250);
    });

    const panel = node.querySelector(".token-field-menu");
    if (!panel || panel.hidden) {
        return [];
    }

    return Array.from(panel.querySelectorAll("[role='option'] .menu-item-label"))
        .map((item) => item.textContent);
}

describe("tag token picker", () => {
    beforeEach(() => {
        document.body.replaceChildren();
    });

    it("renders the selected ids as hidden inputs under the declared name", () => {
        const node = host();
        createTagTokenPicker({host: node, name: "tag_ids[]", options: OPTIONS, selected: [7, 9]});

        expect(tokenLabels(node)).toEqual(["Anime", "Kids"]);
        expect(postedValues(node)).toEqual(["7", "9"]);
        expect(node.querySelector('input[type="hidden"][name]').name).toBe("tag_ids[]");
    });

    it("carries the tag's own color and icon onto the token", () => {
        const node = host();
        createTagTokenPicker({host: node, name: "tag_ids[]", options: OPTIONS, selected: [7]});

        const token = node.querySelector(".token-field-token");
        expect(token.classList.contains("title-tag-chip")).toBe(true);
        expect(token.style.getPropertyValue("--title-tag-color")).not.toBe("");
        expect(token.querySelector("i.fa-dragon")).not.toBeNull();
    });

    it("suggests only unpicked live tags, filtered by what was typed", async () => {
        const node = host();
        createTagTokenPicker({host: node, name: "tag_ids[]", options: OPTIONS, selected: [7]});

        expect(await suggestFor(node, "")).toEqual(["Kids"]);
        expect(await suggestFor(node, "ki")).toEqual(["Kids"]);
        expect(await suggestFor(node, "anim")).toEqual([]);
    });

    it("offers archived tags only when asked", async () => {
        const node = host();
        createTagTokenPicker({
            host: node,
            name: "export_tag_ids[]",
            options: OPTIONS,
            selected: [],
            includeArchived: true,
        });

        expect(await suggestFor(node, "")).toEqual(["Anime", "Kids", "Retired"]);
    });

    it("adds a suggestion on click and removes a token on its ×", async () => {
        const node = host();
        const onChange = vi.fn();
        const picker = createTagTokenPicker({
            host: node,
            name: "tag_ids[]",
            options: OPTIONS,
            selected: [],
            onChange,
        });

        await suggestFor(node, "");
        node.querySelector('.token-field-menu [role="option"][data-value="7"]')
            .dispatchEvent(new MouseEvent("mousedown", {bubbles: true, cancelable: true}));

        expect(picker.getSelected()).toEqual([7]);
        expect(postedValues(node)).toEqual(["7"]);
        expect(onChange).toHaveBeenCalledTimes(1);

        node.querySelector(".token-field-remove").click();

        expect(picker.getSelected()).toEqual([]);
        expect(postedValues(node)).toEqual([]);
    });

    it("removes the last token when Backspace is pressed on an empty input", () => {
        const node = host();
        const picker = createTagTokenPicker({
            host: node,
            name: "tag_ids[]",
            options: OPTIONS,
            selected: [7, 9],
        });

        const input = node.querySelector(".token-field-text");
        input.dispatchEvent(new KeyboardEvent("keydown", {key: "Backspace", bubbles: true}));

        expect(picker.getSelected()).toEqual([7]);
    });

    /**
     * A locked token is a rule's or a mapping's assignment shown in place. It must
     * post nothing, saving the editor would otherwise adopt it as manual, and its
     * × runs the action that actually stops it, not a deselect that does nothing.
     */
    it("shows a locked tag as a dashed token that posts nothing and routes its × away", () => {
        const node = host();
        const onRemove = vi.fn();
        const picker = createTagTokenPicker({
            host: node,
            name: "tag_ids[]",
            options: OPTIONS,
            selected: [9],
            locked: [{id: 7, reason: "Rule: Anime titles", onRemove}],
        });

        const [lockedToken] = Array.from(node.querySelectorAll(".token-field-token"));
        expect(lockedToken.classList.contains("is-automatic")).toBe(true);
        expect(lockedToken.dataset.tooltip).toBe("Rule: Anime titles");
        expect(postedValues(node)).toEqual(["9"]);

        lockedToken.querySelector(".token-field-remove").click();

        expect(onRemove).toHaveBeenCalledTimes(1);
        expect(picker.getSelected()).toEqual([9]);
    });

    it("gives a tag's tooltip and its × the words of a reason, without the marks of the names it carries", () => {
        const node = host();
        const sections = document.createElement("div");
        node.after(sections);
        createTagTokenPicker({
            host: node,
            name: "tag_ids[]",
            options: [{...OPTIONS[0], tooltip: "Added by the \u2061Auto Tagging\u2062 rule “Anime”"}, OPTIONS[1]],
            selected: [7],
            sections: {host: sections},
            locked: [{id: 9, reason: "Added by an \u2061Auto Tagging\u2062 rule.", onRemove: () => {}}],
        });
        const tooltips = [...document.querySelectorAll(".token-field-token")].map((token) => token.dataset.tooltip);
        expect(tooltips.sort()).toEqual(["Added by an Auto Tagging rule.", "Added by the Auto Tagging rule “Anime”"]);
        expect([...document.querySelectorAll(".token-field-remove")].map((button) => button.getAttribute("aria-label")))
            .toContain("Added by an Auto Tagging rule.");
    });

    it("draws each suggestion as the tag's chip, with its color and icon", async () => {
        const node = host();
        createTagTokenPicker({host: node, name: "tag_ids[]", options: OPTIONS, selected: []});

        expect(await suggestFor(node, "")).toEqual(["Anime", "Kids"]);

        const [anime, kids] = Array.from(node.querySelectorAll("[role='option'] .menu-item-label > .title-tag-chip"));
        expect(anime.style.getPropertyValue("--title-tag-color")).toBe("var(--style-violet)");
        expect(anime.style.getPropertyValue("--title-tag-fill")).toBe("var(--title-tag-violet-fill)");
        expect(anime.querySelector("i")?.className).toBe("fa-solid fa-dragon");
        expect(kids.getAttribute("style")).toBeNull();
        expect(kids.querySelector("i, .title-tag-chip-dot")).toBeNull();
    });

    it("draws a locked tag with no wand", () => {
        const node = host();
        createTagTokenPicker({host: node, name: "tag_ids[]", options: OPTIONS, selected: [], locked: [{id: 7, reason: "Rule: Anime titles"}]});

        expect(node.querySelector(".title-tag-chip-auto")).toBeNull();
    });

    it("gives a locked tag with no action no × at all", () => {
        const node = host();
        createTagTokenPicker({
            host: node,
            name: "tag_ids[]",
            options: OPTIONS,
            selected: [],
            locked: [{id: 7, reason: "Sonarr: anime"}],
        });

        expect(node.querySelector(".token-field-remove")).toBeNull();
    });

    it("never suggests a tag that is already locked", async () => {
        const node = host();
        createTagTokenPicker({
            host: node,
            name: "tag_ids[]",
            options: OPTIONS,
            selected: [],
            locked: [{id: 7, reason: "Sonarr: anime"}],
        });

        expect(await suggestFor(node, "")).toEqual(["Kids"]);
    });

    /**
     * Called after a tag is created in the modal on top of this one. The toolkit
     * caches an empty-query suggestion list for the life of the page, so a picker
     * that did not re-key its cache would keep offering the catalog it was born with.
     */
    it("offers a freshly added tag after setOptions, with it pre-selected", async () => {
        const node = host();
        const picker = createTagTokenPicker({host: node, name: "tag_ids[]", options: OPTIONS, selected: []});
        await suggestFor(node, "");

        picker.setOptions(OPTIONS.concat([{id: 21, label: "Docs", color: "", icon: ""}]), [21]);

        expect(picker.getSelected()).toEqual([21]);
        expect(postedValues(node)).toEqual(["21"]);
        expect(await suggestFor(node, "")).toEqual(["Anime", "Kids"]);
    });

    it("adds a typed name only once the menu offers it", async () => {
        const node = host();
        const picker = createTagTokenPicker({host: node, name: "tag_ids[]", options: OPTIONS, selected: []});
        const input = node.querySelector(".token-field-text");

        await suggestFor(node, "nothing like it");
        input.dispatchEvent(new KeyboardEvent("keydown", {key: "Enter", bubbles: true, cancelable: true}));
        expect(picker.getSelected()).toEqual([]);

        await suggestFor(node, "kid");
        input.dispatchEvent(new KeyboardEvent("keydown", {key: "Enter", bubbles: true, cancelable: true}));
        expect(picker.getSelected()).toEqual([9]);
        expect(postedValues(node)).toEqual(["9"]);
    });

    it("puts the search on its own line under the tokens when asked, with its placeholder kept", () => {
        const node = host();
        createTagTokenPicker({
            host: node,
            name: "tag_ids[]",
            options: OPTIONS,
            selected: [7],
            separateSearch: true,
            showPlaceholderWithTags: true,
            placeholder: "Search tags to add…",
        });

        expect(node.querySelector(".token-field")?.classList.contains("token-field--stacked")).toBe(true);
        expect(node.querySelector(".token-field-text")?.placeholder).toBe("Search tags to add…");
    });

    it("empties the host on destroy", () => {
        const node = host();
        const picker = createTagTokenPicker({host: node, name: "tag_ids[]", options: OPTIONS, selected: [7]});

        picker.destroy();

        expect(node.children.length).toBe(0);
        expect(node.classList.contains("ttag-token-picker")).toBe(false);
    });
});
