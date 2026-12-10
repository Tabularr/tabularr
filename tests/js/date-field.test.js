/**
 * Tabularr's own date and time field: what it takes when typed, what it posts, and its calendar
 * and list of times, which stand in for the pickers a browser draws.
 *
 * Mirrors: web/assets/js/app/date-field.js
 */

import {afterEach, beforeAll, describe, expect, it, vi} from "vitest";
import {closeDateField, dateFieldHtml, dateFieldValue, installDateFields, normalizeValue, parseDate, parseTime, validityMessage} from "app/date-field";

beforeAll(() => installDateFields());

afterEach(() => {
    closeDateField(false);
    document.body.innerHTML = "";
    vi.useRealTimers();
});

/** @param {Parameters<typeof dateFieldHtml>[0]} field */
function mount(field) {
    document.body.innerHTML = `<form>${dateFieldHtml(field)}</form>`;
    return /** @type {HTMLInputElement} */ (document.querySelector(".date-field__input"));
}

const menu = () => document.querySelector(".date-field-menu");
/** @param {string} key @param {Element} [target] */
const press = (key, target = document.activeElement ?? document.body) => target.dispatchEvent(new KeyboardEvent("keydown", {key, bubbles: true}));

describe("what a date field takes", () => {
    it("reads a date written the ISO way or the American way", () => {
        expect(parseDate("2026-12-31")).toEqual({year: 2026, month: 12, day: 31});
        expect(parseDate("2026/1/5")).toEqual({year: 2026, month: 1, day: 5});
        expect(parseDate("12/31/2026")).toEqual({year: 2026, month: 12, day: 31});
        expect(parseDate("2026-02-30")).toBeNull();
        expect(parseDate("tomorrow")).toBeNull();
    });

    it("reads a time of day on the 24-hour clock or the 12-hour one", () => {
        expect(parseTime("15:30")).toEqual({hour: 15, minute: 30, second: 0});
        expect(parseTime("3:30 PM")).toEqual({hour: 15, minute: 30, second: 0});
        expect(parseTime("12am")).toEqual({hour: 0, minute: 0, second: 0});
        expect(parseTime("0905")).toEqual({hour: 9, minute: 5, second: 0});
        expect(parseTime("7:05:09")).toEqual({hour: 7, minute: 5, second: 9});
        expect(parseTime("25:00")).toBeNull();
        expect(parseTime("13 pm")).toBeNull();
    });

    it("writes the value a native field posts", () => {
        expect(normalizeValue("date", "1/5/2026")).toBe("2026-01-05");
        expect(normalizeValue("time", "3pm")).toBe("15:00");
        expect(normalizeValue("datetime", "2026-01-05 3:04:05 pm", 1)).toBe("2026-01-05T15:04:05");
        expect(normalizeValue("datetime", "2026-01-05T15:04")).toBe("2026-01-05T15:04");
        expect(normalizeValue("date", "  ")).toBe("");
        expect(normalizeValue("time", "noon")).toBeNull();
    });

    it("says what it takes, and the limits it keeps", () => {
        expect(validityMessage("date", null, {})).toBe("Type a date as 2026-12-31.");
        expect(validityMessage("date", "2025-12-31", {min: "2026-01-01"})).toBe("Pick a date from 2026-01-01 on.");
        expect(validityMessage("datetime", "2027-01-01T00:00", {max: "2026-12-31T23:59"})).toBe("Pick a date up to 2026-12-31 23:59.");
        expect(validityMessage("time", "", {required: true})).toBe("Type a time as 15:30, or as 3:30 PM.");
        expect(validityMessage("time", "", {})).toBe("");
    });
});

