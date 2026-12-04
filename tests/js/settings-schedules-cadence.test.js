import {afterEach, describe, expect, it, vi} from "vitest";
import {createComboBox, getCombobox} from "app/combobox";

vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/toast", () => ({toast: {success: vi.fn(), error: vi.fn()}}));

// The module reads #schedule-modal once, when it loads.
document.body.innerHTML = '<div id="schedule-modal"></div>';
const schedules = await import("app/settings-schedules");

const UNITS = ["minutes", "hours", "days", "weeks", "months"].map((value) => ({value, label: value}));
const MONTH_DAYS = [...Array.from({length: 28}, (_, i) => ({value: String(i + 1), label: String(i + 1)})), {value: "last", label: "Last Day"}];

/** The cadence rows of the schedule dialog, as schedule-modal.php draws them. */
function mountCadenceRows() {
    document.body.innerHTML = `
        <input type="number" id="schedule-interval-value" value="1" data-minimum-interval-minutes="5">
        <div id="schedule-unit-combo"></div>
        <div id="schedule-weekdays-field" hidden>
            ${[1, 2, 3, 4, 5, 6, 7].map((day) => `<label><input type="checkbox" name="run_weekdays[]" value="${day}"></label>`).join("")}
        </div>
        <div id="schedule-month-day-field" hidden><div id="schedule-month-day-combo"></div></div>
        <div id="schedule-start-date-field"><input type="date" id="schedule-start-date" data-today="2026-11-27"></div>
        <input type="time" id="schedule-anchor-time">`;
    createComboBox({container: document.getElementById("schedule-unit-combo"), options: UNITS, selectedValue: "days", registryId: "schedule-unit-combo"});
    createComboBox({container: document.getElementById("schedule-month-day-combo"), options: MONTH_DAYS, selectedValue: "1", registryId: "schedule-month-day-combo"});
}

const shown = (id) => !(/** @type {HTMLElement} */ (document.getElementById(id))).hidden;
const checked = () => Array.from(document.querySelectorAll("input[name='run_weekdays[]']:checked")).map((box) => /** @type {HTMLInputElement} */ (box).value);
const value = (id) => /** @type {HTMLInputElement} */ (document.getElementById(id)).value;

afterEach(() => {
    getCombobox("schedule-unit-combo")?.destroy();
    getCombobox("schedule-month-day-combo")?.destroy();
    document.body.innerHTML = "";
});

describe("schedule dialog cadence rows", () => {
    it("fills a weekly row with its weekdays and hides the number", () => {
        mountCadenceRows();
        schedules.fillCadenceFields({schedIntervalUnit: "weeks", schedIntervalValue: "1", schedRunDays: "1,4", schedAnchorTime: "00:30"}, {value: "1", time: "03:00"});

        expect(checked()).toEqual(["1", "4"]);
        expect(value("schedule-anchor-time")).toBe("00:30");
        expect([shown("schedule-weekdays-field"), shown("schedule-month-day-field"), shown("schedule-start-date-field")]).toEqual([true, false, false]);
        expect(shown("schedule-interval-value")).toBe(false);
    });

    it("fills a monthly row with its day", () => {
        mountCadenceRows();
        schedules.fillCadenceFields({schedIntervalUnit: "months", schedRunDays: "last", schedAnchorTime: "05:00"}, {value: "1", time: "03:00"});

        expect(getCombobox("schedule-month-day-combo").getValue()).toBe("last");
        expect([shown("schedule-weekdays-field"), shown("schedule-month-day-field"), shown("schedule-start-date-field")]).toEqual([false, true, false]);
    });

    it("fills a days row with its start date, and a new one with today", () => {
        mountCadenceRows();
        schedules.fillCadenceFields({schedIntervalUnit: "days", schedIntervalValue: "3", schedStartDate: "2026-01-01"}, {value: "1", time: "03:00"});
        expect(value("schedule-start-date")).toBe("2026-01-01");
        expect(value("schedule-interval-value")).toBe("3");
        expect(shown("schedule-start-date-field")).toBe(true);
        expect(shown("schedule-interval-value")).toBe(true);

        schedules.fillCadenceFields({}, {value: "1", time: "03:00"});
        expect(value("schedule-start-date")).toBe("2026-11-27");
        expect(value("schedule-anchor-time")).toBe("03:00");
    });

    it("starts a weekly choice on Monday when the row names no weekday", () => {
        mountCadenceRows();
        schedules.fillCadenceFields({schedIntervalUnit: "days", schedIntervalValue: "7"}, {value: "1", time: "03:00"});
        expect(checked()).toEqual(["1"]);
    });

    // A Monday schedule switched to a number of days, or to Automatic, keeps its Monday, and a
    // schedule on the 15th switched to Weekly keeps the weekday its next run falls on.
    it("starts a new choice on the day of the row's next run", () => {
        mountCadenceRows();
        schedules.fillCadenceFields({schedIntervalUnit: "weeks", schedRunDays: "1", schedNextDate: "2026-11-30"}, {value: "1", time: "03:00"});
        expect(value("schedule-start-date")).toBe("2026-11-30");

        schedules.fillCadenceFields({schedIntervalUnit: "months", schedRunDays: "15", schedNextDate: "2026-12-15"}, {value: "1", time: "03:00"});
        expect(checked()).toEqual(["2"]);
        expect(value("schedule-start-date")).toBe("2026-12-15");
    });

    it("moves the rows when another unit is chosen", () => {
        mountCadenceRows();
        schedules.fillCadenceFields({schedIntervalUnit: "days"}, {value: "1", time: "03:00"});

        schedules.syncCadenceFields("hours");
        expect([shown("schedule-weekdays-field"), shown("schedule-month-day-field"), shown("schedule-start-date-field"), shown("schedule-interval-value")]).toEqual([false, false, false, true]);
        schedules.syncCadenceFields("months");
        expect([shown("schedule-weekdays-field"), shown("schedule-month-day-field"), shown("schedule-start-date-field"), shown("schedule-interval-value")]).toEqual([false, true, false, false]);
    });
});
