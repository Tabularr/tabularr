import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {createComboBox, getComboboxFromElement} from "app/combobox";
import {bindRestingComboboxes, restingComboboxHtml, wokenComboboxValue} from "app/resting-combobox";

/** Mirrors: web/assets/js/app/resting-combobox.js */

const options = [{value: "auto", label: "Auto"}, {value: "bar", label: "Bar"}, {value: "chips", label: "Chips"}];

let container;
let build;
let onChange;

const host = () => container.querySelector("[data-role]");
const input = () => host().querySelector(".combobox-input");
const menu = () => host().querySelector(".combobox-menu");
const press = (key, extra = {}) => {
    const event = new KeyboardEvent("keydown", {key, bubbles: true, cancelable: true, ...extra});
    document.activeElement.dispatchEvent(event);
    return event;
};

/** @param {object} [config] */
function draw(config = {}) {
    const {freeText = false, value = "auto"} = config;
    container.innerHTML = `<div data-role="one">${restingComboboxHtml({options, value, className: "own", ...config})}</div>`;
    build = vi.fn((cell) => createComboBox({container: cell, options, selectedValue: value, allowFreeText: freeText, onChange}));
    bindRestingComboboxes(container, (cell) => build(cell));
    input().focus();
}

beforeEach(() => {
    document.body.innerHTML = '<div id="rows"></div>';
    container = document.getElementById("rows");
    onChange = vi.fn();
});

afterEach(() => {
    document.body.innerHTML = "";
});

describe("a combobox at rest", () => {
    it("reads as the built one does", () => {
        draw({value: "bar"});
        expect(input().value).toBe("Bar");
        expect(input().title).toBe("Bar");
        expect(host().querySelector(".combobox.own .combobox-toggle")).not.toBeNull();
        expect(wokenComboboxValue(host())).toBeUndefined();
    });

    it("takes the direction of its text from the text itself, as the built one does", () => {
        draw({value: "bar"});
        expect(input().getAttribute("dir")).toBe("auto");
    });

    it("shows a free text value no option names, and nothing for a lost one otherwise", () => {
        draw({value: "120px", freeText: true});
        expect(input().value).toBe("120px");
        draw({value: "gone"});
        expect(input().value).toBe("");
    });

    it("is built and opened by a click, once", () => {
        draw();
        input().click();
        expect(menu().hidden).toBe(false);
        expect(document.activeElement).toBe(input());
        expect(wokenComboboxValue(host())).toBe("auto");
        input().click();
        expect(build).toHaveBeenCalledTimes(1);
    });

    it("is built by a click on its chevron", () => {
        draw();
        host().querySelector(".combobox-toggle i").click();
        expect(menu().hidden).toBe(false);
    });

    it("hands its first key on", () => {
        draw();
        expect(press("ArrowDown").defaultPrevented).toBe(true);
        expect(menu().hidden).toBe(false);
        press("ArrowDown");
        press("Enter");
        expect(onChange).toHaveBeenCalledWith("bar");
    });

    it("filters from the first letter typed", () => {
        draw();
        press("c");
        expect(onChange).toHaveBeenCalledWith("chips");
    });

    it("leaves Tab, Escape, a modifier, and a shortcut alone", () => {
        draw();
        ["Tab", "Escape", "Shift", "Home"].forEach((key) => press(key));
        press("s", {ctrlKey: true});
        press("v", {ctrlKey: true});
        expect(build).not.toHaveBeenCalled();
        draw({value: "120px", freeText: true});
        ["Tab", "Escape", "Shift", "Home"].forEach((key) => press(key));
        press("s", {ctrlKey: true});
        expect(build).not.toHaveBeenCalled();
    });

    it("hands a typed character to a field of free text, with its value selected", () => {
        draw({value: "120px", freeText: true});
        const event = press("9");
        expect(event.defaultPrevented).toBe(false);
        expect(document.activeElement).toBe(input());
        expect(input().readOnly).toBe(false);
        expect([input().selectionStart, input().selectionEnd]).toEqual([0, 5]);
    });

    it("takes a paste into a field of free text", () => {
        draw({value: "120px", freeText: true});
        press("v", {ctrlKey: true});
        expect(build).toHaveBeenCalledTimes(1);
        expect(document.activeElement).toBe(input());
    });

    it("stays at rest while it is disabled", () => {
        draw({disabled: true});
        host().querySelector(".combobox").click();
        expect(build).not.toHaveBeenCalled();
        expect(getComboboxFromElement(host())).toBeNull();
    });
});
