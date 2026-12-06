import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {closeStyleDisplayPicker, openStyleDisplayPicker} from "app/style-display-picker";
import {BAR_FORMS} from "app/style-display";

/** Mirrors: web/assets/js/app/style-display-picker.js */

let onChange;
let onClose;

const picker = () => document.querySelector(".style-display");
const press = (selector) => picker().querySelector(selector).click();
const last = () => onChange.mock.calls.at(-1)[0];
const field = (end) => picker().querySelector(`[data-display-end="${end}"]`);

/** @param {*} display @param {*} number @param {string[]} columns */
function open(display = null, number = {unit: "decimal", range: ["0", "10"]}, columns = ["title.rating_imdb"]) {
    openStyleDisplayPicker({anchor: document.getElementById("anchor"), display, columns, number, onChange, onClose});
}

beforeEach(() => {
    document.body.innerHTML = '<button id="anchor"></button><input type="hidden" name="library_ids" id="filter-library-ids" value="3">';
    onChange = vi.fn();
    onClose = vi.fn();
});

afterEach(() => {
    closeStyleDisplayPicker();
    vi.unstubAllGlobals();
});

describe("the Show As popover", () => {
    it("names its shapes Show As, as the button that opens it does", () => {
        open();
        expect(picker().getAttribute("aria-label")).toBe("Show As");
        expect(picker().querySelector('[role="group"]').getAttribute("aria-label")).toBe("Show As");
    });

    it("shows the plain value with no range until something needs one", () => {
        open();
        expect(picker().querySelector('[aria-pressed="true"]').dataset.displayAs).toBe("value");
        expect(field("from")).toBeNull();
    });

    it("fills a known range in, and starts stars in gold without their number", () => {
        open();
        press('[data-display-as="stars"]');
        expect(last()).toEqual({as: "stars", number: false, from: "0", to: "10", color: "accent2-icon"});
        expect(picker().querySelector(".style-display-hint").textContent).toBe("This column runs from 0 to 10.");
        expect(picker().querySelector("[data-display-number]").checked).toBe(false);
    });

    it("leaves the range of any other column blank, and offers Suggest", () => {
        open(null, {unit: "bytes", range: null}, ["file.file_size"]);
        press('[data-display-as="bar"]');
        expect(last()).toEqual({as: "bar", form: "beside", number: true, from: "", to: "", color: "style-teal"});
        expect(picker().querySelector("[data-display-suggest]").disabled).toBe(false);
    });

    it("offers no Suggest for columns that share no unit", () => {
        open({as: "bar", from: "0", to: "1", color: "style-teal"}, {unit: "", range: null}, ["a.b", "c.d"]);
        expect(picker().querySelector("[data-display-suggest]").disabled).toBe(true);
    });

    it("keeps a typed range through a change of shape and back from the plain value", () => {
        open();
        press('[data-display-as="bar"]');
        field("from").value = "9";
        field("from").dispatchEvent(new Event("input", {bubbles: true}));
        press('[data-display-as="value"]');
        expect(last()).toBeNull();
        press('[data-display-as="meter"]');
        expect(last()).toMatchObject({as: "meter", from: "9", to: "10", color: "style-green"});
    });

    it("edits a scale of two or three colors, which a change of shape keeps", () => {
        open({as: "bar", from: "0", to: "10", color: "style-teal"});
        press('[data-display-color="scale"]');
        expect(last().scale).toEqual(["style-red", "warning-icon", "style-green"]);
        press("[data-display-remove]");
        expect(last().scale).toEqual(["style-red", "style-green"]);
        press('[data-display-stop="0"]');
        press('.color-swatch[data-color="style-blue"]');
        expect(last().scale).toEqual(["style-blue", "style-green"]);
        press("[data-display-add]");
        expect(last().scale).toEqual(["style-blue", "warning-icon", "style-green"]);
        press('[data-display-as="value"]');
        expect(last()).toMatchObject({as: "value", on: "text", scale: ["style-blue", "warning-icon", "style-green"]});
        press('[data-display-on="pill"]');
        expect(last().on).toBe("pill");
        press('[data-display-color="one"]');
        expect(last()).toBeNull();
    });

    it("names a scale's theme color as a person reads it, and takes that name back", () => {
        open({as: "meter", from: "0", to: "10", scale: ["style-red", "warning-icon", "style-green"]});
        const stop = picker().querySelector('[data-display-stop="1"]');
        expect(stop.dataset.tooltip).toBe("amber (deeper)");
        expect(stop.getAttribute("aria-label")).toMatch(/: amber \(deeper\)$/);
        stop.click();
        const hex = picker().querySelector(".color-hex-input");
        expect(hex.value).toBe("amber (deeper)");
        hex.value = "gold (deeper)";
        hex.dispatchEvent(new Event("input", {bubbles: true}));
        expect(last().scale).toEqual(["style-red", "accent2-icon", "style-green"]);
        hex.value = "warning-icon";
        hex.dispatchEvent(new Event("input", {bubbles: true}));
        expect(last().scale).toEqual(["style-red", "warning-icon", "style-green"]);
    });

    it("takes a typed color for the one color of a shape", () => {
        open({as: "bar", from: "0", to: "10", color: "style-teal"});
        press('[data-display-stop="0"]');
        const hex = picker().querySelector(".color-hex-input");
        hex.value = "#123456";
        hex.dispatchEvent(new Event("input", {bubbles: true}));
        expect(last().color).toBe("#123456");
    });

    it("puts a bar behind its number and hides the number", () => {
        open({as: "bar", from: "0", to: "10", color: "style-teal"});
        press('[data-display-form="behind"]');
        const box = picker().querySelector("[data-display-number]");
        box.checked = false;
        box.dispatchEvent(new Event("change", {bubbles: true}));
        expect(last()).toMatchObject({form: "behind", number: false});
    });

    it("offers every form of a bar by its name, and says what the chosen one draws", () => {
        open({as: "bar", from: "0", to: "10", color: "style-teal"});
        const names = [...picker().querySelectorAll("[data-display-form]")].map((button) => button.textContent);
        expect(names).toEqual(BAR_FORMS.map((form) => form.label));
        expect(names).toEqual(["Before Number", "Behind Number", "Tint Behind Number", "Under Number", "Wide Under Number", "Above Number"]);
        for (const form of BAR_FORMS) {
            press(`[data-display-form="${form.value}"]`);
            expect(last()).toMatchObject({form: form.value});
            expect(picker().querySelector(`[data-display-form="${form.value}"]`).getAttribute("aria-pressed")).toBe("true");
            expect(picker().querySelector(".style-display-form-note").textContent).toBe(form.description);
        }
    });

    it("asks for the range of the table's library once, and fills both ends in", async () => {
        const fetchMock = vi.fn().mockResolvedValue(new Response(
            JSON.stringify({ok: true, data: {from: "3.2MB", to: "1.5GB", files: 137863}}),
            {status: 200, headers: {"Content-Type": "application/json"}},
        ));
        vi.stubGlobal("fetch", fetchMock);
        open({as: "bar", from: "", to: "", color: "style-teal"}, {unit: "bytes", range: null}, ["file.file_size"]);
        press("[data-display-suggest]");
        await vi.waitFor(() => expect(last()).toMatchObject({from: "3.2MB", to: "1.5GB"}));
        expect(fetchMock).toHaveBeenCalledTimes(1);
        const url = new URL(String(fetchMock.mock.calls[0][0]), "http://localhost");
        expect(url.pathname).toBe("/ui/media/style-range");
        expect(url.searchParams.get("columns")).toBe("file.file_size");
        expect(field("to").value).toBe("1.5GB");
        expect(picker().querySelector(".style-display-hint").textContent).toBe("The middle 90% of 137,863 values.");
    });

    it("says why there is nothing to suggest", async () => {
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue(new Response(
            JSON.stringify({ok: false, error: {code: "no_range", message: "No file in this library has a value here.", meta: {}}}),
            {status: 422, headers: {"Content-Type": "application/json"}},
        )));
        open({as: "bar", from: "", to: "", color: "style-teal"}, {unit: "bytes", range: null}, ["file.file_size"]);
        press("[data-display-suggest]");
        await vi.waitFor(() => expect(picker().querySelector(".style-display-hint").textContent).toBe("No file in this library has a value here."));
        expect(onChange).not.toHaveBeenCalled();
    });

    it("drops an answer asked for before an end was typed", async () => {
        let answer;
        vi.stubGlobal("fetch", vi.fn().mockReturnValue(new Promise((resolve) => {
            answer = resolve;
        })));
        open({as: "bar", from: "", to: "", color: "style-teal"}, {unit: "bytes", range: null}, ["file.file_size"]);
        press("[data-display-suggest]");
        field("to").value = "50GB";
        field("to").dispatchEvent(new Event("input", {bubbles: true}));
        answer(new Response(JSON.stringify({ok: true, data: {from: "0", to: "1.5GB", files: 5}}), {status: 200, headers: {"Content-Type": "application/json"}}));
        await vi.waitFor(() => expect(picker().querySelector("[data-display-suggest]").getAttribute("aria-disabled")).toBe("false"));
        expect(last()).toMatchObject({from: "", to: "50GB"});
        expect(field("to").value).toBe("50GB");
    });

    it("marks an end the column cannot read as it is typed", () => {
        open({as: "bar", from: "0", to: "20GB", color: "style-teal"}, {unit: "bytes", range: null}, ["file.file_size"]);
        expect(field("to").getAttribute("aria-invalid")).toBe("false");
        field("to").value = "big";
        field("to").dispatchEvent(new Event("input", {bubbles: true}));
        expect(field("to").getAttribute("aria-invalid")).toBe("true");
        expect(picker().querySelector(".style-display-hint").textContent).toBe("This column can't read that value.");
    });

    it("keeps the focus on the control that replaces a pressed one", () => {
        open({as: "bar", from: "0", to: "10", scale: ["style-red", "style-amber", "style-green"]});
        press("[data-display-remove]");
        expect(document.activeElement.dataset.displayAdd).toBe("");
        press("[data-display-add]");
        expect(document.activeElement.dataset.displayRemove).toBe("");
    });

    it("closes on Escape and hands focus back", () => {
        open();
        document.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        expect(picker()).toBeNull();
        expect(onClose).toHaveBeenCalledWith(true);
    });
});
