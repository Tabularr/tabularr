/**
 * Tests for condition-values.js value rendering helpers.
 */

import {afterEach, beforeEach, describe, it, expect, vi} from "vitest";
import {
    createConditionValues,
    dateTimePickerHtml,
    formatDateTimeDisplay as fbFormatDateTimeDisplay,
    formatDateTimeLocal as fbFormatDateTimeLocal,
    hintValues as fbHintValues,
    iso2UpperValue,
    lookupLabel,
    RELATIVE_YEARS,
    relativeYearOf,
    valueHint as fbValueHint,
} from "app/condition-values";
import {toast} from "app/toast";
import {clearValueCatalogCache} from "app/value-catalogs";

describe('boolean condition values', () => {
    function fixture(operator, storedValues) {
        const rule = {id: 'bool-rule', source: 'any-source', field: 'any-boolean', operator, values: storedValues};
        const onChange = vi.fn();
        const values = createConditionValues({
            getRules: () => [rule], setRules: vi.fn(), onChange, render: vi.fn(),
            getFieldMeta: () => ({value_type: 'bool_select'}),
            getLookupData: () => ({}), suggest: async () => [],
        });
        return {rule, values, onChange};
    }

    it.each(['eq', 'neq'])('commits Yes for an empty loaded or imported %s condition', (operator) => {
        const {rule, values, onChange} = fixture(operator, []);
        expect(values.renderValueCell(rule)).toContain('data-value="1"');
        expect(JSON.parse(JSON.stringify(rule)).values).toEqual(['1']);
        expect(onChange).toHaveBeenCalledTimes(1);

        values.renderValueCell(rule);
        expect(onChange).toHaveBeenCalledTimes(1);
        values.setBooleanValue(rule.id, '0');
        expect(values.renderValueCell(rule)).toContain('data-value="0"');
        expect(rule.values).toEqual(['0']);
    });

    it.each(['1', '0'])('preserves an explicit %s without marking the rule changed', (value) => {
        const {rule, values, onChange} = fixture('eq', [value]);
        expect(values.renderValueCell(rule)).toContain(`data-value="${value}"`);
        expect(rule.values).toEqual([value]);
        expect(onChange).not.toHaveBeenCalled();
    });

    it.each(['is_null', 'is_not_null'])('keeps a %s condition without a value', (operator) => {
        const {rule, values, onChange} = fixture(operator, []);
        expect(values.renderValueCell(rule)).not.toContain('bool-combo');
        expect(rule.values).toEqual([]);
        expect(onChange).not.toHaveBeenCalled();
    });
});

const AUDIO_LANGUAGES = {
    entries: [
        {value: "en", label: "English", aliases: ["eng"]},
        {value: "de", label: "German", aliases: ["ger"]},
        {value: "ja", label: "Japanese", aliases: ["jpn"]},
        {value: "en-US", label: "English", aliases: []},
        {value: "und", label: "Undetermined", aliases: []},
    ],
    library: ["en"],
};

let fieldSequence = 0;

/**
 * One value cell drawn and mounted the way a builder row does it. Each fixture names a field
 * of its own, because suggestions are cached per field for the life of the page.
 */
function valueFieldFixture({meta = {}, stored = [], suggest = async () => [], lookupData = {}} = {}) {
    const rule = {id: "value-rule", source: "audio", field: `field_${++fieldSequence}`, operator: "eq", values: stored};
    const onChange = vi.fn();
    const render = vi.fn();
    const values = createConditionValues({
        getRules: () => [rule], setRules: vi.fn(), onChange, render,
        getFieldMeta: () => meta,
        getLookupData: () => lookupData,
        suggest,
    });
    document.body.innerHTML = `<div id="rows">${values.renderValueCell(rule)}</div><button id="outside">Save</button>`;
    const container = /** @type {HTMLElement} */ (document.getElementById("rows"));
    values.mountValueFields(container);
    return {
        rule, values, onChange, render, container,
        text: /** @type {HTMLInputElement} */ (container.querySelector(".token-field-text")),
        menu: /** @type {HTMLElement} */ (container.querySelector(".token-field-menu")),
    };
}

/** @param {HTMLElement} target @param {string} key */
function press(target, key) {
    target.dispatchEvent(new KeyboardEvent("keydown", {key, bubbles: true, cancelable: true}));
}

/** @param {HTMLInputElement} text @param {string} value */
function type(text, value) {
    text.value = value;
    text.dispatchEvent(new Event("input", {bubbles: true}));
}

