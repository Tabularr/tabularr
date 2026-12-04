/**
 * Tests for task-result-conditions.js: the run's recorded values as a condition group, and
 * the suggestions and value labels the builders read from it.
 */

import {afterEach, describe, expect, it, vi} from "vitest";
import {createMediaSuggest} from "app/condition-catalog";
import {conditionValueCode, conditionValueLabel, TASK_RESULT_SOURCE, taskResultConditionGroup, withTaskResultGroup} from "app/task-result-conditions";

const RESULT_FIELD = {
    field: "match", label: "Result", type: "text", value_type: "static_enum", operators: ["eq", "neq"],
    static_values: ["match", "related", "not_checked"],
    value_labels: {match: "Abnormal", related: "Season peer", not_checked: "Not checked"},
};
const STATUS_FIELD = {field: "status", value_labels: {ended: "Ended", inCinemas: "In Cinemas"}};
const KIND_FIELD = {field: "service_kind", value_labels: {CM: "Complete Main", HI: "Hearing Impaired"}};
const VALUE_FIELD = {field: "deviation_pct", label: "Size Deviation %", type: "decimal", value_type: "free", operators: ["gt"]};

/** Draws a results header carrying `group` as the server writes it. */
function header(group) {
    const aside = document.createElement("aside");
    aside.setAttribute("data-task-result-fields", typeof group === "string" ? group : JSON.stringify(group));
    document.body.append(aside);
}

afterEach(() => {
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
});

describe("taskResultConditionGroup()", () => {
    it("reads the run's fields with their catalog keys", () => {
        header({group: "task_result", label: "Task run values", fields: [RESULT_FIELD, VALUE_FIELD]});

        const group = taskResultConditionGroup();

        expect(group?.group).toBe(TASK_RESULT_SOURCE);
        expect(group?.label).toBe("Task run values");
        expect(group?.multi_track).toBe(false);
        expect(group?.fields.map((field) => field.key)).toEqual(["task_result.match", "task_result.deviation_pct"]);
    });

    it.each([
        ["no results header", null],
        ["an unreadable header", "{not json"],
        ["another group", {group: "file", fields: [VALUE_FIELD]}],
        ["a run with nothing recorded", {group: "task_result", fields: []}],
    ])("is null for %s", (_label, group) => {
        if (group !== null) {
            header(group);
        }
        expect(taskResultConditionGroup()).toBeNull();
    });
});

describe("withTaskResultGroup()", () => {
    const catalog = [{group: "file", fields: []}, {group: "task_result", fields: [{field: "stale"}]}];

    it("puts the run in view last, in place of the group an earlier run left", () => {
        header({group: "task_result", label: "Task run values", fields: [VALUE_FIELD]});

        const merged = withTaskResultGroup(catalog);

        expect(merged.map((group) => group.group)).toEqual(["file", "task_result"]);
        expect(merged[1].fields.map((field) => field.field)).toEqual(["deviation_pct"]);
        expect(catalog[1].fields[0].field).toBe("stale");
    });

    it("drops the group outside a results view", () => {
        expect(withTaskResultGroup(catalog).map((group) => group.group)).toEqual(["file"]);
    });
});

describe("conditionValueLabel()", () => {
    it("names a Result state in the run's words and leaves any other value as it is", () => {
        expect(conditionValueLabel(RESULT_FIELD, "match")).toBe("Abnormal");
        expect(conditionValueLabel(RESULT_FIELD, "unknown")).toBe("unknown");
        expect(conditionValueLabel(RESULT_FIELD, "constructor")).toBe("constructor");
        expect(conditionValueLabel(VALUE_FIELD, "12")).toBe("12");
        expect(conditionValueLabel(null, "12")).toBe("12");
    });

    it("names a stored code, and each code of a value that holds several", () => {
        expect(conditionValueLabel(STATUS_FIELD, "inCinemas")).toBe("In Cinemas");
        expect(conditionValueLabel(KIND_FIELD, "CM HI")).toBe("Complete Main, Hearing Impaired");
        expect(conditionValueLabel(KIND_FIELD, "CM XX")).toBe("CM XX");
    });

    it("reads the packed season and episode as the cell does", () => {
        const meta = {field: "volume_plus_entry"};
        expect(conditionValueLabel(meta, "1005")).toBe("S01E05");
        expect(conditionValueLabel(meta, "1999.001001")).toBe("S01E1001");
        expect(conditionValueLabel(meta, "1999.001")).toBe("S01E1000");
        expect(conditionValueLabel(meta, "anything")).toBe("anything");
    });
});

