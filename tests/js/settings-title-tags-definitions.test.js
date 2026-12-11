/**
 * The Auto Tagging and Safety policies panes: New rule and New policy, their dialogs filled
 * from a row, and each row's menu.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/confirm", () => ({confirmAsk: vi.fn(), confirmDialog: vi.fn()}));
vi.mock("app/title-tag-rule-conditions", () => ({
    bindTitleTagRuleConditions: vi.fn(),
    openTitleTagRuleConditions: vi.fn(),
    showPreview: vi.fn(),
}));

/** @type {any} */ let combobox;
/** @type {any} */ let confirmModule;
/** @type {any} */ let conditions;
/** @type {any} */ let dialogs;
/** @type {any} */ let definitions;
/** @type {any} */ let tokenField;

const TAGS = [
    {id: 7, label: "Anime", color: "style-violet", icon: "fa-star", archived: false},
    {id: 8, label: "Kids", color: "", icon: "", archived: false},
    {id: 9, label: "Retired", color: "", icon: "", archived: true},
];

const RULE_MODAL = `
<div id="ttag-rule-modal" class="modal-backdrop" hidden>
  <h2 id="ttag-rule-modal-title">New Rule</h2>
  <input id="ttag-rule-id"><input id="ttag-rule-name">
  <div id="ttag-rule-assignment"></div><div id="ttag-rule-file-match"></div>
  <div id="ttag-rule-file-extensions"></div>
  <div id="ttag-rule-tags"></div>
  <input type="hidden" id="ttag-rule-enabled-hidden" value="1">
  <input type="checkbox" id="ttag-rule-enabled">
  <div class="inline-status" data-ttag-message></div>
</div>`;

const POLICY_MODAL = `
<div id="ttag-policy-modal" class="modal-backdrop" hidden>
  <h2 id="ttag-policy-modal-title">New Policy</h2>
  <input type="hidden" id="ttag-policy-id" value="">
  <input type="text" id="ttag-policy-name">
  <div id="ttag-policy-type"></div>
  <div id="ttag-policy-tags"></div>
  <input type="hidden" id="ttag-policy-enabled-hidden" value="1">
  <input type="checkbox" id="ttag-policy-enabled" checked>
  <div class="inline-status" data-ttag-message></div>
</div>`;

async function load() {
    vi.resetModules();
    document.body.replaceWith(document.createElement("body"));
    combobox = await import("app/combobox");
    confirmModule = await import("app/confirm");
    conditions = await import("app/title-tag-rule-conditions");
    dialogs = await import("app/settings-title-tags-dialogs");
    definitions = await import("app/settings-title-tags-definitions");
    tokenField = await import("app/token-field");
}

/** The extensions and groups the rule dialog's File Extensions field holds. */
function fileExtensions() {
    return tokenField.getTokenField("ttag-rule-file-extensions")?.getValues();
}

function combo(id, options, value) {
    combobox.createComboBox({container: document.getElementById(id), options: options, selectedValue: value, registryId: id});
}

function row(kind, id, data, options) {
    const attributes = Object.entries(data).map(([key, value]) => `${key}="${value}"`).join(" ");
    return `<table><tbody><tr class="ttag-row" ${attributes}><td>
        <div id="menu-${kind}-${id}" class="ttag-actions-combo" data-ttag-menu="${kind}"
             data-ttag-combo='${JSON.stringify({options: options.map((value) => ({value: value, label: value}))})}'></div>
    </td></tr></tbody></table>`;
}

function page(html) {
    document.body.innerHTML = html;
    if (document.getElementById("ttag-rule-assignment")) {
        combo("ttag-rule-assignment", [{value: "add_only", label: "Add only"}, {value: "maintain", label: "Maintain"}], "add_only");
        combo("ttag-rule-file-match", [{value: "any_file", label: "Any file matches"}, {value: "no_file", label: "No file matches"}], "any_file");
        tokenField.createTokenField(document.getElementById("ttag-rule-file-extensions"), {name: "file_extensions", values: ["@video"]});
    }
    if (document.getElementById("ttag-policy-type")) {
        combo("ttag-policy-type", [{value: "protect_destructive", label: "Block move to trash"}, {value: "block_mutation", label: "Block all file mutations"}], "protect_destructive");
    }
    dialogs.initTitleTagDialogs();
    definitions.initTitleTagDefinitions();
}

