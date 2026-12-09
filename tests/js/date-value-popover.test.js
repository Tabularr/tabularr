/**
 * The date popover of the preset builders: a date rule's helper opens over the dialog, so the
 * rule's row keeps one height whether it is open or not.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {createConditionValues} from "app/condition-values";
import {resetMenusForTests} from "app/menu-controller";

describe("a date rule's value", () => {
    /** @type {HTMLElement} */
    let dialog;
    /** @type {HTMLElement} */
    let container;
    /** @type {*} */
    let rule;
    /** @type {*} */
    let values;

    const DATE = {type: "unix_timestamp", value_type: "free", key: "file.file_mtime"};
    const TEXT = {type: "text", value_type: "free", key: "file.filename"};
    const popover = () => /** @type {HTMLElement} */ (dialog.querySelector(".condition-date-popover"));
    const text = (id = "date-rule") => /** @type {HTMLInputElement} */ (container.querySelector(`[data-rule-id="${id}"] .token-field-text`));

    beforeEach(() => {
        resetMenusForTests();
        rule = {id: "date-rule", source: "file", field: "file_mtime", operator: "gt", values: ["30 days ago"]};
        const other = {id: "text-rule", source: "file", field: "filename", operator: "contains", values: ["Alien"]};
        const rules = [rule, other];
        dialog = document.createElement("div");
        dialog.setAttribute("role", "dialog");
        container = document.createElement("div");
        dialog.append(container);
        document.body.append(dialog);
        const draw = () => {
            // A builder draws its rows into a new container, so the popover must not depend on one.
            const fresh = document.createElement("div");
            fresh.innerHTML = rules.map((each) => `<div class="condition-row">${values.renderValueCell(each)}</div>`).join("");
            container.replaceWith(fresh);
            container = fresh;
            values.mountValueFields(container);
        };
        values = createConditionValues({
            getRules: () => rules,
            setRules: vi.fn(),
            onChange: vi.fn(),
            render: () => draw(),
            getFieldMeta: (_source, field) => (field === "file_mtime" ? DATE : TEXT),
            getLookupData: () => ({}),
            suggest: async () => [],
        });
        draw();
    });

    afterEach(() => {
        dialog.remove();
        resetMenusForTests();
    });

    it("holds the value and a calendar button in its row, and no helper", () => {
        const cell = container.querySelector("[data-date-rule-id='date-rule']");
        expect(cell?.querySelector("[data-role='date-popover-button']")).not.toBeNull();
        expect(container.querySelector(".condition-datetime-tools, .field-help")).toBeNull();
    });

    it("opens the popover over the dialog when the value takes focus, and leaves the rows as they were", () => {
        const rows = container.innerHTML;
        text().focus();

        expect(popover().hidden).toBe(false);
        expect(container.contains(popover())).toBe(false);
        expect(dialog.contains(popover())).toBe(true);
        expect(popover().textContent).toContain("7 days ago");
        expect(container.innerHTML.replace(/ aria-expanded="(true|false)"/g, "")).toBe(rows.replace(/ aria-expanded="(true|false)"/g, ""));
    });

    it("never opens for a value that is not a date", () => {
        text("text-rule").focus();
        expect(popover()?.hidden ?? true).toBe(true);
    });

    it("adds now as a value and stays open over the redrawn row", () => {
        text().focus();
        /** @type {HTMLElement} */ (popover().querySelector("[data-date-source='now']")).click();

        expect(rule.values).toHaveLength(2);
        expect(popover().hidden).toBe(false);
        expect(container.querySelector("[data-date-rule-id='date-rule']")).not.toBeNull();
    });

    it("keeps a picked date that was not added when a click outside closes it", () => {
        text().focus();
        const input = /** @type {HTMLInputElement} */ (popover().querySelector("[data-role='datetime-input']"));
        input.value = "2021-06-01 08:00";
        document.body.dispatchEvent(new MouseEvent("pointerdown", {bubbles: true}));
        document.body.dispatchEvent(new MouseEvent("mousedown", {bubbles: true}));
        document.body.click();

        expect(popover().hidden).toBe(true);
        expect(rule.values).toEqual(["30 days ago", "2021-06-01 08:00"]);
    });

    it("takes the date in Tabularr's own field, and adds a typed date and time on Enter as its placeholder shows it", () => {
        text().focus();
        const input = /** @type {HTMLInputElement} */ (popover().querySelector("[data-role='datetime-input']"));

        expect(input.type).toBe("text");
        expect(/** @type {HTMLElement} */ (input.closest("[data-date-field]")).dataset.dateField).toBe("datetime");
        expect(popover().querySelector("input[type='datetime-local']")).toBeNull();

        input.focus();
        input.value = "2021-06-01 8:05";
        input.dispatchEvent(new KeyboardEvent("keydown", {key: "Enter", bubbles: true}));

        expect(rule.values).toEqual(["30 days ago", "2021-06-01 08:05"]);
        expect(input.value, "The field writes what was typed with a space and no seconds.").toBe("2021-06-01 08:05");
    });

    it("closes on Escape without adding the picked date, and returns focus to the value", () => {
        text().focus();
        const input = /** @type {HTMLInputElement} */ (popover().querySelector("[data-role='datetime-input']"));
        input.focus();
        input.value = "2021-06-01T08:00:00";
        input.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));

        expect(popover().hidden).toBe(true);
        expect(rule.values).toEqual(["30 days ago"]);
        expect(document.activeElement).toBe(text());
        expect(popover().hidden).toBe(true);
    });

    it("opens again on a click into the value after Escape closed it, and not on a click on a token", () => {
        text().focus();
        text().dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        expect(popover().hidden).toBe(true);

        /** @type {HTMLElement} */ (container.querySelector("[data-date-rule-id='date-rule'] .token-field-token"))?.click();
        expect(popover().hidden).toBe(true);
        text().click();
        expect(popover().hidden).toBe(false);
    });

    it("closes as the person types, so the value's own menu has the room", () => {
        text().focus();
        text().value = "7";
        text().dispatchEvent(new Event("input", {bubbles: true}));

        expect(popover().hidden).toBe(true);
    });

    it("opens from the calendar button with focus in the date field, and Tab from Add leaves it", () => {
        const button = /** @type {HTMLElement} */ (container.querySelector("[data-role='date-popover-button']"));
        button.click();
        expect(popover().hidden).toBe(false);
        expect(document.activeElement?.getAttribute("data-role")).toBe("datetime-input");
        expect(button.getAttribute("aria-expanded")).toBe("true");

        const add = /** @type {HTMLElement} */ (popover().querySelector("[data-date-source='picked']"));
        add.focus();
        add.dispatchEvent(new KeyboardEvent("keydown", {key: "Tab", bubbles: true}));
        expect(popover().hidden).toBe(true);
    });

    /**
     * Gives an element the box a browser would lay it out in, which jsdom does not.
     * @param {Element} el @param {{left: number, top: number, width: number, height: number}} box
     */
    const stubRect = (el, box) => {
        el.getBoundingClientRect = () => /** @type {DOMRect} */ ({
            left: box.left, top: box.top, width: box.width, height: box.height,
            right: box.left + box.width, bottom: box.top + box.height, x: box.left, y: box.top, toJSON: () => ({}),
        });
    };
    const cell = () => /** @type {HTMLElement} */ (container.querySelector("[data-date-rule-id='date-rule']"));
    const frames = () => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve(undefined))));
    // The value's suggestions arrive a moment after it takes focus, and their list changes the
    // rows, so the open popover is left to settle before anything else moves it.
    const openAt = async (valueTop) => {
        stubRect(dialog, {left: 0, top: 0, width: 1000, height: 700});
        stubRect(cell(), {left: 200, top: valueTop, width: 300, height: 30});
        text().focus();
        await frames();
        await frames();
        const placed = Number.parseFloat(popover().style.top);
        expect(placed).toBeGreaterThan(valueTop);
        return placed;
    };

    // A row above the value can grow while the popover is open, which moves the value with no
    // scroll and no resize, so only the value's own place says the popover must follow.
    it("follows its value when a row above it grows while it is open", async () => {
        const before = await openAt(100);

        stubRect(cell(), {left: 200, top: 160, width: 300, height: 30});
        await frames();

        expect(popover().hidden).toBe(false);
        expect(Number.parseFloat(popover().style.top)).toBe(before + 60);
    });

    it("follows the value its rows draw again after a value is added", async () => {
        const before = await openAt(100);
        /** @type {HTMLElement} */ (popover().querySelector("[data-date-source='now']")).click();

        stubRect(cell(), {left: 200, top: 140, width: 300, height: 30});
        await frames();

        expect(popover().hidden).toBe(false);
        expect(Number.parseFloat(popover().style.top)).toBe(before + 40);
    });

    it("stops following its value once it closes", async () => {
        await openAt(100);
        text().dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        const closed = popover().style.top;

        stubRect(cell(), {left: 200, top: 160, width: 300, height: 30});
        await frames();

        expect(popover().hidden).toBe(true);
        expect(popover().style.top).toBe(closed);
    });

    it("closes when its value moves out of the rows, since it has nothing to stand beside", async () => {
        await openAt(100);

        stubRect(cell(), {left: 200, top: 760, width: 300, height: 30});
        await frames();

        expect(popover().hidden).toBe(true);
    });

    it("hands focus back to the calendar button from its start", () => {
        const button = /** @type {HTMLElement} */ (container.querySelector("[data-role='date-popover-button']"));
        button.click();
        /** @type {HTMLElement} */ (popover().querySelector("[data-role='date-popover-start']")).focus();

        expect(document.activeElement).toBe(container.querySelector("[data-role='date-popover-button']"));
        expect(popover().hidden).toBe(false);
    });
});

