import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {
    bindTitleTagRuleConditions,
    openTitleTagRuleConditions,
    previewTitleTagRuleMatches,
    showPreview,
    toggleTitleTagRuleConditionView,
    validateTitleTagRuleConditions,
} from "app/title-tag-rule-conditions";

const catalog = [{
    group: "title",
    label: "Title",
    fields: [
        {field: "kind", label: "Kind", value_type: "static_enum", static_values: ["movie", "show"], operators: ["eq"]},
        {field: "title_tags", label: "Title tags", value_type: "id_map", lookup_type: "title_tags", operators: ["eq"]},
    ],
}];

const seed = [{
    id: "rule_1",
    source: "title",
    field: "kind",
    operator: "eq",
    values: ["movie"],
    connector: "and",
    enabled: true,
}];

beforeEach(() => {
    document.body.innerHTML = `
        <script type="application/json" id="ttag-filter-vocabulary">${JSON.stringify({
            catalog,
            lookupData: {title_tags: [{id: "stable-key", name: "Stable tag"}]},
        })}</script>
        <div id="ttag-rule-modal">
            <form id="ttag-rule-form">
                <input type="hidden" name="_csrf" value="preview-token">
                <input type="hidden" name="file_match_mode" value="every_file">
                <div class="ttag-rule-sentence"><input type="hidden" name="file_extensions" value="@video, iso"></div>
                <input type="text" name="name" value="A rule">
                <div id="ttag-rule-conditions-builder">
                    <div id="ttag-rule-conditions-rows" class="condition-rows shared-builder-rows"></div>
                </div>
                <textarea id="ttag-rule-conditions" name="conditions_json" hidden></textarea>
            </form>
            <button id="ttag-rule-json-toggle" type="button"></button>
            <p id="ttag-rule-result-summary">Preview Matches counts the titles this rule tags, and saves nothing.</p>
            <button id="ttag-rule-preview-matches" type="button"></button>
            <div class="ttag-rule-preview-row" hidden><div id="ttag-rule-preview"></div></div>
            <div data-ttag-message></div>
        </div>`;
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe("title-tag rule condition host", () => {
    it("keeps a rule unsaved while a typed library is the name of none", () => {
        const vocabulary = {
            catalog: [{group: "file", label: "File", fields: [{field: "library_id", label: "Library", value_type: "id_map", lookup_type: "libraries", operators: ["eq"]}]}],
            lookupData: {libraries: [{id: 1, name: "Movies"}, {id: 2, name: "1984"}]},
        };
        document.getElementById("ttag-filter-vocabulary").textContent = JSON.stringify(vocabulary);
        openTitleTagRuleConditions(JSON.stringify([{...seed[0], source: "file", field: "library_id", values: ["1"]}]));
        const text = document.querySelector("#ttag-rule-conditions-rows .token-field-text");

        text.value = "2";
        expect(validateTitleTagRuleConditions()).toBe(false);
        expect(JSON.parse(document.getElementById("ttag-rule-conditions").value)[0].values).toEqual(["1"]);

        document.querySelector("#ttag-rule-conditions-rows .token-field-text").value = "1984";
        expect(validateTitleTagRuleConditions()).toBe(true);
        expect(JSON.parse(document.getElementById("ttag-rule-conditions").value)[0].values).toEqual(["1", "2"]);
    });

    it("serializes every row-buffer change into the posted textarea", () => {
        openTitleTagRuleConditions(JSON.stringify(seed));
        document.querySelector(".shared-builder-row-add")?.dispatchEvent(new MouseEvent("click", {bubbles: true}));

        expect(JSON.parse(document.getElementById("ttag-rule-conditions").value)).toHaveLength(2);
    });

    it("stays in JSON view and reports invalid source text", () => {
        openTitleTagRuleConditions(JSON.stringify(seed));
        expect(toggleTitleTagRuleConditionView()).toBe(true);
        document.getElementById("ttag-rule-conditions").value = "{not valid";

        expect(toggleTitleTagRuleConditionView()).toBe(false);
        expect(document.getElementById("ttag-rule-conditions").hidden).toBe(false);
        expect(document.getElementById("ttag-rule-conditions-builder").hidden).toBe(true);
        expect(document.querySelector("[data-ttag-message]").textContent).not.toBe("");
    });

    it("normalizes JSON edits and round-trips them back through the row view", () => {
        openTitleTagRuleConditions(JSON.stringify(seed));
        toggleTitleTagRuleConditionView();
        document.getElementById("ttag-rule-conditions").value = JSON.stringify([
            {...seed[0], connector: "or"},
            {
                source: "title",
                field: "title_tags",
                operator: "eq",
                value: "stable-key",
                enabled: true,
            },
        ]);

        expect(toggleTitleTagRuleConditionView()).toBe(true);
        expect(document.querySelectorAll(".condition-row")).toHaveLength(2);
        toggleTitleTagRuleConditionView();
        const roundTripped = JSON.parse(document.getElementById("ttag-rule-conditions").value);
        expect(roundTripped[0].connector).toBe("or");
        expect(roundTripped[1].values).toEqual(["stable-key"]);
    });

    it("rejects submit validation while JSON source is malformed", () => {
        openTitleTagRuleConditions(JSON.stringify(seed));
        toggleTitleTagRuleConditionView();
        document.getElementById("ttag-rule-conditions").value = "not-json";

        expect(validateTitleTagRuleConditions()).toBe(false);
    });

    it("rejects field operands because this host has no comparison capability", () => {
        openTitleTagRuleConditions(JSON.stringify(seed));
        toggleTitleTagRuleConditionView();
        document.getElementById("ttag-rule-conditions").value = JSON.stringify([{
            ...seed[0],
            compare_to: {source: "title", field: "kind"},
            values: [],
        }]);

        expect(toggleTitleTagRuleConditionView()).toBe(false);
        expect(document.querySelector("[data-ttag-message]").textContent).toContain("only in the filter presets of the Media Table");
    });

    it("posts the current buffer and file mode, then renders the match count", async () => {
        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            text: async () => '<div class="ttag-preview"><div class="ttag-preview-head"><strong>2 titles match</strong></div></div>',
        });
        vi.stubGlobal("fetch", fetchMock);
        openTitleTagRuleConditions(JSON.stringify(seed));
        bindTitleTagRuleConditions();

        document.getElementById("ttag-rule-preview-matches").click();
        expect(document.getElementById("ttag-rule-result-summary").textContent).toBe("Checking matches...");
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledOnce());
        await vi.waitFor(() => expect(document.getElementById("ttag-rule-result-summary").textContent).toBe("2 titles match"));

        const request = fetchMock.mock.calls[0][1];
        expect(JSON.parse(request.body.get("conditions_json"))).toEqual(seed);
        expect(request.body.get("file_match_mode")).toBe("every_file");
        expect(request.body.get("file_extensions")).toBe("@video, iso");
        // The count stands in the result bar, so the footer keeps its line for what goes wrong.
        expect(document.querySelector("[data-ttag-message]").textContent).toBe("");
        expect(/** @type {HTMLElement} */ (document.querySelector(".ttag-rule-preview-row")).hidden).toBe(false);
    });

    it("says a count is from before a change, and starts over when the preview clears", async () => {
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue({
            ok: true,
            text: async () => '<div class="ttag-preview"><div class="ttag-preview-head"><strong>2 titles match</strong></div></div>',
        }));
        openTitleTagRuleConditions(JSON.stringify(seed));
        bindTitleTagRuleConditions();
        const summary = /** @type {HTMLElement} */ (document.getElementById("ttag-rule-result-summary"));
        const extensions = /** @type {HTMLInputElement} */ (document.querySelector("[name=file_extensions]"));

        // The name does not change the count.
        expect(await previewTitleTagRuleMatches()).toBe(true);
        document.querySelector("[name=name]")?.dispatchEvent(new Event("input", {bubbles: true}));
        expect(summary.textContent).toBe("2 titles match");
        showPreview(null);

        // A change before the first count leaves the prompt alone.
        extensions.dispatchEvent(new Event("change", {bubbles: true}));
        expect(summary.textContent).toBe("Preview Matches counts the titles this rule tags, and saves nothing.");

        expect(await previewTitleTagRuleMatches()).toBe(true);
        extensions.dispatchEvent(new Event("change", {bubbles: true}));
        expect(summary.textContent).toBe("2 titles match before the last change. Press Preview Matches to count again.");
        extensions.dispatchEvent(new Event("input", {bubbles: true}));
        expect(summary.textContent).toBe("2 titles match before the last change. Press Preview Matches to count again.");

        showPreview(null);
        expect(summary.textContent).toBe("Preview Matches counts the titles this rule tags, and saves nothing.");
    });

    it("does not request a preview when JSON source is invalid", async () => {
        const fetchMock = vi.fn();
        vi.stubGlobal("fetch", fetchMock);
        openTitleTagRuleConditions(JSON.stringify(seed));
        toggleTitleTagRuleConditionView();
        document.getElementById("ttag-rule-conditions").value = "not-json";

        expect(await previewTitleTagRuleMatches()).toBe(false);
        expect(fetchMock).not.toHaveBeenCalled();
        const message = /** @type {HTMLElement} */ (document.querySelector("[data-ttag-message]"));
        expect(message.className).toBe("inline-status inline-status--error");
        expect(message.textContent).not.toBe("");
    });
});