function picked(hostId) {
    return Array.from(document.querySelectorAll(`#${hostId} input[type=hidden][name]`), (input) => input.value);
}

beforeEach(async () => {
    await load();
    global.fetch = vi.fn().mockResolvedValue({ok: true, json: () => Promise.resolve({tags: TAGS, columns: [], styles: []})});
    window.htmx = {ajax: vi.fn()};
});

afterEach(() => {
    delete window.htmx;
    vi.clearAllMocks();
});

describe("the rule dialog", () => {
    it("opens New Rule enabled, on the default conditions, with the tags read at open", async () => {
        page(RULE_MODAL + "<button data-ttag-new-rule>New Rule</button>");
        // The rule edited before this one left its own files in the field.
        tokenField.getTokenField("ttag-rule-file-extensions").setValues(["mkv"]);

        document.querySelector("[data-ttag-new-rule]").click();

        expect(document.getElementById("ttag-rule-modal").hidden).toBe(false);
        expect(document.getElementById("ttag-rule-modal-title").textContent).toBe("New Auto Tagging Rule");
        expect(document.getElementById("ttag-rule-enabled").checked).toBe(true);
        expect(document.getElementById("ttag-rule-enabled-hidden").value).toBe("1");
        expect(JSON.parse(conditions.openTitleTagRuleConditions.mock.calls[0][0])[0].field).toBe("kind");
        expect(fileExtensions()).toEqual(["@video"]);
        await vi.waitFor(() => expect(document.querySelector("#ttag-rule-tags .token-field-text")).not.toBeNull());
        expect(global.fetch).toHaveBeenCalledWith("/ui/tags/options", expect.anything());
    });

    /** A rule switched off must not come back on through its dialog. */
    it("fills Edit Rule from the row, a disabled rule included", async () => {
        page(RULE_MODAL + row("rule", 3, {
            "data-ttag-rule-id": "3",
            "data-ttag-rule-name": "Anime titles",
            "data-ttag-rule-enabled": "0",
            "data-ttag-rule-assignment": "maintain",
            "data-ttag-rule-file-match": "no_file",
            "data-ttag-rule-tag-ids": "7,8",
            "data-ttag-rule-conditions": "[]",
        }, ["edit"]));

        combobox.getCombobox("menu-rule-3").setValue("edit");

        await vi.waitFor(() => expect(picked("ttag-rule-tags")).toEqual(["7", "8"]));
        expect(document.getElementById("ttag-rule-modal-title").textContent).toBe("Edit Auto Tagging Rule");
        expect(document.getElementById("ttag-rule-id").value).toBe("3");
        expect(document.getElementById("ttag-rule-name").value).toBe("Anime titles");
        expect(combobox.getCombobox("ttag-rule-assignment").getValue()).toBe("maintain");
        expect(combobox.getCombobox("ttag-rule-file-match").getValue()).toBe("no_file");
        expect(document.getElementById("ttag-rule-enabled").checked).toBe(false);
        expect(document.getElementById("ttag-rule-enabled-hidden").value).toBe("0");
        expect(conditions.openTitleTagRuleConditions).toHaveBeenCalledWith("[]");
    });

    /** A rule keeps the files it looks at, and a rule saved before the field looks at every file. */
    it("fills File Extensions from the row, and leaves it empty for a rule saved before it", async () => {
        const rule = (id, extensions) => row("rule", id, {
            "data-ttag-rule-id": String(id),
            "data-ttag-rule-name": "Rule " + id,
            "data-ttag-rule-enabled": "1",
            "data-ttag-rule-conditions": "[]",
            ...(extensions === null ? {} : {"data-ttag-rule-file-extensions": extensions}),
        }, ["edit"]);
        page(RULE_MODAL + rule(4, "@video, iso") + rule(5, null));

        combobox.getCombobox("menu-rule-4").setValue("edit");
        expect(fileExtensions()).toEqual(["@video", "iso"]);
        combobox.getCombobox("menu-rule-5").setValue("edit");
        expect(fileExtensions()).toEqual([]);
    });

    /** Send to Connections follows the output tags, and the boxes the open dialog shows keep their check marks. */
    it("lists the sends of the rule's tags when it opens, and again with the checked boxes", async () => {
        page(RULE_MODAL.replace("<div id=\"ttag-rule-tags\"></div>", "<div id=\"ttag-rule-tags\"></div><div id=\"ttag-rule-sends\"></div>") + row("rule", 3, {
            "data-ttag-rule-id": "3",
            "data-ttag-rule-name": "Anime titles",
            "data-ttag-rule-enabled": "1",
            "data-ttag-rule-tag-ids": "7,8",
            "data-ttag-rule-conditions": "[]",
        }, ["edit"]));

        combobox.getCombobox("menu-rule-3").setValue("edit");

        await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledWith(
            "GET",
            "/partials/tags/rules/sends?tag_ids%5B%5D=7&tag_ids%5B%5D=8",
            expect.objectContaining({target: document.getElementById("ttag-rule-sends"), swap: "innerHTML"}),
        ));
        document.getElementById("ttag-rule-sends").innerHTML = `<input type="hidden" name="sends_shown" value="1">
            <input type="checkbox" name="sends[]" value="7:1" checked><input type="checkbox" name="sends[]" value="7:2">
            <input type="checkbox" name="sends[]" value="8:1" checked disabled>`;
        window.htmx.ajax.mockClear();

        definitions.loadRuleSends();

        expect(window.htmx.ajax.mock.calls[0][1]).toBe("/partials/tags/rules/sends?tag_ids%5B%5D=7&tag_ids%5B%5D=8&keep=1"
            + "&shown%5B%5D=7%3A1&sends%5B%5D=7%3A1&shown%5B%5D=7%3A2&shown%5B%5D=8%3A1");
    });

    it("says in the footer when the tags could not be read", async () => {
        global.fetch = vi.fn().mockResolvedValue({ok: false, json: () => Promise.resolve({error: "The database is busy."})});
        page(RULE_MODAL + "<button data-ttag-new-rule>New Rule</button>");

        document.querySelector("[data-ttag-new-rule]").click();

        await vi.waitFor(() => expect(document.querySelector("#ttag-rule-modal [data-ttag-message]").textContent).toBe("The database is busy."));
        expect(document.getElementById("ttag-rule-modal").hidden).toBe(false);
    });
});