describe("the field", () => {
    it("is a text box with the field's name in the combobox's frame, and no native picker", () => {
        const input = mount({kind: "date", name: "start_date", id: "start", value: "2026-12-08", min: "2026-01-01", small: true});

        expect(input.type).toBe("text");
        expect(input.name).toBe("start_date");
        expect(input.closest(".combobox")?.classList.contains("combobox--sm")).toBe(true);
        expect(new FormData(/** @type {HTMLFormElement} */ (document.querySelector("form"))).get("start_date")).toBe("2026-12-08");
        expect(document.querySelector('input[type="date"], input[type="time"], input[type="datetime-local"]')).toBeNull();
    });

    it("writes a typed value in its posted form when it loses the focus, and says it changed", () => {
        const input = mount({kind: "time", name: "anchor_time"});
        const heard = [];
        input.addEventListener("change", () => heard.push(input.value));
        input.focus();
        input.value = "3:30 pm";
        input.dispatchEvent(new FocusEvent("focusout", {bubbles: true}));

        expect(input.value).toBe("15:30");
        expect(heard).toEqual(["15:30"]);
        expect(input.validationMessage).toBe("");
    });

    it("refuses text that is no date, and a date before its first", () => {
        const input = mount({kind: "date", name: "date", min: "2026-01-01"});
        input.value = "soon";
        input.dispatchEvent(new FocusEvent("focusout", {bubbles: true}));
        expect(input.validationMessage).toBe("Type a date as 2026-12-31.");
        expect(input.getAttribute("aria-invalid")).not.toBeNull();

        input.value = "2025-06-01";
        input.dispatchEvent(new FocusEvent("focusout", {bubbles: true}));
        expect(input.validationMessage).toBe("Pick a date from 2026-01-01 on.");

        input.value = "2026-06-01";
        input.dispatchEvent(new FocusEvent("focusout", {bubbles: true}));
        expect(input.validationMessage).toBe("");
        expect(input.hasAttribute("aria-invalid")).toBe(false);
    });
});

describe("the calendar", () => {
    it("opens on the month the field holds and picks a day with a click", () => {
        const input = mount({kind: "date", name: "date", value: "2026-02-14"});
        const heard = [];
        input.addEventListener("change", () => heard.push(input.value));
        /** @type {HTMLElement} */ (document.querySelector(".date-field__toggle")).click();

        expect(menu()?.querySelector(".date-field-calendar__month")?.textContent).toBe("February 2026");
        expect(menu()?.querySelector(".date-field-day.is-selected")?.textContent).toBe("14");
        expect(input.getAttribute("aria-expanded")).toBe("true");

        /** @type {HTMLElement} */ (menu()?.querySelector('[data-day="2026-02-20"]')).click();
        expect(input.value).toBe("2026-02-20");
        expect(heard).toEqual(["2026-02-20"]);
        expect(menu()).toBeNull();
        expect(document.activeElement).toBe(input);
    });

    it("moves through the days and the months with the keyboard, and Escape returns to the field", () => {
        const input = mount({kind: "date", name: "date", value: "2026-01-31"});
        input.focus();
        press("ArrowDown", input);
        expect(document.activeElement?.getAttribute("data-day")).toBe("2026-01-31");

        press("ArrowRight");
        expect(document.activeElement?.getAttribute("data-day")).toBe("2026-02-01");
        expect(menu()?.querySelector(".date-field-calendar__month")?.textContent).toBe("February 2026");
        press("ArrowUp");
        expect(document.activeElement?.getAttribute("data-day")).toBe("2026-01-25");
        press("PageDown");
        expect(document.activeElement?.getAttribute("data-day")).toBe("2026-02-25");

        press("Escape");
        expect(menu()).toBeNull();
        expect(document.activeElement).toBe(input);
        expect(input.value).toBe("2026-01-31");
    });

    it("cannot pick a day outside the field's limits", () => {
        mount({kind: "date", name: "date", value: "2026-03-10", min: "2026-03-05", max: "2026-03-20"});
        /** @type {HTMLElement} */ (document.querySelector(".date-field__toggle")).click();

        expect(/** @type {HTMLButtonElement} */ (menu()?.querySelector('[data-day="2026-03-04"]')).disabled).toBe(true);
        expect(/** @type {HTMLButtonElement} */ (menu()?.querySelector('[data-day="2026-03-05"]')).disabled).toBe(false);
        expect(/** @type {HTMLButtonElement} */ (menu()?.querySelector('[data-day="2026-03-21"]')).disabled).toBe(true);
    });

    it("picks today from its footer", () => {
        vi.useFakeTimers({toFake: ["Date"]});
        vi.setSystemTime(new Date(2026, 11, 8, 10, 0, 0));
        const input = mount({kind: "date", name: "date"});
        /** @type {HTMLElement} */ (document.querySelector(".date-field__toggle")).click();
        /** @type {HTMLElement} */ (menu()?.querySelector("[data-date-today]")).click();

        expect(input.value).toBe("2026-12-08");
    });
});

