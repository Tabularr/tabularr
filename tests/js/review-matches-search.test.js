/**
 * Tests for review-matches-search.js, which puts the address's text back in Metadata Matches'
 * search field after Back or Forward.
 *
 * Mirrors: web/assets/js/app/review-matches-search.js
 */

import {beforeEach, describe, expect, it} from "vitest";

const {syncSearchField, SEARCH_FIELD_ID} = await import("app/review-matches-search");

/** @returns {HTMLInputElement} */
function field() {
    const input = document.getElementById(SEARCH_FIELD_ID);
    if (!(input instanceof HTMLInputElement)) {
        throw new Error("no search field");
    }
    return input;
}

describe("review-matches-search", () => {
    beforeEach(() => {
        document.body.innerHTML = `<input type="search" id="${SEARCH_FIELD_ID}" name="q" value="">`;
    });

    it("sets the field to the restored address's text", () => {
        field().value = "alien";

        syncSearchField(document, "?view=hidden&q=ali");

        expect(field().value).toBe("ali");
    });

    it("empties the field for an address without a search", () => {
        field().value = "alien";

        syncSearchField(document, "?view=moved");

        expect(field().value).toBe("");
    });

    it("reads a text with spaces and odd characters as the address spells it", () => {
        syncSearchField(document, "?q=100%25%20Wolf%20%26%20co");

        expect(field().value).toBe("100% Wolf & co");
    });

    it("runs on a history restore", () => {
        field().value = "typed last";
        window.history.replaceState(null, "", "/metadata-matches?q=earlier");

        document.dispatchEvent(new Event("htmx:historyRestore"));

        expect(field().value).toBe("earlier");
    });

    it("does nothing on a page without the field", () => {
        document.body.innerHTML = "";

        expect(() => syncSearchField(document, "?q=x")).not.toThrow();
    });
});

describe("Search Match's other names", () => {
    it("fills the field with the name chosen and searches at once", async () => {
        await import("app/actions").then(({installActionDelegation}) => installActionDelegation());
        document.body.innerHTML = `
            <form class="pm-rematch"><input type="search" id="pm-rematch-review-7-themoviedb" name="q" value="old"></form>
            <p class="pm-try">Try searching for: <button type="button" data-action="provider-match.try-name" data-try-field="pm-rematch-review-7-themoviedb">La Chaleur</button></p>`;
        const form = /** @type {HTMLFormElement} */ (document.querySelector("form"));
        /** @type {string[]} */
        const submitted = [];
        form.addEventListener("submit", (event) => {
            event.preventDefault();
            submitted.push(/** @type {HTMLInputElement} */ (form.elements.namedItem("q")).value);
        });

        /** @type {HTMLButtonElement} */ (document.querySelector("button")).click();

        expect(submitted).toEqual(["La Chaleur"]);
    });
});