describe("the rule menu", () => {
    const RULE = {"data-ttag-rule-id": "3", "data-ttag-rule-name": "Anime titles"};

    it("opens the rule's preview in a dialog, and puts nothing in the table", () => {
        page(row("rule", 3, RULE, ["preview"]) + '<div id="ctx-dialog-anchor"></div>');
        const rows = document.querySelectorAll("tr").length;

        combobox.getCombobox("menu-rule-3").setValue("preview");

        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/partials/tags/rules/preview?id=3", {target: "#ctx-dialog-anchor", swap: "innerHTML"});
        expect(document.querySelectorAll("tr")).toHaveLength(rows);
    });

    it("runs a rule into the pane once confirmed, and not when declined", async () => {
        page(row("rule", 3, RULE, ["run"]));
        confirmModule.confirmDialog.mockResolvedValueOnce(false).mockResolvedValueOnce(true);

        combobox.getCombobox("menu-rule-3").setValue("run");
        await vi.waitFor(() => expect(confirmModule.confirmDialog).toHaveBeenCalledTimes(1));
        await Promise.resolve();
        expect(window.htmx.ajax).not.toHaveBeenCalled();

        combobox.getCombobox("menu-rule-3").setValue("run");
        await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/rules/run", expect.objectContaining({
            target: "#ttag-pane",
            values: expect.objectContaining({id: "3"}),
        })));
    });

    it("deletes a rule once confirmed as a danger", async () => {
        page(row("rule", 3, RULE, ["delete"]));
        confirmModule.confirmDialog.mockResolvedValue(true);

        combobox.getCombobox("menu-rule-3").setValue("delete");

        await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/rules/delete", expect.objectContaining({
            values: expect.objectContaining({id: "3"}),
        })));
        expect(confirmModule.confirmDialog).toHaveBeenCalledWith(expect.objectContaining({variant: "danger"}));
    });

    it("empties the rule dialog's Preview Matches on its Close and hides its band", () => {
        page('<div class="ttag-rule-preview-row"><div id="ttag-rule-preview" class="ttag-row-slot"><div class="ttag-preview">'
            + '<button data-ttag-preview-close>Close</button></div></div></div>');

        document.querySelector("[data-ttag-preview-close]").click();

        expect(document.querySelector(".ttag-row-slot").children).toHaveLength(0);
        expect(document.querySelector(".ttag-rule-preview-row").hidden).toBe(true);
    });
});