describe("the list of times", () => {
    it("lists the day's times and picks one", () => {
        const input = mount({kind: "time", name: "anchor_time", value: "03:00"});
        /** @type {HTMLElement} */ (document.querySelector(".date-field__toggle")).click();
        const times = Array.from(menu()?.querySelectorAll(".date-field-time") ?? []).map((time) => time.textContent);

        expect(times).toHaveLength(48);
        expect(times.slice(0, 3)).toEqual(["00:00", "00:30", "01:00"]);
        expect(menu()?.querySelector(".date-field-time.is-selected")?.textContent).toBe("03:00");

        /** @type {HTMLElement} */ (menu()?.querySelector('[data-time="17:30"]')).click();
        expect(input.value).toBe("17:30");
        expect(menu()).toBeNull();
    });

    it("keeps the date of a date and a time, and writes seconds for a step under a minute", () => {
        const input = mount({kind: "datetime", step: 1, value: "2026-05-01T08:15:20"});
        /** @type {HTMLElement} */ (document.querySelector(".date-field__toggle")).click();
        expect(menu()?.querySelectorAll(".date-field-calendar, .date-field-times")).toHaveLength(2);

        /** @type {HTMLElement} */ (menu()?.querySelector('[data-day="2026-05-03"]')).click();
        expect(input.value).toBe("2026-05-03 08:15:20");
        expect(dateFieldValue(input)).toBe("2026-05-03T08:15:20");
        expect(menu(), "A day leaves the times to pick.").not.toBeNull();

        /** @type {HTMLElement} */ (menu()?.querySelector('[data-time="21:00"]')).click();
        expect(input.value).toBe("2026-05-03 21:00:00");
        expect(menu()).toBeNull();
    });
});

describe("a date and a time as a person reads it", () => {
    it("writes a typed date and time as its placeholder shows it, with a space and no seconds, and posts the native form", () => {
        const input = mount({kind: "datetime", name: "when", value: "2025-01-04T10:00"});
        const posted = /** @type {HTMLInputElement} */ (document.querySelector('input[name="when"]'));

        expect(input.value, "A value given in the native form shows with a space.").toBe("2025-01-04 10:00");
        expect(input.name, "Only the hidden field posts.").toBe("");
        expect(posted.type).toBe("hidden");
        expect(posted.value).toBe("2025-01-04T10:00");

        input.value = "2025-1-5 9:07";
        input.dispatchEvent(new FocusEvent("focusout", {bubbles: true}));

        expect(input.value).toBe("2025-01-05 09:07");
        expect(input.placeholder).toBe("YYYY-MM-DD HH:MM");
        expect(dateFieldValue(input)).toBe("2025-01-05T09:07");
        expect(posted.value).toBe("2025-01-05T09:07");
        expect(new FormData(/** @type {HTMLFormElement} */ (input.form)).get("when")).toBe("2025-01-05T09:07");
    });

    it("writes a picked day and time with a space", () => {
        const input = mount({kind: "datetime", value: "2026-05-01T08:15"});
        /** @type {HTMLElement} */ (document.querySelector(".date-field__toggle")).click();
        /** @type {HTMLElement} */ (menu()?.querySelector('[data-day="2026-05-03"]')).click();
        /** @type {HTMLElement} */ (menu()?.querySelector('[data-time="21:00"]')).click();

        expect(input.value).toBe("2026-05-03 21:00");
        expect(dateFieldValue(input)).toBe("2026-05-03T21:00");
    });
});