const menuRows = (menu) => [...menu.querySelectorAll("[role='option']")].map((row) => row.textContent);
const menuHeadings = (menu) => [...menu.querySelectorAll(".menu-heading")].map((heading) => heading.textContent);
const chipLabels = (container) => [...container.querySelectorAll(".token-field-label")].map((label) => label.textContent);

describe("value fields", () => {
    beforeEach(() => {
        clearValueCatalogCache();
        window.localStorage.clear();
        vi.stubGlobal("fetch", vi.fn(async () => ({ok: true, json: async () => ({catalogs: {"audio-language": AUDIO_LANGUAGES}})})));
    });

    afterEach(() => {
        document.body.innerHTML = "";
        vi.unstubAllGlobals();
        vi.useRealTimers();
    });

    it("hand a typed value to the rule without drawing the rows again", () => {
        const {rule, text, onChange, render} = valueFieldFixture();

        text.focus();
        type(text, "mkv");
        press(text, "Enter");

        expect(rule.values).toEqual(["mkv"]);
        expect(onChange).toHaveBeenCalledTimes(1);
        expect(render).not.toHaveBeenCalled();
    });

    it("name a lookup field's tokens and keep its ids", async () => {
        const {rule, container, text, menu} = valueFieldFixture({
            meta: {value_type: "id_map", lookup_type: "libraries"},
            stored: ["3"],
            lookupData: {libraries: [{id: 3, name: "Movies"}, {id: 5, name: "Shows"}]},
            suggest: async () => [{value: "5", label: "Shows"}],
        });
        expect(chipLabels(container)).toEqual(["Movies"]);

        text.focus();
        await vi.waitFor(() => expect(menuRows(menu)).toEqual(["Shows"]));
        press(text, "ArrowDown");
        press(text, "Enter");

        expect(rule.values).toEqual(["3", "5"]);
        expect(chipLabels(container)).toEqual(["Movies", "Shows"]);
    });

    it("name a lookup field's id whose row is gone and keep it", () => {
        const {rule, container} = valueFieldFixture({
            meta: {value_type: "id_map", lookup_type: "libraries", gone_label: "Removed Library"},
            stored: ["3", "9"],
            lookupData: {libraries: [{id: 3, name: "Movies"}]},
            suggest: async () => [],
        });

        expect(chipLabels(container)).toEqual(["Movies", "Removed Library"]);
        expect(rule.values).toEqual(["3", "9"]);
    });

    it("name a Result state's token in the run's words and keep its value", async () => {
        const {rule, container, text, menu} = valueFieldFixture({
            meta: {value_type: "static_enum", static_values: ["match", "related"], value_labels: {match: "Abnormal", related: "Season peer"}},
            stored: ["match"],
            suggest: async () => [{value: "related", label: "Season peer"}],
        });
        expect(chipLabels(container)).toEqual(["Abnormal"]);

        text.focus();
        await vi.waitFor(() => expect(menuRows(menu)).toEqual(["Season peer"]));
        press(text, "ArrowDown");
        press(text, "Enter");

        expect(rule.values).toEqual(["match", "related"]);
        expect(chipLabels(container)).toEqual(["Abnormal", "Season peer"]);
    });

    it("show templates under their own heading", async () => {
        const {text, menu} = valueFieldFixture({
            suggest: async () => [{value: "1GB", label: "1GB", isTemplate: true}, {value: "2GB", label: "2GB", isTemplate: true}],
        });

        text.focus();
        await vi.waitFor(() => expect(menuRows(menu)).toEqual(["1GB", "2GB"]));
        expect(menuHeadings(menu)).toEqual(["Templates"]);
    });

    it("ask a field with no catalog again for each query", async () => {
        const suggest = vi.fn(async (_rule, _meta, query) => [{value: `${query}1`, label: `${query}1`}]);
        const {text, menu} = valueFieldFixture({suggest});

        text.focus();
        await vi.waitFor(() => expect(menuRows(menu)).toEqual(["1"]));
        type(text, "AB");
        await vi.waitFor(() => expect(menuRows(menu)).toEqual(["ab1"]));
        expect(suggest.mock.calls.map((call) => call[2])).toEqual(["", "ab"]);
    });

    it("name a catalog field's library values as stored, and read the library once", async () => {
        const suggest = vi.fn(async () => [{value: "EN", label: "EN"}, {value: "QAA", label: "QAA"}]);
        const {text, menu} = valueFieldFixture({meta: {suggest: "audio-language", suggest_form: "iso2-upper"}, suggest});

        text.focus();
        await vi.waitFor(() => expect(menuRows(menu)).toEqual(["EnglishEN", "QAA"]));
        expect(menuHeadings(menu)).toEqual([]);
        type(text, "eng");
        await new Promise((resolve) => setTimeout(resolve, 250));

        expect(menuRows(menu)).toEqual(["EnglishEN"]);
        expect(suggest.mock.calls.map((call) => call[2])).toEqual([""]);
    });

    it("write a supplied language in the column's case, and leave out what the column never holds", async () => {
        const {rule, text, menu} = valueFieldFixture({
            meta: {suggest: "audio-language", suggest_form: "iso2-upper"},
            suggest: async () => [{value: "EN", label: "EN"}],
        });

        text.focus();
        await vi.waitFor(() => expect(menuRows(menu)).toEqual(["EnglishEN"]));
        /** @type {HTMLInputElement} */ (menu.querySelector("input[type='checkbox']")).click();

        expect(menuHeadings(menu)).toEqual(["In the Library", "Not in the Library"]);
        expect(menuRows(menu)).toEqual(["EnglishEN", "GermanDE", "JapaneseJA"]);
        type(text, "ger");
        press(text, "Enter");

        expect(rule.values).toEqual(["DE"]);
    });

    it("name saved values once their catalog lands, fetched when the field mounts", async () => {
        const {container} = valueFieldFixture({meta: {suggest: "audio-language", suggest_form: "iso2-upper"}, stored: ["EN", "QAA"]});

        await vi.waitFor(() => expect(chipLabels(container)).toEqual(["English", "QAA"]));
        expect(vi.mocked(fetch).mock.calls.map((call) => String(call[0]))).toEqual(["/ui/value-catalogs?ids=audio-language"]);
    });

    it("leave a field with no values to fetch its catalog on focus", () => {
        valueFieldFixture({meta: {suggest: "audio-language"}});

        expect(fetch).not.toHaveBeenCalled();
    });

    it("edit a value in place from a click on its name", () => {
        const {rule, container} = valueFieldFixture({stored: ["x264", "hevc"]});

        /** @type {HTMLElement} */ (container.querySelector(".token-field-label")).click();
        const edit = /** @type {HTMLInputElement} */ (container.querySelector(".token-field-edit"));
        expect(edit.value).toBe("x264");
        edit.value = "x265";
        press(edit, "Enter");

        expect(rule.values).toEqual(["x265", "hevc"]);
        expect(chipLabels(container)).toEqual(["x265", "hevc"]);
    });

    it("add half-typed text when the host flushes before a save", () => {
        const {rule, values, container, text, render} = valueFieldFixture({stored: ["a"]});
        text.value = "b";

        values.flushPendingText(container);

        expect(rule.values).toEqual(["a", "b"]);
        expect(text.value).toBe("");
        expect(render).toHaveBeenCalledTimes(1);
    });

    it("destroy the fields a container held before mounting new ones", async () => {
        const {rule, values, container, text, menu} = valueFieldFixture({suggest: async () => [{value: "x", label: "x"}]});
        text.focus();
        await vi.waitFor(() => expect(menu.hidden).toBe(false));
        const previous = /** @type {HTMLElement} */ (container.querySelector('[data-role="value-tokens"]'));

        container.innerHTML = values.renderValueCell(rule);
        values.mountValueFields(container);

        expect(previous.childElementCount).toBe(0);
        expect(previous.classList.contains("token-field")).toBe(false);
    });
});