describe("the policy dialog and menu", () => {
    it("opens New Policy enabled and empty", async () => {
        page(POLICY_MODAL + "<button data-ttag-new-policy>New Policy</button>");

        document.querySelector("[data-ttag-new-policy]").click();

        expect(document.getElementById("ttag-policy-modal").hidden).toBe(false);
        expect(document.getElementById("ttag-policy-modal-title").textContent).toBe("New Safety Policy");
        expect(document.getElementById("ttag-policy-id").value).toBe("");
        expect(document.getElementById("ttag-policy-enabled").checked).toBe(true);
    });

    it("fills Edit Policy from the row, its effect, tags and a disabled state", async () => {
        page(POLICY_MODAL + row("policy", 5, {
            "data-ttag-policy-id": "5",
            "data-ttag-policy-name": "Protect favorites",
            "data-ttag-policy-type": "block_mutation",
            "data-ttag-policy-enabled": "0",
            "data-ttag-policy-tag-ids": "8",
        }, ["edit"]));

        combobox.getCombobox("menu-policy-5").setValue("edit");

        await vi.waitFor(() => expect(picked("ttag-policy-tags")).toEqual(["8"]));
        expect(document.getElementById("ttag-policy-modal-title").textContent).toBe("Edit Safety Policy");
        expect(document.getElementById("ttag-policy-name").value).toBe("Protect favorites");
        expect(combobox.getCombobox("ttag-policy-type").getValue()).toBe("block_mutation");
        expect(document.getElementById("ttag-policy-enabled").checked).toBe(false);
        expect(document.getElementById("ttag-policy-enabled-hidden").value).toBe("0");
    });

    it("deletes a policy once confirmed", async () => {
        page(row("policy", 5, {"data-ttag-policy-id": "5", "data-ttag-policy-name": "Protect favorites"}, ["delete"]));
        confirmModule.confirmDialog.mockResolvedValue(true);

        combobox.getCombobox("menu-policy-5").setValue("delete");

        await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/policies/delete", expect.objectContaining({
            values: expect.objectContaining({id: "5"}),
        })));
    });

    it("ignores an action the policy menu does not own", async () => {
        page(POLICY_MODAL + row("policy", 5, {"data-ttag-policy-id": "5"}, ["archive"]));

        combobox.getCombobox("menu-policy-5").setValue("archive");
        await Promise.resolve();

        expect(window.htmx.ajax).not.toHaveBeenCalled();
        expect(confirmModule.confirmDialog).not.toHaveBeenCalled();
        expect(document.getElementById("ttag-policy-modal").hidden).toBe(true);
    });
});

describe("the preview of a starter the page added", () => {
    /** @param {string|null} header */
    function settle(header) {
        const xhr = new XMLHttpRequest();
        vi.spyOn(xhr, "getResponseHeader").mockImplementation((name) => (name === "X-Ttag-Starter-Rule" ? header : null));
        // The pane, the nav, and the cards of one answer each settle.
        for (let part = 0; part < 3; part++) {
            document.body.dispatchEvent(new CustomEvent("htmx:afterSettle", {detail: {xhr}, bubbles: true}));
        }
    }

    it("opens the added rule's preview dialog once, however many parts of the answer settle", () => {
        page('<table><tbody><tr data-ttag-rule-id="4"><td></td></tr></tbody></table><div id="ctx-dialog-anchor"></div>');

        settle("4");

        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/partials/tags/rules/preview?id=4", {target: "#ctx-dialog-anchor", swap: "innerHTML"});
        expect(document.querySelectorAll("tr")).toHaveLength(1);
    });

    it("opens nothing for an answer that added no rule", () => {
        page('<div id="ctx-dialog-anchor"></div>');

        settle(null);
        settle("");

        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });
});

