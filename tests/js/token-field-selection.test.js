/** Token selection copies values through the browser's clipboard events. */
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {createTokenField, getTokenField, initTokenFieldsAuto} from "app/token-field";
import {createTagTokenPicker} from "app/tag-token-picker";
import {pushLayer} from "app/escape-layers";
import {prefetchValueCatalogs} from "app/value-catalogs";
import {mount, press, resetTokenFieldFixture, stubCatalogFetch, type} from "./support/token-field-fixture.js";

beforeEach(stubCatalogFetch);
afterEach(() => {
    document.getSelection()?.removeAllRanges();
    resetTokenFieldFixture();
});

/** @param {HTMLElement} target @param {string} action @param {string} [value] */
function clipboard(target, action, value = "") {
    const setData = vi.fn();
    const event = new Event(action, {bubbles: true, cancelable: true});
    Object.assign(event, {clipboardData: {getData: () => value, setData}});
    target.dispatchEvent(event);
    return {event, setData};
}

/** @param {HTMLElement} host */
const selected = (host) => [...host.querySelectorAll(".token-field-token.is-selected")].map((chip) => chip.getAttribute("data-value"));

/** @param {HTMLElement} host @param {number} [index] */
const token = (host, index = 0) => /** @type {HTMLElement} */ (host.querySelectorAll(".token-field-token")[index]);

