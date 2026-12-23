import {afterEach, describe, expect, it, vi} from "vitest";
import {createTaskOptionsEditor} from "app/task-options-editor";
import {getCombobox} from "app/combobox";
import {getTokenField} from "app/token-field";
import {requestJson} from "app/json-request";
import {hasOpenLayer, resetEscapeLayersForTests} from "app/escape-layers";
import {installActionDelegation} from "app/actions";
import {clearValueCatalogCache} from "app/value-catalogs";

installActionDelegation();

vi.mock("app/json-request", () => ({requestJson: vi.fn()}));

const definition = {
    key: "example", label: "Example", default_options: {quality: 18, mode: "safe", languages: ["en"]},
    options_schema: [
        {key: "name", type: "text", label: "Output name", required: true},
        {key: "quality", type: "number", label: "Quality"},
        {key: "enabled", type: "checkbox", label: "Enable output"},
        {key: "mode", type: "select", label: "Output mode", options: ["safe", "fast"]},
        {key: "languages", type: "ordered-list", label: "Language order"},
        {key: "extensions", type: "tag-input", label: "File extensions"},
        {key: "destination", type: "folder", label: "Output folder"},
    ],
};
const mounts = [];

function mount(def = definition, options = {}) {
    const host = document.createElement("div");
    document.body.appendChild(host);
    const editor = createTaskOptionsEditor(host, def, options);
    mounts.push(editor);
    editor.render();
    return editor;
}

const field = (editor, key) => editor.fields.querySelector(`[data-option-key="${key}"]`);
function edit(editor, key, value) {
    const input = field(editor, key);
    input.value = value;
    input.dispatchEvent(new Event("input", {bubbles: true}));
}

afterEach(() => {
    mounts.splice(0).forEach((editor) => editor.destroy());
    document.body.innerHTML = "";
    delete window.htmx;
    vi.clearAllMocks();
    requestJson.mockReset();
    resetEscapeLayersForTests();
});