describe("running a rule from beside Not run yet", () => {
    const NEVER_RAN = '<td><button type="button" data-ttag-run-now>Run Now</button></td>';

    it("runs a rule that is on once confirmed", async () => {
        page(row("rule", 3, {"data-ttag-rule-id": "3", "data-ttag-rule-name": "Anime titles", "data-ttag-rule-enabled": "1"}, ["run"])
            .replace("</tr>", NEVER_RAN + "</tr>"));
        confirmModule.confirmDialog.mockResolvedValue(true);

        document.querySelector("[data-ttag-run-now]").click();

        await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/rules/run", expect.objectContaining({
            values: expect.objectContaining({id: "3"}),
        })));
        expect(window.htmx.ajax.mock.calls[0][2].values.enable).toBeUndefined();
        expect(confirmModule.confirmDialog).toHaveBeenCalledWith(expect.objectContaining({okLabel: "Run Now"}));
    });

    it("turns a rule that is off on and runs it, once the person confirms both", async () => {
        page(row("rule", 3, {"data-ttag-rule-id": "3", "data-ttag-rule-name": "Anime titles", "data-ttag-rule-enabled": "0"}, ["run"])
            .replace("</tr>", NEVER_RAN + "</tr>"));
        confirmModule.confirmDialog.mockResolvedValue(true);

        document.querySelector("[data-ttag-run-now]").click();

        await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/rules/run", expect.objectContaining({
            values: expect.objectContaining({id: "3", enable: "1"}),
        })));
        expect(confirmModule.confirmDialog).toHaveBeenCalledWith(expect.objectContaining({title: "Turn On and Run Rule", okLabel: "Turn On and Run"}));
    });
});

describe("Enable All and Disable All", () => {
    const BUTTONS = '<div id="ttag-pane-state"><input type="hidden" name="view" value="rules"></div>'
        + '<input id="ttag-pane-search" name="q" value="anime">'
        + '<button data-ttag-rules-all="1">Enable All</button><button data-ttag-rules-all="0">Disable All</button>';

    it("asks before turning every rule the search matches on", async () => {
        page(BUTTONS);
        confirmModule.confirmDialog.mockResolvedValueOnce(false).mockResolvedValueOnce(true);

        document.querySelector('[data-ttag-rules-all="1"]').click();
        await vi.waitFor(() => expect(confirmModule.confirmDialog).toHaveBeenCalledTimes(1));
        await Promise.resolve();
        expect(window.htmx.ajax).not.toHaveBeenCalled();
        expect(confirmModule.confirmDialog.mock.calls[0][0].message).toContain("“anime”");

        document.querySelector('[data-ttag-rules-all="1"]').click();
        await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/rules/enabled", expect.objectContaining({
            target: "#ttag-pane",
            values: expect.objectContaining({enabled: "1", q: "anime", view: "rules"}),
        })));
    });

    it("says how many rules the search turns on and how many send their tags", async () => {
        page(BUTTONS);
        const message = "This turns on 30 rules that match “anime”. 4 of them send their tags to Sonarr or Radarr.";
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, data: {rules: 30, sending: 4, message: message}})}));
        confirmModule.confirmDialog.mockResolvedValueOnce(true);

        document.querySelector('[data-ttag-rules-all="1"]').click();

        await vi.waitFor(() => expect(confirmModule.confirmDialog).toHaveBeenCalledTimes(1));
        expect(confirmModule.confirmDialog.mock.calls[0][0].message).toBe(message);
        expect(String(global.fetch.mock.calls[0][0])).toBe("/ui/tags/rules/enable-summary?q=anime");
        await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/rules/enabled", expect.anything()));
    });

    it("asks nothing when every rule the search shows is on already", async () => {
        page(BUTTONS);
        global.fetch = vi.fn(() => Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, data: {rules: 0, sending: 0, message: "Every rule that matches “anime” is on already."}})}));

        document.querySelector('[data-ttag-rules-all="1"]').click();

        await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/rules/enabled", expect.anything()));
        expect(confirmModule.confirmDialog).not.toHaveBeenCalled();
    });

    it("turns every rule off at once", async () => {
        page(BUTTONS);

        document.querySelector('[data-ttag-rules-all="0"]').click();

        await vi.waitFor(() => expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/rules/enabled", expect.objectContaining({
            values: expect.objectContaining({enabled: "0"}),
        })));
        expect(confirmModule.confirmDialog).not.toHaveBeenCalled();
    });
});