describe("a size, length, or bit rate rule's value", () => {
    /** @type {HTMLElement} */
    let dialog;
    /** @type {HTMLElement} */
    let container;
    /** @type {*} */
    let values;

    const META = {
        file_size: {type: "bytes", value_type: "free", key: "file.file_size"},
        duration: {type: "seconds", value_type: "free", key: "general.duration"},
        bit_rate: {type: "bitrate", value_type: "free", key: "general.overall_bit_rate"},
        filename: {type: "text", value_type: "free", key: "file.filename"},
    };
    const popover = () => /** @type {HTMLElement | null} */ (dialog.querySelector(".condition-date-popover"));
    const text = (id) => /** @type {HTMLInputElement} */ (container.querySelector(`[data-rule-id="${id}"] .token-field-text`));

    beforeEach(() => {
        resetMenusForTests();
        const rules = Object.keys(META).map((field) => ({id: field, source: "file", field, operator: "gt", values: []}));
        dialog = document.createElement("div");
        dialog.setAttribute("role", "dialog");
        container = document.createElement("div");
        dialog.append(container);
        document.body.append(dialog);
        const draw = () => {
            const fresh = document.createElement("div");
            fresh.innerHTML = rules.map((each) => `<div class="condition-row">${values.renderValueCell(each)}</div>`).join("");
            container.replaceWith(fresh);
            container = fresh;
            values.mountValueFields(container);
        };
        values = createConditionValues({
            getRules: () => rules,
            setRules: vi.fn(),
            onChange: vi.fn(),
            render: () => draw(),
            getFieldMeta: (_source, field) => /** @type {*} */ (META)[field],
            getLookupData: () => ({}),
            suggest: async () => [],
        });
        draw();
    });

    afterEach(() => {
        dialog.remove();
        resetMenusForTests();
    });

    it("shows no help line in its row, and the value still names its help for a screen reader", () => {
        expect(container.querySelector(".field-help")).toBeNull();
        for (const field of ["file_size", "duration", "bit_rate"]) {
            const describedBy = text(field).getAttribute("aria-describedby");
            expect(describedBy).toBeTruthy();
            expect(container.querySelector(`#${describedBy}`)?.textContent).toContain("Examples:");
        }
    });

    it("opens the help line in the popover when the value takes focus, without the date tools, and leaves the rows as they were", () => {
        const rows = container.innerHTML;
        text("file_size").focus();

        expect(popover()?.hidden).toBe(false);
        expect(popover()?.textContent).toContain("1.5 GiB");
        expect(/** @type {HTMLElement} */ (popover()?.querySelector(".condition-datetime-tools")).hidden).toBe(true);
        expect(container.innerHTML).toBe(rows);

        text("duration").focus();
        expect(popover()?.textContent).toContain("1h 30m");
        text("bit_rate").focus();
        expect(popover()?.textContent).toContain("2.5Mbps");
    });

    it("closes on Escape and as the person types, and never opens for a value with no help", () => {
        text("file_size").focus();
        text("file_size").dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true}));
        expect(popover()?.hidden).toBe(true);

        text("bit_rate").focus();
        text("bit_rate").value = "5";
        text("bit_rate").dispatchEvent(new Event("input", {bubbles: true}));
        expect(popover()?.hidden).toBe(true);

        text("filename").focus();
        expect(popover()?.hidden ?? true).toBe(true);
    });
});
