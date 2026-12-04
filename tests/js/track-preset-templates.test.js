/**
 * The Templates view of the Tracks Preset Builder.
 *
 * Mirrors: web/assets/js/app/track-preset-templates.js, web/assets/js/app/template-list.js,
 * web/assets/js/app/removes-tracks.js
 */
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {installActionDelegation} from "app/actions";
import {createComboBox, getCombobox} from "app/combobox";
import {optionRemovesTracks, removesTracksBadgeHtml, syncRemovesTracksNote, withRemovesTracks} from "app/removes-tracks";
import {matchTemplates, templateRowsHtml} from "app/template-list";
import {presetMenuOption} from "app/task-preset-menu";
import {enterTrackTemplates, leaveTrackTemplates} from "app/track-preset-templates";

installActionDelegation();

const template = (id, name, category, removes = false) => ({id, name, category, description: `About ${name}.`, keywords: [`${id}-word`], recipe: {version: 2, id}, removes_tracks: removes});
const LISTS = {
    en: [template("dub", "Anime English Dub", "Anime"), template("only", "English Subtitles Only", "Subtitles", true), template("flags", "Flags from Titles", "Subtitles")],
    de: [template("dub", "Anime German Dub", "Anime"), template("only", "German Subtitles Only", "Subtitles", true), template("flags", "Flags from Titles", "Subtitles")],
};

/** @type {Array<{url: string, body: any}>} */ let requests;
let refuse;
let hooks;

const builder = () => document.getElementById("track-preset-builder");
const names = () => Array.from(document.querySelectorAll("#tracks-builder-templates-list .shared-builder-templates-item-name"), (name) => name.textContent);
const part = (name) => document.getElementById(`tracks-builder-templates-${name}`);
const posted = () => [document.getElementById("tracks-builder-template").value, document.getElementById("tracks-builder-template-language").value];
const click = async (element) => {
    element.click();
    await settle();
};
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

async function enter() {
    await enterTrackTemplates(builder(), hooks);
}

beforeEach(() => {
    localStorage.clear();
    requests = [];
    refuse = () => false;
    hooks = {customize: vi.fn(async () => true), imported: vi.fn(), done: vi.fn()};
    document.body.innerHTML = `<section id="track-preset-builder" data-view="default">
        <form id="track-preset-form"></form>
        <input type="search" id="tracks-builder-templates-search" data-action-input="track-templates.search">
        <div id="tracks-builder-templates-language"></div>
        <input type="checkbox" id="tracks-builder-templates-categories" data-action-change="track-templates.categories">
        <input type="checkbox" id="tracks-builder-templates-selection-mode" data-action-change="track-templates.selection-mode">
        <div id="tracks-builder-templates-list"></div>
        <span id="tracks-builder-templates-name"></span><span id="tracks-builder-templates-removal"></span>
        <p id="tracks-builder-templates-description"></p><div id="tracks-builder-templates-rows"><p>old</p></div>
        <input type="hidden" id="tracks-builder-template"><input type="hidden" id="tracks-builder-template-language">
        <button id="tracks-builder-templates-back" data-action="track-templates.leave"></button>
        <span id="tracks-builder-templates-count"></span>
        <button id="tracks-builder-templates-customize" data-action="track-templates.customize"></button>
        <button id="tracks-builder-templates-import" data-action="track-templates.import"><span id="tracks-builder-templates-import-label"></span></button>
        <span id="tracks-builder-templates-status"></span></section>`;
    createComboBox({
        container: part("language"), registryId: "tracks-builder-templates-language", selectedValue: "en",
        options: [{value: "en", label: "English"}, {value: "de", label: "German"}],
    });
    window.htmx = {trigger: vi.fn()};
    globalThis.fetch = vi.fn(async (url, init = {}) => {
        const body = init.body ? JSON.parse(init.body) : null;
        requests.push({url: String(url), body});
        const answer = body
            ? (refuse(body) ? {ok: false, error: "Refused."} : {ok: true, data: {preset_id: 40 + requests.length, preset_name: body.template, removes_tracks: body.template === "only"}})
            : {ok: true, data: {templates: LISTS[new URL(String(url), "http://x").searchParams.get("language")]}};
        return new Response(JSON.stringify(answer), {status: answer.ok ? 200 : 400, headers: {"Content-Type": "application/json"}});
    });
});