describe("Start From", () => {
    it("shows a starter's missing tag as one Save makes, and asks the server to make nothing", async () => {
        page(RULE_MODAL + '<p id="ttag-rule-new-tag" hidden></p>');
        global.fetch = vi.fn((url) => Promise.resolve({
            ok: true,
            status: 200,
            json: () => Promise.resolve(String(url).includes("/starters/fields")
                ? {ok: true, data: {name: "Commentary Track", assignment_mode: "maintain", file_match_mode: "any_file", file_extensions: "@video, @audio",
                    conditions: [{source: "audio", field: "title", operator: "contains", values: ["commentary"]}],
                    tag_id: 0, tag: {label: "Commentary", color: "style-sky", icon: "fa-comment"}}}
                : {tags: TAGS, columns: [], styles: []}),
        }));

        tokenField.getTokenField("ttag-rule-file-extensions").setValues([]);
        await definitions.applyStarter("commentary-track");

        expect(fileExtensions()).toEqual(["@video", "@audio"]);
        expect(picked("ttag-rule-tags")).toEqual(["-1"]);
        expect(document.querySelector("#ttag-rule-tags .token-field-label")?.textContent).toBe("Commentary");
        expect(document.getElementById("ttag-rule-new-tag").hidden).toBe(false);
        expect(document.getElementById("ttag-rule-new-tag").textContent).toContain("Commentary");
        expect(global.fetch.mock.calls.map(([url]) => String(url)).filter((url) => !url.includes("/starters/fields") && !url.includes("/ui/tags/options"))).toEqual([]);
    });

    it("picks a tag the library has by its id", async () => {
        page(RULE_MODAL + '<p id="ttag-rule-new-tag" hidden></p>');
        global.fetch = vi.fn((url) => Promise.resolve({
            ok: true,
            status: 200,
            json: () => Promise.resolve(String(url).includes("/starters/fields")
                ? {ok: true, data: {name: "Anime", assignment_mode: "maintain", file_match_mode: "any_file", conditions: [], tag_id: 7,
                    tag: {label: "Anime", color: "", icon: ""}}}
                : {tags: TAGS, columns: [], styles: []}),
        }));

        await definitions.applyStarter("anime-by-folder");

        expect(fileExtensions()).toEqual([]);
        expect(picked("ttag-rule-tags")).toEqual(["7"]);
        expect(document.getElementById("ttag-rule-new-tag").hidden).toBe(true);
    });

    it("offers an archived tag by its id, says Save brings it back, and drops it on Empty Rule", async () => {
        page(RULE_MODAL + '<p id="ttag-rule-new-tag" hidden></p>');
        global.fetch = vi.fn((url) => Promise.resolve({
            ok: true,
            status: 200,
            json: () => Promise.resolve(String(url).includes("/starters/fields")
                ? {ok: true, data: {name: "Retired", assignment_mode: "maintain", file_match_mode: "any_file", conditions: [], tag_id: 9,
                    tag_archived: true, tag: {label: "Retired", color: "", icon: ""}}}
                : {tags: TAGS, columns: [], styles: []}),
        }));

        await definitions.applyStarter("retired");

        expect(picked("ttag-rule-tags")).toEqual(["9"]);
        expect(document.querySelector("#ttag-rule-tags .token-field-label")?.textContent).toBe("Retired");
        expect(document.getElementById("ttag-rule-new-tag").hidden).toBe(false);
        expect(document.getElementById("ttag-rule-new-tag").textContent).toBe("Retired is archived. Save Rule brings it back.");

        await definitions.applyStarter("");

        expect(picked("ttag-rule-tags")).toEqual([]);
        expect(document.getElementById("ttag-rule-new-tag").hidden).toBe(true);
    });

    it("clears the starter picked in New Rule when Edit Rule opens, so an edit posts none", async () => {
        page(RULE_MODAL.replace('<div id="ttag-rule-tags"></div>', '<div id="ttag-rule-starter"></div><div id="ttag-rule-tags"></div>') + row("rule", 3, {
            "data-ttag-rule-id": "3",
            "data-ttag-rule-name": "Retired titles",
            "data-ttag-rule-tag-ids": "9",
            "data-ttag-rule-conditions": "[]",
        }, ["edit"]));
        combo("ttag-rule-starter", [{value: "", label: "Empty Rule"}, {value: "retired", label: "Retired"}], "retired");

        combobox.getCombobox("menu-rule-3").setValue("edit");

        await vi.waitFor(() => expect(picked("ttag-rule-tags")).toEqual(["9"]));
        expect(combobox.getCombobox("ttag-rule-starter").getValue()).toBe("");
        // A rule keeps a tag archived since, which shows by its name and is not offered to pick.
        expect(document.querySelector("#ttag-rule-tags .token-field-label")?.textContent).toBe("Retired");
    });

    it("says in Edit Rule that an output tag is archived, and stops saying it once the tag is taken off", async () => {
        page(RULE_MODAL.replace('<div id="ttag-rule-tags"></div>', '<div id="ttag-rule-tags"></div><p id="ttag-rule-new-tag" hidden></p>') + row("rule", 4, {
            "data-ttag-rule-id": "4",
            "data-ttag-rule-name": "Retired titles",
            "data-ttag-rule-tag-ids": "7,9",
            "data-ttag-rule-conditions": "[]",
        }, ["edit"]));
        combobox.getCombobox("menu-rule-4").setValue("edit");

        await vi.waitFor(() => expect(picked("ttag-rule-tags")).toEqual(["7", "9"]));
        const note = /** @type {HTMLElement} */ (document.getElementById("ttag-rule-new-tag"));
        expect(note.hidden).toBe(false);
        expect(note.textContent).toBe("Retired is archived, so this rule gives it to no title until you restore the tag from the Archived list on the Title Tags page.");

        const retired = Array.from(document.querySelectorAll("#ttag-rule-tags .token-field-token"))
            .find((token) => token.querySelector(".token-field-label")?.textContent === "Retired");
        /** @type {HTMLElement} */ (retired?.querySelector(".token-field-remove")).click();

        await vi.waitFor(() => expect(note.hidden).toBe(true));
    });

    /** The starter fields each request answers with, by the starter id it posts. */
    const STARTERS = {
        "commentary-track": {name: "Commentary Track", assignment_mode: "maintain", file_match_mode: "any_file",
            conditions: [{source: "audio", field: "title", operator: "contains", values: ["commentary"]}],
            tag_id: 0, tag: {label: "Commentary", color: "style-sky", icon: "fa-comment"}},
        "anime-by-folder": {name: "Anime", assignment_mode: "maintain", file_match_mode: "any_file", conditions: [], tag_id: 7,
            tag: {label: "Anime", color: "", icon: ""}},
    };

    /**
     * Answers each starter request only when the test releases it, so two picks can answer in
     * either order.
     * @returns {Record<string, () => void>} a release for each starter asked for
     */
    function heldStarters() {
        /** @type {Record<string, () => void>} */
        const releases = {};
        global.fetch = vi.fn((url, init) => {
            if (!String(url).includes("/starters/fields")) {
                return Promise.resolve({ok: true, status: 200, json: () => Promise.resolve({tags: TAGS, columns: [], styles: []})});
            }
            const body = init?.body;
            const id = String(body instanceof FormData || body instanceof URLSearchParams ? body.get("id") || "" : "");
            return new Promise((resolve) => {
                releases[id] = () => resolve({ok: true, status: 200, json: () => Promise.resolve({ok: true, data: STARTERS[id]})});
            });
        });

        return releases;
    }

    it("drops the tag Save would make when Empty Rule follows a starter", async () => {
        page(RULE_MODAL + '<p id="ttag-rule-new-tag" hidden></p>');
        const releases = heldStarters();
        const picking = definitions.applyStarter("commentary-track");
        await vi.waitFor(() => expect(releases["commentary-track"]).toBeTypeOf("function"));
        releases["commentary-track"]();
        await picking;
        expect(picked("ttag-rule-tags")).toEqual(["-1"]);

        await definitions.applyStarter("");

        expect(picked("ttag-rule-tags")).toEqual([]);
        expect(document.getElementById("ttag-rule-new-tag").hidden).toBe(true);
    });

    it("fills the dialog from the starter picked last, whichever answer comes last", async () => {
        page(RULE_MODAL + '<p id="ttag-rule-new-tag" hidden></p>');
        const releases = heldStarters();
        const first = definitions.applyStarter("commentary-track");
        const second = definitions.applyStarter("anime-by-folder");
        await vi.waitFor(() => expect(Object.keys(releases).sort()).toEqual(["anime-by-folder", "commentary-track"]));
        releases["anime-by-folder"]();
        await second;
        releases["commentary-track"]();
        await first;

        expect(document.getElementById("ttag-rule-name").value).toBe("Anime");
        expect(picked("ttag-rule-tags")).toEqual(["7"]);
        expect(document.getElementById("ttag-rule-new-tag").hidden).toBe(true);
    });

    it("leaves a dialog opened since alone when a starter answers late", async () => {
        page(RULE_MODAL + '<p id="ttag-rule-new-tag" hidden></p>' + row("rule", 3, {
            "data-ttag-rule-id": "3",
            "data-ttag-rule-name": "Kids shows",
            "data-ttag-rule-enabled": "1",
            "data-ttag-rule-tag-ids": "8",
            "data-ttag-rule-assignment": "add_only",
            "data-ttag-rule-file-match": "any_file",
        }, ["edit"]));
        const releases = heldStarters();
        const picking = definitions.applyStarter("commentary-track");
        await vi.waitFor(() => expect(releases["commentary-track"]).toBeTypeOf("function"));
        await definitions.openRuleDialog(/** @type {HTMLElement} */ (document.querySelector("tr[data-ttag-rule-id]")));
        releases["commentary-track"]();
        await picking;

        expect(document.getElementById("ttag-rule-name").value).toBe("Kids shows");
        expect(picked("ttag-rule-tags")).toEqual(["8"]);
        expect(document.getElementById("ttag-rule-new-tag").hidden).toBe(true);
    });
});