describe("iso2UpperValue()", () => {
    it("writes an ISO 639-1 code in capitals and refuses every other tag", () => {
        expect(iso2UpperValue("en")).toBe("EN");
        expect(iso2UpperValue("en-US")).toBeNull();
        expect(iso2UpperValue("und")).toBeNull();
        expect(iso2UpperValue("e")).toBeNull();
    });
});

// fbValueHint

describe('fbValueHint()', () => {
    it.each([{values: []}, {values: ['90m']}])('keeps format guidance visible with stored values $values', ({values: storedValues}) => {
        const rule = {id: 'duration-rule', source: 'file', field: 'duration', operator: 'eq', values: storedValues};
        const values = createConditionValues({
            getRules: () => [rule], setRules: vi.fn(), onChange: vi.fn(), render: vi.fn(),
            getFieldMeta: () => ({type: 'seconds'}),
            getLookupData: () => ({}), suggest: async () => [],
        });
        const host = document.createElement('div');
        document.body.replaceChildren(host);
        host.innerHTML = values.renderValueCell(rule);
        values.mountValueFields(host);
        const input = host.querySelector('.token-field-text');
        const hint = host.querySelector(`[id="${input.getAttribute('aria-describedby')}"]`);
        expect(input.placeholder).not.toContain('5400');
        expect(hint.textContent).toContain('90m');
        expect(hint.hidden).toBe(false);
        expect(rule.values).toEqual(storedValues);
    });

    it('returns default for null/undefined meta', () => {
        expect(fbValueHint(null)).toBe('');
        expect(fbValueHint(undefined)).toBe('');
    });

    it('returns seconds hint', () => {
        const meta = { type: 'seconds' };
        expect(fbValueHint(meta)).toContain('A length in seconds');
    });

    it('returns minutes hint', () => {
        const meta = { type: 'minutes' };
        expect(fbValueHint(meta)).toContain('A length in minutes');
    });

    it('returns bytes hint', () => {
        const meta = { type: 'bytes' };
        expect(fbValueHint(meta)).toContain('A size in bytes');
    });

    it('returns bitrate hint', () => {
        const meta = { type: 'bitrate' };
        expect(fbValueHint(meta)).toContain('bits per second');
    });

    it('returns unix_timestamp hint', () => {
        const meta = { type: 'unix_timestamp' };
        expect(fbValueHint(meta)).toContain('a whole day, month, or year');
    });

    it('says a provider release date is compared as text', () => {
        const meta = { key: 'movie.release_date' };
        expect(fbValueHint(meta)).toContain('The date is compared as text');
        expect(fbHintValues(meta)).toEqual(['2025-01-10']);
    });

    it('returns stream order help for stream_order key', () => {
        const meta = { key: 'file.stream_order' };
        expect(fbValueHint(meta)).toContain('Starts at 0');
    });

    it('returns stream kind help for stream_kind_order key', () => {
        const meta = { key: 'file.stream_kind_order' };
        expect(fbValueHint(meta)).toContain('Starts at 0');
    });
});