describe("conditionValueCode()", () => {
    it("turns a typed name into the code its column stores", () => {
        expect(conditionValueCode(STATUS_FIELD, "in cinemas")).toBe("inCinemas");
        expect(conditionValueCode(STATUS_FIELD, "inCinemas")).toBe("inCinemas");
        expect(conditionValueCode(STATUS_FIELD, "rumored")).toBe("rumored");
        expect(conditionValueCode(null, "In Cinemas")).toBe("In Cinemas");
    });

    it("keeps a name two codes share, because it names neither alone", () => {
        expect(conditionValueCode({value_labels: {webRip: "WEBRip", webrip: "WEBRip"}}, "WEBRIP")).toBe("WEBRIP");
    });

    it("packs a typed season and episode", () => {
        const meta = {field: "volume_plus_entry"};
        expect(conditionValueCode(meta, "S01E05")).toBe("1005");
        expect(conditionValueCode(meta, "s01e1001")).toBe("1999.001001");
        expect(conditionValueCode(meta, "S01E1000")).toBe("1999.001");
        expect(conditionValueCode(meta, "2005")).toBe("2005");
    });
});

describe("the suggestions for a field of named codes", () => {
    const suggest = createMediaSuggest({getCatalog: () => [], getLookupData: () => ({})});
    const answer = (/** @type {string[]} */ values) => vi.stubGlobal("fetch", vi.fn(async () => new Response(
        JSON.stringify({ok: true, data: {values, over_limit: false}}), {headers: {"Content-Type": "application/json"}},
    )));

    it("names the codes the library holds", async () => {
        answer(["ended", "inCinemas", "rumored"]);
        expect(await suggest({source: "title", field: "status"}, {...STATUS_FIELD, value_type: "enum"}, "")).toEqual([
            {value: "ended", label: "Ended"},
            {value: "inCinemas", label: "In Cinemas"},
            {value: "rumored", label: "rumored"},
        ]);
    });

    it("tells two codes of one name apart", async () => {
        answer(["dvd", "webRip", "webrip"]);
        const meta = {value_type: "enum", value_labels: {dvd: "DVD", webRip: "WEBRip", webrip: "WEBRip"}};
        expect((await suggest({source: "mediamanager_file", field: "quality_source"}, meta, "")).map((item) => item.label))
            .toEqual(["DVD", "WEBRip (webRip)", "WEBRip (webrip)"]);
    });

    it("lists every code of a field that asks the library for none", async () => {
        const fetch = vi.fn();
        vi.stubGlobal("fetch", fetch);
        const meta = {value_type: "free", value_labels: {nf: "Netflix", cr: "Crunchyroll"}};
        expect(await suggest({source: "release", field: "streaming_service"}, meta, "")).toEqual([
            {value: "nf", label: "Netflix"}, {value: "cr", label: "Crunchyroll"},
        ]);
        expect(fetch).not.toHaveBeenCalled();
    });
});

describe("the suggestions for a recorded value", () => {
    const suggest = createMediaSuggest({getCatalog: () => [], getLookupData: () => ({})});

    it("lists the Result states in the run's words and filters by the word", async () => {
        const rule = {source: "task_result", field: "match"};

        expect(await suggest(rule, RESULT_FIELD, "")).toEqual([
            {value: "match", label: "Abnormal"},
            {value: "related", label: "Season peer"},
            {value: "not_checked", label: "Not checked"},
        ]);
        expect(await suggest(rule, RESULT_FIELD, "season")).toEqual([{value: "related", label: "Season peer"}]);
    });

    it("asks the catalog's distinct values nothing, because they know no run", async () => {
        const fetch = vi.fn();
        vi.stubGlobal("fetch", fetch);

        expect(await suggest({source: "task_result", field: "deviation_pct"}, VALUE_FIELD, "")).toEqual([]);
        expect(fetch).not.toHaveBeenCalled();
    });
});