describe("Send to Connections for a tag the save makes", () => {
    const SENDS = "<div id=\"ttag-rule-tags\"></div><div id=\"ttag-rule-sends\"></div>";

    /** Start From 4K, whose tag 4K the library lacks. */
    function starter4k() {
        global.fetch = vi.fn((url) => Promise.resolve({
            ok: true,
            status: 200,
            json: () => Promise.resolve(String(url).includes("/starters/fields")
                ? {ok: true, data: {name: "4K", assignment_mode: "maintain", file_match_mode: "any_file", conditions: [],
                    tag_id: 0, tag: {label: "4K", color: "", icon: ""}}}
                : {tags: TAGS, columns: [], styles: []}),
        }));
    }

    /** The query of the last request for the list. */
    function lastSendsQuery() {
        const calls = window.htmx.ajax.mock.calls.filter((call) => String(call[1]).startsWith("/partials/tags/rules/sends?"));
        return new URLSearchParams(String(calls[calls.length - 1][1]).split("?")[1]);
    }

    /**
     * Types into Output Tags and picks the tag the menu offers, as a person adds a tag by hand.
     * @param {string} text
     */
    async function typeTag(text) {
        const input = /** @type {HTMLInputElement} */ (document.querySelector("#ttag-rule-tags .token-field-text"));
        input.value = text;
        input.focus();
        input.dispatchEvent(new Event("input", {bubbles: true}));
        await new Promise((resolve) => {
            setTimeout(resolve, 250);
        });
        input.dispatchEvent(new KeyboardEvent("keydown", {key: "Enter", bubbles: true, cancelable: true}));
    }

    it("lists the sends of a starter's new tag by its name", async () => {
        page(RULE_MODAL.replace("<div id=\"ttag-rule-tags\"></div>", SENDS) + '<p id="ttag-rule-new-tag" hidden></p>');
        starter4k();

        await definitions.applyStarter("4k");

        expect(lastSendsQuery().getAll("tag_ids[]")).toEqual(["-1"]);
        expect(lastSendsQuery().get("new_tag")).toBe("4K");
    });

    it("lists a tag typed by hand beside the new tag, and drops the new tag once it is taken off", async () => {
        page(RULE_MODAL.replace("<div id=\"ttag-rule-tags\"></div>", SENDS) + '<p id="ttag-rule-new-tag" hidden></p>');
        starter4k();
        await definitions.applyStarter("4k");

        await typeTag("Ani");

        await vi.waitFor(() => expect(lastSendsQuery().getAll("tag_ids[]")).toEqual(["-1", "7"]));
        expect(lastSendsQuery().get("new_tag")).toBe("4K");

        dialogs.pickerOn("ttag-rule-tags").setSelected([7]);
        definitions.loadRuleSends();

        expect(lastSendsQuery().getAll("tag_ids[]")).toEqual(["7"]);
        expect(lastSendsQuery().has("new_tag")).toBe(false);
    });

    it("names no new tag once Empty Rule drops the starter's tag", async () => {
        page(RULE_MODAL.replace("<div id=\"ttag-rule-tags\"></div>", SENDS) + '<p id="ttag-rule-new-tag" hidden></p>');
        starter4k();
        await definitions.applyStarter("4k");

        await definitions.applyStarter("");

        expect(lastSendsQuery().getAll("tag_ids[]")).toEqual([]);
        expect(lastSendsQuery().has("new_tag")).toBe(false);
    });
});