// fbHintValues

describe('fbHintValues()', () => {
    it('returns empty array for null meta', () => {
        expect(fbHintValues(null)).toEqual([]);
    });

    it('returns resolution hints', () => {
        expect(fbHintValues({ type: 'resolution' })).toContain('1080p');
        expect(fbHintValues({ type: 'resolution' })).toContain('4K');
    });

    it('returns bytes hints', () => {
        expect(fbHintValues({ type: 'bytes' })).toContain('1GB');
    });

    it('returns bitrate hints', () => {
        expect(fbHintValues({ type: 'bitrate' })).toContain('320kbps');
    });

    it('returns fps hints', () => {
        expect(fbHintValues({ type: 'fps' })).toContain('23.976');
        expect(fbHintValues({ type: 'fps' })).toContain('60');
    });

    it('returns ratio hints', () => {
        expect(fbHintValues({ type: 'ratio' })).toContain('1.78');
        expect(fbHintValues({ type: 'ratio' })).toContain('2.39');
    });

    it('returns unix_timestamp hints', () => {
        const hints = fbHintValues({ type: 'unix_timestamp' });
        expect(hints).toContain('today');
        expect(hints).toContain('7 days ago');
    });

    it('returns empty for unknown types', () => {
        expect(fbHintValues({ type: 'unknown_type' })).toEqual([]);
    });

    it('returns date hints for release_date keys', () => {
        const hints = fbHintValues({ key: 'movie.release_date' });
        expect(hints).toContain('2025-01-10');
    });
});

// dateTimePickerHtml

describe('dateTimePickerHtml()', () => {
    it("draws Tabularr's own date and time field to the minute, not the browser's picker", () => {
        const host = document.createElement('div');
        host.innerHTML = dateTimePickerHtml({id: 'r1'}, {type: 'unix_timestamp'});
        const input = /** @type {HTMLInputElement} */ (host.querySelector("[data-role='datetime-input']"));
        const field = /** @type {HTMLElement} */ (input.closest('[data-date-field]'));

        expect(input.type).toBe('text');
        expect(input.dataset.ruleId).toBe('r1');
        expect(input.getAttribute('aria-label')).toBe('Date and Time');
        expect(field.dataset.dateField).toBe('datetime');
        expect(field.dataset.step ?? '60', 'The field writes no seconds.').toBe('60');
        expect(host.querySelector('input[type="datetime-local"]')).toBeNull();
    });

    it('draws nothing for a field that holds no date', () => {
        expect(dateTimePickerHtml({id: 'r1'}, {type: 'string'})).toBe('');
    });
});

// fbFormatDateTimeLocal / fbFormatDateTimeDisplay

describe('fbFormatDateTimeLocal()', () => {
    it('formats a date for datetime-local input', () => {
        const date = new Date(2025, 0, 15, 14, 30, 45); // Jan = 0
        const result = fbFormatDateTimeLocal(date);
        expect(result).toBe('2025-01-15T14:30');
    });

    it('pads single-digit values', () => {
        const date = new Date(2025, 8, 5, 3, 7, 9); // Sep = 8
        const result = fbFormatDateTimeLocal(date);
        expect(result).toBe('2025-09-05T03:07');
    });
});