describe("mounted task options", () => {
    it("collects every field type and checks required values without a picker or selection", () => {
        const editor = mount();
        expect(editor.isValid()).toBe(false);
        edit(editor, "name", "Output");
        edit(editor, "destination", "/archive");
        getCombobox(field(editor, "mode").id).setValue("fast");
        field(editor, "enabled").checked = true;
        getTokenField(field(editor, "languages").id).setValues(["ja", "en"]);
        getTokenField(field(editor, "extensions").id).setValues(["mkv"]);
        expect(editor.isValid()).toBe(true);
        expect(editor.collect()).toEqual({name: "Output", quality: 18, enabled: true, mode: "fast",
            languages: ["ja", "en"], extensions: ["mkv"], destination: "/archive"});
        expect(field(editor, "destination").closest("[data-directory-control]").querySelector("[data-directory-picker]").hidden).toBe(false);
    });

    it("keeps widgets, labels, dirty markers and resets independent between two editors", () => {
        const first = mount();
        const second = mount();
        const ids = [...document.querySelectorAll("[id]")].map((el) => el.id);
        expect(new Set(ids).size).toBe(ids.length);
        document.querySelectorAll("label[for]").forEach((label) => {
            expect(document.getElementById(label.htmlFor)).not.toBeNull();
        });
        edit(first, "quality", "24");
        getCombobox(field(first, "mode").id).setValue("fast");
        const marker = (editor, key) => editor.fields.querySelector(`[data-reset-key="${key}"]`);
        expect(marker(first, "quality").hidden).toBe(false);
        expect(marker(second, "quality").hidden).toBe(true);
        expect(second.collect().mode).toBe("safe");
        marker(first, "quality").click();
        marker(first, "mode").click();
        expect(first.collect().quality).toBe(18);
        expect(first.collect().mode).toBe("safe");
        first.destroy();
        getCombobox(field(second, "mode").id).setValue("fast");
        expect(second.collect().mode).toBe("fast");
    });

    it("releases replaced widget instances and binds the next render", () => {
        const editor = mount();
        const old = getCombobox(field(editor, "mode").id);
        const destroy = vi.spyOn(old, "destroy");
        editor.render({quality: 22, mode: "fast", name: "Ready"});
        expect(destroy).toHaveBeenCalledOnce();
        expect(editor.collect().mode).toBe("fast");
        expect(editor.isValid()).toBe(true);
        edit(editor, "name", "");
        expect(editor.isValid()).toBe(false);
    });

    it("disposes its retained widgets after its host is detached", () => {
        const editor = mount();
        const combo = getCombobox(field(editor, "mode").id);
        const tokens = getTokenField(field(editor, "languages").id);
        const comboDestroy = vi.spyOn(combo, "destroy");
        const tokensDestroy = vi.spyOn(tokens, "destroy");
        editor.fields.remove();
        editor.destroy();
        expect(comboDestroy).toHaveBeenCalledOnce();
        expect(tokensDestroy).toHaveBeenCalledOnce();
    });

    it("ignores a nested HTMX settle when loading its preset bar", async () => {
        const bar = document.createElement("div");
        const child = document.createElement("div");
        bar.appendChild(child);
        document.body.appendChild(bar);
        const editor = mount(definition, {presetHost: bar});
        window.htmx = {ajax: vi.fn()};
        await editor.loadPresets();
        child.innerHTML = '<div id="child-control" data-combo=\'{"options":[]}\'></div>';
        child.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
        expect(child.querySelector("[data-combo]").id).toBe("child-control");
        bar.dispatchEvent(new CustomEvent("htmx:afterSettle"));
        expect(child.querySelector("[data-combo]").id).not.toBe("child-control");
    });

    it("uses the current editor for preset actions when two bars share a page", async () => {
        const bars = [document.createElement("div"), document.createElement("div")];
        bars.forEach((bar) => document.body.appendChild(bar));
        window.htmx = {ajax: vi.fn((_method, url, {target}) => {
            const id = new URL(url, "http://localhost").searchParams.get("selected_preset_id") || "8";
            target.innerHTML = `<div data-presets='[{"id":8,"preset_name":"Saved","options":{"name":"Ready","quality":20}}]' data-selected-preset-id="${id}">
                <div id="preset-combo" data-combo='{"value":"8","options":[{"value":"8","label":"Saved"}]}'></div>
                <button data-action="task-options.save-preset">Save</button></div>`;
            target.dispatchEvent(new CustomEvent("htmx:afterSettle"));
        })};
        const first = mount(definition, {presetHost: bars[0]});
        const second = mount({...definition, key: "second"}, {presetHost: bars[1]});
        await Promise.all([first.loadPresets(), second.loadPresets()]);
        await Promise.all([first.selectPreset(8), second.selectPreset(8)]);
        edit(second, "quality", "25");
        const save = (bar) => bar.querySelector('[data-action="task-options.save-preset"]');
        expect(save(bars[0]).disabled).toBe(true);
        expect(save(bars[1]).disabled).toBe(false);
        requestJson.mockResolvedValue({ok: true, data: {ok: true}});
        save(bars[1]).click();
        await vi.waitFor(() => expect(requestJson).toHaveBeenCalledOnce());
        expect(requestJson.mock.calls[0][1].json.options.quality).toBe(25);
        expect(first.collect().quality).toBe(20);
    });

    /** Edit Tracks' options with a preset that converts, 4, and one that does not, 3. */
    function mountEditTracks() {
        document.body.insertAdjacentHTML("beforeend", '<script type="application/json" id="task-keys">{"editTracks": "c89a360c"}</script>');
        const bar = document.createElement("div");
        document.body.appendChild(bar);
        const stored = {3: {}, 4: {convert_to_mkv: true}};
        window.htmx = {ajax: vi.fn((_method, url, {target}) => {
            const values = (new URL(url, "http://localhost").searchParams.get("selected_preset_ids") || "").split(",").filter(Boolean);
            target.innerHTML = `<div data-task-key="c89a360c" data-presets='[{"id":3,"preset_name":"Plain","options":${JSON.stringify(stored[3])}},{"id":4,"preset_name":"Converts","options":${JSON.stringify(stored[4])}}]'>
                <div id="preset-ids" data-token-field='{"orderable":true,"values":${JSON.stringify(values)},"options":[{"value":"3","label":"Plain"},{"value":"4","label":"Converts"}]}'></div></div>`;
            target.dispatchEvent(new CustomEvent("htmx:afterSettle"));
        })};
        const editor = mount({key: "c89a360c", label: "Edit Tracks", default_options: {convert_to_mkv: false},
            options_schema: [{key: "convert_to_mkv", type: "checkbox", label: "Convert Unsupported Videos to MKV", folded: true}]}, {presetHost: bar});
        const choose = (...ids) => {
            const host = bar.querySelector("[data-token-field]");
            getTokenField(host.id).setValues(ids);
            host.dispatchEvent(new Event("change", {bubbles: true}));
        };
        return {editor, choose, stored};
    }

    it("follows a chosen track preset that converts after Reset All too", async () => {
        const {editor, choose} = mountEditTracks();
        await editor.loadPresets();
        choose("4");

        editor.render({convert_to_mkv: false});
        await editor.loadPresets();
        expect(editor.collect()).toMatchObject({convert_to_mkv: false, preset_ids: []});
        choose("4");
        expect(editor.collect().convert_to_mkv).toBe(true);
    });

    it("keeps a person's own choice when the dialog opens again after a preset that converts", async () => {
        const {editor, choose} = mountEditTracks();
        await editor.loadPresets();
        choose("4");

        editor.render({convert_to_mkv: true});
        await editor.loadPresets();
        expect(editor.collect()).toMatchObject({convert_to_mkv: true, preset_ids: []});
    });

    it("opens a dry run's options as they were, and follows its presets from there", async () => {
        const {editor, choose} = mountEditTracks();

        editor.render({convert_to_mkv: true});
        await editor.loadPresets(null, ["4"], {keepOptions: true});
        expect(editor.collect()).toMatchObject({convert_to_mkv: true, preset_ids: ["4"]});
        choose("3");
        expect(editor.collect().convert_to_mkv).toBe(false);

        editor.render({convert_to_mkv: false});
        await editor.loadPresets(null, ["4"], {keepOptions: true});
        expect(editor.collect().convert_to_mkv).toBe(false);
    });

    it("tells a conversion a preset turned on from a person's own, so only the person's is remembered", async () => {
        const {editor, choose} = mountEditTracks();
        await editor.loadPresets();
        choose("4");
        expect(editor.presetOptionKeys()).toEqual(["convert_to_mkv"]);
        choose();
        expect(editor.presetOptionKeys()).toEqual([]);

        field(editor, "convert_to_mkv").checked = true;
        choose("4");
        expect(editor.presetOptionKeys()).toEqual([]);
        choose("3");
        expect(editor.collect().convert_to_mkv).toBe(true);
    });

    it("reads a chosen track preset again after the builder saved it", async () => {
        const {editor, choose, stored} = mountEditTracks();
        await editor.loadPresets();
        choose("3");
        stored[3] = {convert_to_mkv: true};

        document.dispatchEvent(new CustomEvent("track-preset-saved", {detail: {preset_id: 3}}));

        await vi.waitFor(() => expect(editor.collect()).toMatchObject({convert_to_mkv: true, preset_ids: ["3"]}));
    });

    it("follows a chosen track preset that converts, and keeps a person's own choice", async () => {
        const {editor, choose} = mountEditTracks();
        await editor.loadPresets();

        choose("4");
        expect(editor.collect()).toMatchObject({convert_to_mkv: true, preset_ids: ["4"]});
        choose("3");
        expect(editor.collect().convert_to_mkv).toBe(false);

        field(editor, "convert_to_mkv").checked = true;
        choose("3");
        expect(editor.collect().convert_to_mkv).toBe(true);
    });

    it("stops answering its fields after a replacement editor mounts on them", () => {
        const host = document.createElement("div");
        document.body.appendChild(host);
        const changes = vi.fn();
        const first = createTaskOptionsEditor(host, definition, {onChange: changes});
        first.render();
        first.destroy();
        changes.mockClear();
        const second = createTaskOptionsEditor(host, definition);
        mounts.push(second);
        edit(second, "name", "Output");
        expect(changes).not.toHaveBeenCalled();
    });

    it("asks for a new preset's name in a dialog that lists what it keeps, and creates it once", async () => {
        const bar = document.createElement("div");
        document.body.appendChild(bar);
        window.htmx = {ajax: vi.fn((_method, _url, {target}) => {
            target.dispatchEvent(new CustomEvent("htmx:afterSettle"));
        })};
        const editor = mount({
            ...definition,
            default_options: {...definition.default_options, dry_run: false, skip_processed: true},
            options_schema: [
                ...definition.options_schema,
                {key: "dry_run", type: "checkbox", label: "Dry run", group: "master", section: "mode"},
                {key: "skip_processed", type: "checkbox", label: "Skip", group: "master", section: "selection"},
            ],
        }, {presetHost: bar, idPrefix: ""});
        edit(editor, "quality", "24");
        editor.setRunMode(true);
        const made = editor.newPreset();
        const dialog = document.querySelector("[data-new-preset-dialog]");
        expect(dialog.querySelector(".modal-header__subtitle").textContent).toBe("Example");
        // A long task name goes below the title as a whole, so neither breaks beside the other.
        expect(dialog.querySelector(".modal-header__subtitle").parentElement.classList).toContain("modal-header__main--wrap");
        expect([...dialog.querySelectorAll(".task-picker-kept > div")].map((row) => [...row.children].map((cell) => cell.textContent))).toEqual([
            ["Task Options", "7 options, 1 changed"],
            ["Run Options", "1 option"],
            ["Run Mode", "Dry Run"],
        ]);
        expect(dialog.textContent).toContain("The files and folders are chosen for each run.");
        const input = dialog.querySelector("[data-new-preset-name]");
        expect(document.activeElement).toBe(input);
        const enter = () => input.dispatchEvent(new KeyboardEvent("keydown", {key: "Enter", bubbles: true}));
        enter();
        expect(dialog.querySelector("[data-new-preset-status]").textContent).toBe("Enter a preset name.");
        expect(requestJson).not.toHaveBeenCalled();

        input.value = " Nightly ";
        dialog.querySelector("[data-new-preset-description]").value = "For films.";
        let answer;
        requestJson.mockReturnValue(new Promise((resolve) => { answer = resolve; }));
        enter();
        enter();
        expect(requestJson).toHaveBeenCalledOnce();
        expect(requestJson.mock.calls[0][0]).toBe("/ui/tasks/presets/create");
        expect(requestJson.mock.calls[0][1].json).toMatchObject({
            task_key: "example", preset_name: "Nightly", description: "For films.",
            options: {quality: 24, dry_run: true, skip_processed: true},
        });
        answer({ok: true, data: {ok: true, data: {preset_id: 9}}});
        await expect(made).resolves.toBe(true);
        expect(window.htmx.ajax.mock.calls.at(-1)[1]).toContain("selected_preset_id=9");
        expect(document.querySelector("[data-new-preset-dialog]")).toBeNull();
    });

    it("keeps a refused new preset open for correction, and Cancel creates nothing", async () => {
        const editor = mount();
        const made = editor.newPreset();
        const dialog = document.querySelector("[data-new-preset-dialog]");
        dialog.querySelector("[data-new-preset-name]").value = "Taken";
        requestJson.mockResolvedValue({ok: false, data: {ok: false, error: "That name is taken."}});
        dialog.querySelector("[data-new-preset-save]").click();
        await vi.waitFor(() => expect(dialog.querySelector("[data-new-preset-status]").textContent).toBe("That name is taken."));
        expect(dialog.querySelector("[data-new-preset-save]").disabled).toBe(false);
        dialog.querySelector('[data-action="new-preset.close"].btn').click();
        await expect(made).resolves.toBe(false);
    });

    const tabbed = {
        key: "tabbed", label: "Tabbed", default_options: {quality: 18, dry_run: false, skip_processed: false, delay: 0},
        options_schema: [
            {key: "quality", type: "number", label: "Quality"},
            {key: "dry_run", type: "checkbox", label: "Dry run", group: "master", section: "mode"},
            {key: "skip_processed", type: "checkbox", label: "Skip", group: "master", section: "selection"},
            {key: "delay_seconds", type: "number", label: "Delay", group: "master", section: "pacing", folded: true},
        ],
    };
    const openPanels = (editor) => [...editor.fields.querySelectorAll("[data-option-panel]")].filter((panel) => !panel.hidden).map((panel) => panel.dataset.optionPanel);

    it("switches tabs by click and by arrow key, keeps the tab over a new render, and collects both", () => {
        const editor = mount(tabbed);
        const tab = (part) => editor.fields.querySelector(`[role="tab"][data-option-tab="${part}"]`);
        tab("run").click();
        expect(openPanels(editor)).toEqual(["run"]);
        expect([tab("task"), tab("run")].map((el) => [el.getAttribute("aria-selected"), el.tabIndex])).toEqual([["false", -1], ["true", 0]]);
        edit(editor, "delay_seconds", "4");
        editor.render({quality: 22, delay_seconds: 4});
        expect(openPanels(editor)).toEqual(["run"]);
        expect(editor.collect()).toEqual({quality: 22, dry_run: false, skip_processed: false, delay_seconds: 4});

        const press = (key) => document.activeElement.dispatchEvent(new KeyboardEvent("keydown", {key, bubbles: true, cancelable: true}));
        tab("run").focus();
        press("ArrowRight");
        expect(openPanels(editor)).toEqual(["task"]);
        expect(document.activeElement).toBe(tab("task"));
        press("End");
        expect(openPanels(editor)).toEqual(["run"]);
        press("Home");
        expect(openPanels(editor)).toEqual(["task"]);
        press("ArrowLeft");
        expect(openPanels(editor)).toEqual(["run"]);
    });

    it("keeps the tabs of two editors apart, with each tab naming its own panel", () => {
        const first = mount(tabbed);
        const second = mount(tabbed);
        first.fields.querySelector('[role="tab"][data-option-tab="run"]').click();
        expect(openPanels(first)).toEqual(["run"]);
        expect(openPanels(second)).toEqual(["task"]);
        [first, second].forEach((editor) => editor.fields.querySelectorAll('[role="tab"]').forEach((tab) => {
            const panel = editor.fields.querySelector("#" + tab.getAttribute("aria-controls"));
            expect(panel.getAttribute("aria-labelledby")).toBe(tab.id);
        }));
    });

    it("counts each tab's changes on the tab, a folded one included, and leaves the run mode out of both", () => {
        const editor = mount(tabbed);
        const notes = () => [...editor.fields.querySelectorAll("[data-tab-changed]")].map((note) => (note.hidden ? "" : note.textContent));
        expect(notes()).toEqual(["", ""]);
        edit(editor, "delay_seconds", "4");
        expect(notes()).toEqual(["", "1 changed"]);
        edit(editor, "quality", "20");
        editor.setRunMode(true);
        expect(notes()).toEqual(["1 changed", "1 changed"]);
        expect(editor.changedCount()).toBe(3);
        editor.resetField("delay_seconds");
        expect(notes()).toEqual(["1 changed", ""]);
    });

    it("sets the run mode from the strip and marks the dialog", () => {
        const dialog = document.createElement("div");
        dialog.className = "task-picker-dialog";
        document.body.appendChild(dialog);
        const editor = createTaskOptionsEditor(dialog.appendChild(document.createElement("div")), tabbed);
        mounts.push(editor);
        editor.render();
        editor.fields.querySelector('[data-run-mode-value="dry"]').click();
        expect(editor.isDryRun()).toBe(true);
        expect(editor.collect().dry_run).toBe(true);
        expect(dialog.classList.contains("is-dry-run")).toBe(true);
        expect([...editor.fields.querySelectorAll("[data-run-mode-value]")].map((b) => b.getAttribute("aria-pressed"))).toEqual(["false", "true"]);
        editor.fields.querySelector('[data-run-mode-value="live"]').click();
        expect(dialog.classList.contains("is-dry-run")).toBe(false);
    });

    it("puts the switch of a task with only options of its own in the frame, where it still works after a new render", () => {
        const frame = document.createElement("div");
        frame.className = "task-picker-frame";
        frame.innerHTML = "<div data-run-mode-host></div><div data-fields></div>";
        document.body.appendChild(frame);
        const single = {...tabbed, options_schema: tabbed.options_schema.filter((f) => f.group !== "master" || f.section === "mode")};
        const editor = createTaskOptionsEditor(frame.querySelector("[data-fields]"), single);
        mounts.push(editor);
        editor.render();
        editor.render();
        expect(frame.classList.contains("task-picker-frame--single")).toBe(true);
        expect(frame.querySelectorAll("[data-run-mode-switch]")).toHaveLength(1);
        frame.querySelector('[data-run-mode-host] [data-run-mode-value="dry"]').click();
        expect(editor.isDryRun()).toBe(true);
        expect(frame.querySelector('[data-run-mode-value="dry"]').getAttribute("aria-pressed")).toBe("true");
    });

    it("holds the options and the run mode of a read-only form still, and lets its tabs switch", () => {
        const editor = mount(tabbed, {readOnly: true});
        editor.fields.querySelector('[role="tab"][data-option-tab="run"]').click();
        expect(openPanels(editor)).toEqual(["run"]);
        expect([...editor.fields.querySelectorAll("[data-option-panel]")].every((panel) => panel.inert)).toBe(true);
        expect([...editor.fields.querySelectorAll("[data-run-mode-value]")].every((button) => button.disabled)).toBe(true);
    });

    it("releases an open filter layer when destroyed", async () => {
        const editor = mount({key: "filter", options_schema: [
            {key: "include_extensions", type: "tag-input", label: "File extensions", group: "master", section: "filters"},
        ]});
        editor.fields.querySelector('[role="tab"][data-option-tab="run"]').click();
        const menu = editor.fields.querySelector("[data-add-filter-menu]");
        menu.open = true;
        menu.dispatchEvent(new Event("toggle"));
        expect(hasOpenLayer()).toBe(true);
        editor.destroy();
        expect(hasOpenLayer()).toBe(false);
    });
});