afterEach(async () => {
    const search = part("search");
    if (search) {
        // The view keeps its search and its Language for the life of the page.
        search.value = "";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        getCombobox("tracks-builder-templates-language").setValue("en");
        await settle();
        leaveTrackTemplates(builder());
    }
    getCombobox("tracks-builder-templates-language")?.destroy();
    document.body.innerHTML = "";
    delete window.htmx;
});

describe("the Templates view of track presets", () => {
    it("lists by category, previews the first, and marks the ones that remove tracks", async () => {
        await enter();

        expect(builder().dataset.view).toBe("templates");
        expect(Array.from(part("list").querySelectorAll("h3"), (heading) => heading.textContent)).toEqual(["Anime", "Subtitles"]);
        expect(names()).toEqual(["Anime English Dub", "English Subtitles Only", "Flags from Titles"]);
        expect(Array.from(part("list").querySelectorAll(".badge"), (badge) => badge.closest("button").dataset.templateId)).toEqual(["only"]);
        expect([part("name").textContent, part("description").textContent]).toEqual(["Anime English Dub", "About Anime English Dub."]);
        expect(posted()).toEqual(["dub", "en"]);
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById("track-preset-form"), "tpb-input-pause");
    });

    it("previews a chosen template with its badge", async () => {
        await enter();
        await click(part("list").querySelector('[data-template-id="only"]'));

        expect(posted()).toEqual(["only", "en"]);
        expect(part("removal").textContent).toBe("Removes Tracks");
        expect(part("list").querySelector('[aria-current="true"]').dataset.templateId).toBe("only");
    });

    it("searches names, descriptions, and keywords, and clears the preview with no result", async () => {
        await enter();
        const search = part("search");
        search.value = "FLAGS-WORD titles";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(names()).toEqual(["Flags from Titles"]);
        expect(posted()[0]).toBe("flags");

        search.value = "nothing";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(part("list").textContent).toContain("No matching templates.");
        expect([part("import").disabled, part("customize").disabled, part("rows").childElementCount]).toEqual([true, true, 0]);
        // The result panel goes back to the form's own result.
        expect(posted()).toEqual(["", ""]);
        expect(window.htmx.trigger).toHaveBeenCalledTimes(3);
    });

    it("writes the templates for the Language, keeps the selection, and remembers it", async () => {
        await enter();
        await click(part("list").querySelector('[data-template-id="only"]'));
        getCombobox("tracks-builder-templates-language").setValue("de");
        await settle();
        await settle();

        expect(names()).toEqual(["Anime German Dub", "Flags from Titles", "German Subtitles Only"]);
        expect(posted()).toEqual(["only", "de"]);
        expect(localStorage.getItem("media_ui_track_template_language")).toBe("de");
        const lists = requests.length;
        getCombobox("tracks-builder-templates-language").setValue("en");
        await settle();
        expect(names()).toEqual(["Anime English Dub", "English Subtitles Only", "Flags from Titles"]);
        expect(requests).toHaveLength(lists);
    });

    it("goes back without changing the settings, and shows the form's own result again", async () => {
        await enter();
        await click(part("back"));

        expect(builder().dataset.view).toBe("default");
        expect(posted()).toEqual(["", ""]);
        expect(hooks.customize).not.toHaveBeenCalled();
    });

    it("imports the previewed template in the chosen language", async () => {
        await enter();
        await click(part("import"));
        await settle();

        expect(requests.at(-1).body).toEqual(expect.objectContaining({template: "dub", language: "en"}));
        expect(hooks.imported).toHaveBeenCalledWith(expect.objectContaining({preset_name: "dub", removes_tracks: false}));
        expect(hooks.done).toHaveBeenCalledWith(1);
        expect(builder().dataset.view).toBe("default");
    });

    it("imports the checked templates and keeps the ones a failure left", async () => {
        await enter();
        part("selection-mode").click();
        for (const id of ["dub", "only", "flags"]) {
            const box = part("list").querySelector(`input[data-template-id="${id}"]`);
            box.checked = true;
            box.dispatchEvent(new Event("change", {bubbles: true}));
        }
        expect([part("count").textContent, part("import-label").textContent, part("customize").hidden]).toEqual(["3 selected", "Import Selected", true]);
        refuse = (body) => body.template === "flags";
        await click(part("import"));
        await settle();
        await settle();

        expect(hooks.imported).toHaveBeenCalledTimes(2);
        expect(hooks.done).not.toHaveBeenCalled();
        expect(part("status").textContent).toContain("2 presets imported. Refused.");
        expect(Array.from(part("list").querySelectorAll("input:checked"), (box) => box.dataset.templateId)).toEqual(["flags"]);
        expect(builder().dataset.view).toBe("templates");
    });

    it("opens a template to customize with its recipe", async () => {
        await enter();
        await click(part("list").querySelector('[data-template-id="only"]'));
        await click(part("customize"));

        expect(hooks.customize).toHaveBeenCalledWith(expect.objectContaining({name: "English Subtitles Only", recipe: {version: 2, id: "only"}}));
    });
});

