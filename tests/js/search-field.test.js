import {describe, expect, it} from "vitest";
import {searchFieldHtml} from "app/search-field";

const ICON = '<i class="fa-solid fa-magnifying-glass search-field-icon" aria-hidden="true"></i>';

describe("search field", () => {
    it("draws the default box with the magnifier before a search input", () => {
        expect(searchFieldHtml({attributes: {placeholder: "Search icons"}}))
            .toBe(`<div class="search-field">${ICON}<input type="search" class="search-field-input" placeholder="Search icons"></div>`);
    });

    it("draws the small fill box and adds a hook to the input's class", () => {
        expect(searchFieldHtml({small: true, fill: true, attributes: {class: "lang-field-filter"}}))
            .toBe(`<div class="search-field search-field--sm search-field--fill">${ICON}<input type="search" class="search-field-input lang-field-filter"></div>`);
    });

    it("writes a bare attribute and the box's own attributes, escaping every value", () => {
        expect(searchFieldHtml({attributes: {autofocus: true, "aria-label": "a \"b\""}, box: {title: "<x>"}}))
            .toBe(`<div class="search-field" title="&lt;x&gt;">${ICON}<input type="search" class="search-field-input" autofocus aria-label="a &quot;b&quot;"></div>`);
    });

    it("matches the markup the server draws for a view's search field", () => {
        const host = document.createElement("div");
        host.innerHTML = searchFieldHtml({small: true});
        const input = host.querySelector(".search-field.search-field--sm > i.search-field-icon + input.search-field-input");
        expect(input).not.toBeNull();
    });
});