describe("token selection and clipboard", () => {
    it("keeps a native range available when the browser menu opens", () => {
        const {host, text} = mount({values: ["nf", "amzn"]});
        text.focus();
        press(text, "a", {ctrlKey: true});
        expect(document.getSelection()?.isCollapsed).toBe(false);
        text.dispatchEvent(new MouseEvent("mousedown", {bubbles: true, button: 2}));
        expect(selected(host)).toEqual(["nf", "amzn"]);
        expect(clipboard(text, "copy").setData).toHaveBeenCalledWith("text/plain", "nf, amzn");
        press(text, "Escape");
        expect(document.getSelection()?.isCollapsed).toBe(true);
    });
    it("keeps selection when a catalog response redraws the tokens", async () => {
        const {host, text} = mount({values: ["en", "de"], catalog: "language"});
        text.focus();
        press(text, "a", {ctrlKey: true});
        await prefetchValueCatalogs(["language"]);
        expect(selected(host)).toEqual(["en", "de"]);
        expect(clipboard(text, "cut").setData).toHaveBeenCalledWith("text/plain", "en, de");
        expect(host.querySelectorAll(".token-field-token")).toHaveLength(0);
    });
    it("copies a task option's selected values as a comma list", () => {
        document.body.innerHTML = `<div id="task-option" data-token-field='{"values":["nf","amzn"],"surface":"task-options"}'></div>`;
        initTokenFieldsAuto();
        const text = /** @type {HTMLInputElement} */ (document.querySelector(".token-field-text"));
        text.focus();
        press(text, "a", {ctrlKey: true});
        const copied = clipboard(text, "copy");
        expect(copied.event.defaultPrevented).toBe(true);
        expect(copied.setData).toHaveBeenCalledWith("text/plain", "nf, amzn");
        expect(getTokenField("task-option")?.getValues()).toEqual(["nf", "amzn"]);
    });

    it("cuts all selected values with one change notification", () => {
        const onChange = vi.fn();
        const {host, field, text, hidden} = mount({values: ["nf", "amzn"], onChange});
        const changed = vi.fn();
        hidden.addEventListener("change", changed);
        text.focus();
        press(text, "a", {metaKey: true});
        expect(clipboard(text, "cut").setData).toHaveBeenCalledWith("text/plain", "nf, amzn");
        expect(field.getValues()).toEqual([]);
        expect(onChange).toHaveBeenCalledExactlyOnceWith([]);
        expect(changed).toHaveBeenCalledTimes(1);
        expect(selected(host)).toEqual([]);
    });

    it("leaves the second select all and typed text to the input", () => {
        const {host, text} = mount({values: ["a", "b"]});
        text.focus();
        expect(press(text, "a", {ctrlKey: true}).defaultPrevented).toBe(true);
        expect(selected(host)).toEqual(["a", "b"]);
        expect(press(text, "a", {ctrlKey: true}).defaultPrevented).toBe(false);
        expect(selected(host)).toEqual([]);
        type(text, "typed");
        expect(press(text, "a", {metaKey: true}).defaultPrevented).toBe(false);
        expect(selected(host)).toEqual([]);
    });

    it("extends and shrinks a range from the input in field order", () => {
        const {host, text} = mount({values: ["a", "b", "c"]});
        text.focus();
        press(text, "ArrowLeft", {shiftKey: true});
        expect(selected(host)).toEqual(["c"]);
        press(text, "ArrowLeft", {shiftKey: true});
        expect(selected(host)).toEqual(["b", "c"]);
        expect(clipboard(text, "copy").setData).toHaveBeenCalledWith("text/plain", "b, c");
        press(text, "ArrowRight", {shiftKey: true});
        expect(selected(host)).toEqual(["c"]);
        press(text, "ArrowRight", {shiftKey: true});
        expect(selected(host)).toEqual([]);
        expect(document.getSelection()?.isCollapsed).toBe(true);
        expect(clipboard(text, "copy").setData).not.toHaveBeenCalled();
    });

    it("extends into tokens only after the caret reaches the start of typed text", () => {
        const {host, text} = mount({values: ["a", "b"]});
        text.focus();
        type(text, "typed");
        text.setSelectionRange(5, 5);
        expect(press(text, "ArrowLeft", {shiftKey: true}).defaultPrevented).toBe(false);
        text.setSelectionRange(0, 0);
        expect(press(text, "ArrowLeft", {shiftKey: true}).defaultPrevented).toBe(true);
        expect(selected(host)).toEqual(["b"]);
        expect(text.value).toBe("typed");
    });

    it.each(["ArrowLeft", "ArrowRight"])("extends a range from a focused token with %s", (key) => {
        const {host} = mount({values: ["a", "b", "c"]});
        const middle = token(host, 1);
        middle.focus();
        press(middle, key, {shiftKey: true});
        press(middle, key, {shiftKey: true});
        expect(selected(host)).toEqual(key === "ArrowLeft" ? ["a", "b"] : ["b", "c"]);
    });

    it.each(["Backspace", "Delete"])("removes the selected range with %s once", (key) => {
        const onChange = vi.fn();
        const {host, text, field} = mount({values: ["a", "b", "c"], onChange});
        text.focus();
        press(text, "ArrowLeft", {shiftKey: true});
        press(text, "ArrowLeft", {shiftKey: true});
        press(text, key);
        expect(field.getValues()).toEqual(["a"]);
        expect(selected(host)).toEqual([]);
        expect(onChange).toHaveBeenCalledExactlyOnceWith(["a"]);
    });

    it("clears selection on typing and on leaving the field", () => {
        const {host, text} = mount({values: ["a", "b"]});
        text.focus();
        press(text, "a", {ctrlKey: true});
        expect(selected(host)).toHaveLength(2);
        type(text, "x");
        expect(selected(host)).toEqual([]);
        text.value = "";
        press(text, "a", {ctrlKey: true});
        expect(selected(host)).toHaveLength(2);
        /** @type {HTMLElement} */ (document.getElementById("outside")).focus();
        expect(selected(host)).toEqual([]);
    });

    it("clears selection before Escape reaches the surrounding dialog", () => {
        const {host, text} = mount({values: ["a", "b"]});
        const dismiss = vi.fn();
        const dialog = pushLayer({element: document.body, dismiss});
        const heard = vi.fn();
        document.addEventListener("keydown", heard, true);
        document.addEventListener("keydown", heard);
        text.focus();
        press(text, "a", {ctrlKey: true});
        heard.mockClear();
        press(text, "Escape");
        expect(selected(host)).toEqual([]);
        expect(dismiss).not.toHaveBeenCalled();
        expect(heard).not.toHaveBeenCalled();
        dialog.release();
        document.removeEventListener("keydown", heard, true);
        document.removeEventListener("keydown", heard);
    });

    it("copies and cuts a focused token without selecting all", () => {
        const {host, field} = mount({values: ["nf", "amzn"]});
        const second = token(host, 1);
        second.click();
        expect(document.activeElement).toBe(second);
        expect(clipboard(second, "copy").setData).toHaveBeenCalledWith("text/plain", "amzn");
        expect(clipboard(second, "cut").setData).toHaveBeenCalledWith("text/plain", "amzn");
        expect(field.getValues()).toEqual(["nf"]);
    });

    it("copies a mouse range as stored values and excludes fixed tokens", () => {
        const fixed = document.createElement("span");
        fixed.className = "token-field-token";
        fixed.innerHTML = '<span class="token-field-label">Locked</span>';
        const {host} = mount({values: ["en", "de"], fixedTokens: [fixed], source: {
            entries: [{value: "en", label: "English"}, {value: "de", label: "German"}], library: null,
        }});
        const range = document.createRange();
        range.selectNodeContents(host);
        document.getSelection()?.addRange(range);
        expect(clipboard(host, "copy").setData).toHaveBeenCalledWith("text/plain", "en, de");
    });

    it("copies names for a catalog that hides ids", () => {
        const {host} = mount({values: ["7"], source: {entries: [{value: "7", label: "Sonarr"}], library: null, hideValues: true}});
        token(host).focus();
        expect(clipboard(token(host), "copy").setData).toHaveBeenCalledWith("text/plain", "Sonarr");
    });

    it("copies the displayed name of a menu-only option", () => {
        const {host} = mount({freeText: false, values: ["1"], source: {entries: [{value: "1", label: "Anime"}], library: null}});
        token(host).focus();
        expect(clipboard(token(host), "copy").setData).toHaveBeenCalledWith("text/plain", "Anime");
    });

    it("keeps ordered values through copy and paste", () => {
        const {host, text} = mount({values: ["de", "en", "ja"], orderable: true});
        text.focus();
        press(text, "a", {ctrlKey: true});
        const copied = clipboard(text, "copy").setData.mock.calls[0]?.[1];
        expect(copied).toBe("de, en, ja");
        const other = document.createElement("div");
        host.after(other);
        const target = createTokenField(other, {orderable: true});
        clipboard(/** @type {HTMLElement} */ (other.querySelector(".token-field-text")), "paste", copied);
        expect(target.getValues()).toEqual(["de", "en", "ja"]);
    });

    it("copies tag names and pastes them into another tag picker", async () => {
        document.body.innerHTML = '<div id="from"></div><div id="to"></div>';
        const options = [{id: 7, label: "Anime"}, {id: 9, label: "Kids"}];
        const from = /** @type {HTMLElement} */ (document.getElementById("from"));
        const to = /** @type {HTMLElement} */ (document.getElementById("to"));
        createTagTokenPicker({host: from, name: "tags[]", options, selected: [7, 9]});
        const target = createTagTokenPicker({host: to, name: "tags[]", options});
        const input = /** @type {HTMLInputElement} */ (from.querySelector(".token-field-text"));
        input.focus();
        press(input, "a", {ctrlKey: true});
        const copied = clipboard(input, "copy").setData.mock.calls[0]?.[1];
        expect(copied).toBe("Anime, Kids");
        clipboard(/** @type {HTMLElement} */ (to.querySelector(".token-field-text")), "paste", copied);
        await vi.waitFor(() => expect(target.getSelected()).toEqual([7, 9]));
    });
});