describe("the shared template list", () => {
    it("escapes what a template holds", () => {
        const html = templateRowsHtml([{...template("a\"b", "<b>", "<i>")}], {
            categories: true, selectedId: null, checkedIds: ["a\"b"], multiple: true, busy: true, previewActionHtml: 'data-action="p"', selectActionHtml: 'data-action-change="s"',
        });
        document.body.innerHTML = html;

        expect(document.querySelector("h3").textContent).toBe("<i>");
        expect(document.querySelector("button").dataset.tooltip).toBe("<b>");
        expect([document.querySelector("input").checked, document.querySelector("input").disabled]).toEqual([true, true]);
    });

    it("sorts across categories when they are off", () => {
        const list = [template("b", "B", "Z"), template("a", "A", "Z"), template("c", "C", "A")];

        expect(matchTemplates([...list], "", true).map((item) => item.id)).toEqual(["c", "a", "b"]);
        expect(matchTemplates([...list], "", false).map((item) => item.id)).toEqual(["a", "b", "c"]);
    });
});

describe("Removes Tracks in a preset field", () => {
    it("marks an option, and takes the mark off again", () => {
        const marked = withRemovesTracks({value: "1", label: "One"}, true);

        expect([marked.badge, marked.badgeTone, optionRemovesTracks(marked)]).toEqual(["Removes Tracks", "warning", true]);
        expect(withRemovesTracks(marked, false)).toEqual({value: "1", label: "One"});
        expect(withRemovesTracks({value: "1", label: "One", badge: "Default"}, false).badge).toBe("Default");
        expect(removesTracksBadgeHtml()).toContain("badge--warning");
        expect(presetMenuOption({id: 3, preset_name: "Three", removes_tracks: true}).badge).toBe("Removes Tracks");
    });

    it("shows the note while a chosen preset removes tracks", () => {
        document.body.innerHTML = '<p id="note" hidden></p>';
        const note = document.getElementById("note");
        const options = [withRemovesTracks({value: "1", label: "One"}, true), {value: "2", label: "Two"}];

        syncRemovesTracksNote(note, options, ["2", "1"]);
        expect(note.hidden).toBe(false);
        syncRemovesTracksNote(note, options, ["2"]);
        expect(note.hidden).toBe(true);
        expect(() => syncRemovesTracksNote(null, options, ["1"])).not.toThrow();
    });
});