describe("an option of row ids", () => {
    const shelf = {
        key: "shelves", label: "Shelves", default_options: {library_id: 0},
        options_schema: [{key: "library_id", type: "number", reference: "library", label: "Library", required: true}],
    };
    const LIBRARIES = {entries: [{value: "1", label: "Movies"}, {value: "2", label: "1984"}], library: null, hideValues: true, gone: "Removed Library"};

    afterEach(() => clearValueCatalogCache());

    it("is missing while it names none, and while what is typed names none", async () => {
        requestJson.mockResolvedValue({ok: true, data: {catalogs: {library: LIBRARIES}}});
        const onChange = vi.fn();
        const editor = mount(shelf, {onChange});
        const loaded = onChange.mock.calls.length;
        await vi.waitFor(() => expect(onChange.mock.calls.length).toBeGreaterThan(loaded));
        expect(editor.missing()).toEqual({keys: ["library_id"], message: "Set Library first."});

        const text = field(editor, "library_id").querySelector(".token-field-text");
        text.value = "2";
        expect(editor.missing()).toEqual({keys: ["library_id"], message: "“2” names nothing here, or more than one. Pick a name from the menu."});

        text.value = "";
        getTokenField(field(editor, "library_id").id).setValues(["2"]);
        expect(editor.missing()).toBeNull();
        expect(editor.collect()).toEqual({library_id: 2});
        expect(field(editor, "library_id").querySelector(".token-field-label").textContent).toBe("1984");
    });

    it("is reset to no row", async () => {
        requestJson.mockResolvedValue({ok: true, data: {catalogs: {library: LIBRARIES}}});
        const editor = mount(shelf);
        getTokenField(field(editor, "library_id").id).setValues(["1"]);
        editor.refresh();
        editor.fields.querySelector('[data-reset-key="library_id"]').click();

        expect(editor.collect()).toEqual({library_id: 0});
    });
});