describe('fbFormatDateTimeDisplay()', () => {
    it('formats a date for human display', () => {
        const date = new Date(2025, 0, 15, 14, 30, 45);
        const result = fbFormatDateTimeDisplay(date);
        expect(result).toBe('2025-01-15 14:30');
    });

    it('pads single-digit values', () => {
        const date = new Date(2025, 8, 5, 3, 7, 9);
        const result = fbFormatDateTimeDisplay(date);
        expect(result).toBe('2025-09-05 03:07');
    });
});

describe("a library in a rule", () => {
    const libraries = [{id: 1, name: "Movies"}, {id: 2, name: "1984"}, {id: 1984, name: "TV"}, {id: 5, name: "Kids"}, {id: 6, name: "kids"}];
    const fixture = (stored = []) => valueFieldFixture({
        meta: {value_type: "id_map", lookup_type: "libraries"},
        stored,
        lookupData: {libraries},
        suggest: async () => libraries.map((library) => ({value: String(library.id), label: library.name})),
    });

    beforeEach(() => {
        clearValueCatalogCache();
        vi.spyOn(toast, "warning").mockImplementation(() => {});
    });

    afterEach(() => {
        document.body.innerHTML = "";
        vi.restoreAllMocks();
    });

    it("is found by a name of digits alone", () => {
        const {rule, text} = fixture();
        text.focus();
        type(text, "1984");
        press(text, "Enter");

        expect(rule.values).toEqual(["2"]);
    });

    it("is picked by that name from the menu, above the library whose id it is", async () => {
        const {rule, text, menu} = fixture();
        text.focus();
        await vi.waitFor(() => expect(menuRows(menu)).toHaveLength(5));
        type(text, "1984");
        expect(menuRows(menu)).toEqual(["1984"]);
        press(text, "Enter");

        expect(rule.values).toEqual(["2"]);
    });

    it.each(["9", "1", "KIDS", "Nowhere"])("is never the id %s is, and the save waits", (typed) => {
        const {rule, values, container, text} = fixture(["1"]);
        text.value = typed;

        expect(values.flushPendingText(container)).toBe(false);
        expect(rule.values).toEqual(["1"]);
        expect(text.value).toBe(typed);
        expect(document.activeElement).toBe(text);
        expect(toast.warning).toHaveBeenCalledTimes(1);
    });

    it("is added by its name when the save comes first", () => {
        const {rule, values, container, text} = fixture();
        text.value = "movies";

        expect(values.flushPendingText(container)).toBe(true);
        expect(rule.values).toEqual(["1"]);
    });

    it("keeps a typed number on any other field", () => {
        const {rule, values, container, text} = valueFieldFixture({meta: {value_type: "free"}});
        text.value = "1984";

        expect(values.flushPendingText(container)).toBe(true);
        expect(rule.values).toEqual(["1984"]);
    });

    it("names only an id that is one", () => {
        expect(lookupLabel({libraries}, "libraries", "2")).toBe("1984");
        expect(lookupLabel({libraries}, "libraries", "2.0")).toBeNull();
        expect(lookupLabel({libraries}, "libraries", "1e0")).toBeNull();
    });
});

describe('a year counted back from this one', () => {
    const year = {type: 'integer', year: true};

    it("names a year field's values in whole words in its hint", () => {
        expect(fbValueHint(year)).toBe('A year, or a year counted back from this one in words. Examples: 2020, this year, last year, 5 years ago');
        expect(fbValueHint({type: 'integer'})).toBe('');
    });

    it('offers this year, last year, and years ago on a year field alone', () => {
        expect(fbHintValues(year)).toEqual(RELATIVE_YEARS);
        expect(RELATIVE_YEARS).toEqual(['this year', 'last year', '5 years ago', '10 years ago', '20 years ago']);
        expect(fbHintValues({type: 'integer'})).toEqual([]);
    });

    it('reads the year each value names as the server does', () => {
        const today = new Date(2026, 5, 15);
        expect(relativeYearOf('this year', today)).toBe(2026);
        expect(relativeYearOf('last year', today)).toBe(2025);
        expect(relativeYearOf('1 year ago', today)).toBe(2025);
        expect(relativeYearOf(' 5  Years AGO ', today)).toBe(2021);
        expect(relativeYearOf('1 years ago', today)).toBeNull();
        expect(relativeYearOf('5 days ago', today)).toBeNull();
        expect(relativeYearOf('2020', today)).toBeNull();
    });
});
