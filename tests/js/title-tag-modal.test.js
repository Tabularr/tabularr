/**
 * The media page's create-tag dialog, which saves as JSON and folds the new tag into the title
 * tag editor open behind it, and the editor's token picker.
 */

import {beforeEach, describe, expect, it, vi} from "vitest";

/** @type {any} */ let modal;

/** partials/tags/tag-modal.php, as the media page includes it. */
const TAG_MODAL = `
<div id="ttag-tag-modal" class="modal-backdrop" hidden>
  <div class="modal-content">
    <h2 id="ttag-tag-modal-title">New Tag</h2>
    <button class="modal-close" type="button" data-ttag-close>&times;</button>
    <form id="ttag-tag-form" class="modal-form" action="/ui/tags/save" method="post" data-ttag-media-tag-form>
      <input type="hidden" name="id" id="ttag-tag-id" value="">
      <input type="hidden" name="sort_order" id="ttag-tag-sort-order" value="0">
      <input type="text" id="ttag-tag-label" name="label" value="">
      <textarea id="ttag-tag-description" name="description"></textarea>
      <div id="ttag-icon-quick-picks"></div>
      <button type="button" id="ttag-icon-more"><span data-icon-picker-preview></span><span>More icons</span></button>
      <input type="hidden" id="ttag-tag-icon" name="icon" value="">
      <button type="button" class="btn btn--icon color-trigger" id="ttag-color-trigger">
        <span class="color-trigger-symbol" id="ttag-color-trigger-symbol"></span>
      </button>
      <input type="hidden" name="color" id="ttag-tag-color" value="">
      <span class="title-tag-chip" id="ttag-tag-preview">Preview</span>
      <div class="color-popover" id="ttag-color-popover" data-color-trigger="#ttag-color-trigger" hidden></div>
      <div class="modal-footer">
        <div class="inline-status" data-ttag-message></div>
        <button class="btn btn--primary" type="submit">Save tag</button>
      </div>
    </form>
  </div>
</div>
<button data-ttag-new-tag>New tag</button>`;

/** partials/tags/title-strip.php's editor, open behind the dialog. */
const EDITOR = `
<div class="modal-backdrop title-tag-dialog-backdrop" data-title-tag-dialog>
  <form>
    <div class="title-tag-editor-add"><div id="title-tag-editor-picker"></div></div>
    <div class="empty-state" data-title-tag-empty><p class="empty-state__title">No tags yet</p></div>
    <div class="title-tag-editor-sources" data-title-tag-sources></div>
    <div class="title-tag-editor-sources" data-title-tag-sources-after></div>
    <script type="application/json" id="title-tag-editor-config">${JSON.stringify({
        name: "tag_ids[]",
        options: [],
        selected: [],
        locked: [{id: 3, reason: "Rule", rule_id: 5, origin: "rule", origin_label: ""}],
        exclude_url: "/ui/title/42/tags/exclude-rule",
        target: "#title-tags-42",
    })}</script>
  </form>
</div>`;

async function load() {
    vi.resetModules();
    document.body.replaceWith(document.createElement("body"));
    modal = await import("app/title-tag-modal");
}

function submitTagForm() {
    const event = new Event("submit", {bubbles: true, cancelable: true});
    document.getElementById("ttag-tag-form").dispatchEvent(event);
    return event;
}

beforeEach(async () => {
    await load();
    global.fetch = vi.fn();
});

describe("the create-tag dialog", () => {
    beforeEach(() => {
        document.body.innerHTML = TAG_MODAL + EDITOR;
        modal.initSharedTitleTagModal();
    });

    it("opens empty on New tag, on the default color", () => {
        document.getElementById("ttag-tag-label").value = "Left over";

        document.querySelector("[data-ttag-new-tag]").click();

        expect(document.getElementById("ttag-tag-modal").hidden).toBe(false);
        expect(document.getElementById("ttag-tag-label").value).toBe("");
        expect(document.getElementById("ttag-tag-color").value).toBe("style-violet");
    });

    it("keeps a quick icon choice in step with the preview chip", () => {
        document.querySelector('[data-icon-picker-quick="fa-camera"]').click();

        expect(document.getElementById("ttag-tag-icon").value).toBe("fa-camera");
        expect(document.querySelector("#ttag-tag-preview i").className).toBe("fa-solid fa-camera");
    });

    it("closes from Cancel and from a press and release on the backdrop", () => {
        const dialog = document.getElementById("ttag-tag-modal");
        document.querySelector("[data-ttag-new-tag]").click();
        dialog.querySelector("[data-ttag-close]").click();
        expect(dialog.hidden).toBe(true);

        document.querySelector("[data-ttag-new-tag]").click();
        dialog.dispatchEvent(new MouseEvent("mousedown", {bubbles: true}));
        dialog.dispatchEvent(new MouseEvent("mouseup", {bubbles: true}));
        expect(dialog.hidden).toBe(true);
    });

    it("writes a picked color into the posted field, the preview and the color button", () => {
        document.getElementById("ttag-tag-label").value = "Anime";
        document.getElementById("ttag-color-trigger").click();
        const pick = document.querySelectorAll("#ttag-color-popover .color-swatch")[1];

        pick.click();

        expect(document.getElementById("ttag-tag-color").value).toBe(pick.dataset.color);
        expect(document.getElementById("ttag-tag-preview").style.getPropertyValue("--title-tag-color")).not.toBe("");
        expect(document.getElementById("ttag-color-trigger-symbol").style.color).not.toBe("");
        expect(document.getElementById("ttag-tag-preview").textContent).toBe("Anime");
    });

    /** A browser navigation would throw away the editor behind the dialog. */
    it("posts the form itself as JSON", async () => {
        global.fetch.mockResolvedValue({ok: true, json: () => Promise.resolve({ok: true, data: {tag: {}}})});
        document.getElementById("ttag-tag-label").value = "Anime";

        const event = submitTagForm();

        expect(event.defaultPrevented).toBe(true);
        await vi.waitFor(() => expect(global.fetch).toHaveBeenCalled());
        const [url, init] = global.fetch.mock.calls[0];
        expect(new URL(url).pathname).toBe("/ui/tags/save");
        expect(init.headers).toEqual({Accept: "application/json", "X-CSRF-Token": "test-csrf"});
        expect(init.body.get("label")).toBe("Anime");
    });

    it("folds the created tag into the open editor, already selected", async () => {
        global.fetch.mockResolvedValue({
            ok: true,
            json: () => Promise.resolve({ok: true, data: {tag: {id: 12, label: "Anime", color: "style-violet", icon: "fa-star"}}}),
        });
        modal.initTitleTagEditorPicker();
        document.getElementById("ttag-tag-modal").hidden = false;

        submitTagForm();

        await vi.waitFor(() => expect(document.getElementById("ttag-tag-modal").hidden).toBe(true));
        const posted = Array.from(document.querySelectorAll('#title-tag-editor-picker input[type="hidden"][name]'), (input) => input.value);
        expect(posted).toContain("12");
        expect(document.querySelector("[data-title-tag-empty]")).toBeNull();
    });

    it("keeps the dialog open with the reason when the save is refused", async () => {
        global.fetch.mockResolvedValue({ok: false, json: () => Promise.resolve({ok: false, error: "A tag called “Anime” already exists."})});
        document.getElementById("ttag-tag-modal").hidden = false;

        submitTagForm();

        await vi.waitFor(() => expect(document.querySelector("[data-ttag-message]").textContent).toBe("A tag called “Anime” already exists."));
        expect(document.getElementById("ttag-tag-modal").hidden).toBe(false);
    });

    it("says so when the request never lands, and enables Save again", async () => {
        global.fetch.mockRejectedValue(new TypeError("Failed to fetch"));
        const save = document.querySelector('button[type="submit"]');

        submitTagForm();

        await vi.waitFor(() => expect(document.querySelector("[data-ttag-message]").textContent).toBe("Could not save the tag."));
        expect(save.disabled).toBe(false);
    });
});

describe("the editor's picker", () => {
    it("excludes a rule's tag for the title through the strip the editor names", () => {
        const ajax = vi.fn();
        window.htmx = {ajax: ajax};
        document.body.innerHTML = EDITOR;
        modal.initTitleTagEditorPicker();

        document.querySelector("[data-title-tag-sources] .token-field-remove")?.click();

        expect(ajax).toHaveBeenCalledWith("POST", "/ui/title/42/tags/exclude-rule", expect.objectContaining({
            target: "#title-tags-42",
            values: expect.objectContaining({rule_id: "5"}),
        }));
        delete window.htmx;
    });
});

/** The editor with one tag from each source, as title-strip.php emits it. */
const BY_SOURCE = `
<div class="modal-backdrop title-tag-dialog-backdrop" data-title-tag-dialog>
  <form>
    <div class="title-tag-editor-add"><div id="title-tag-editor-picker"></div></div>
    <div class="title-tag-editor-sources" data-title-tag-sources></div>
    <div data-app-tag-section="4"></div>
    <div class="title-tag-editor-sources" data-title-tag-sources-after></div>
    <script type="application/json" id="title-tag-editor-config">${JSON.stringify({
        name: "tag_ids[]",
        options: [
            {id: 1, label: "Mine", color: "style-red", icon: ""},
            {id: 2, label: "Ruled", color: "", icon: "fa-tag"},
            {id: 3, label: "Kids", color: "", icon: ""},
            {id: 4, label: "Both", color: "", icon: ""},
            {id: 5, label: "Spare", color: "style-blue", icon: ""},
        ],
        selected: [1],
        locked: [
            {id: 2, reason: "Rule: Anime titles", rule_id: 6, origin: "rule", origin_label: ""},
            {id: 3, reason: "Jellyfin: kids", rule_id: 0, origin: "jellyfin", origin_label: "Jellyfin"},
            {id: 4, reason: "Rule: Anime titles, Jellyfin: both", rule_id: 6, origin: null, origin_label: ""},
        ],
        exclude_url: "/ui/title/42/tags/exclude-rule",
        target: "#title-tags-42",
    })}</script>
  </form>
</div>`;

/** @param {string} host @returns {Array<{source: string, title: string, count: string, chips: string[]}>} */
function drawnSections(host) {
    return Array.from(document.querySelectorAll(`${host} .title-tag-editor-source`), (section) => ({
        source: /** @type {HTMLElement} */ (section).dataset.ttagSource || "",
        title: section.querySelector(".title-tag-editor-source-title")?.textContent || "",
        count: section.querySelector(".title-tag-editor-source-count")?.textContent || "",
        chips: Array.from(section.querySelectorAll(".token-field-label"), (label) => label.textContent || ""),
    }));
}

describe("the editor by source", () => {
    beforeEach(() => {
        window.htmx = {ajax: vi.fn()};
        document.body.innerHTML = BY_SOURCE;
        modal.initTitleTagEditorPicker();
    });

    it("draws your tags and a rule's under the search, and an app's and several sources' after the app sections", () => {
        expect(drawnSections("[data-title-tag-sources]")).toEqual([
            {source: "manual", title: "Added by you", count: "1", chips: ["Mine"]},
            {source: "rule", title: "Assigned by a rule", count: "1", chips: ["Ruled"]},
        ]);
        expect(drawnSections("[data-title-tag-sources-after]")).toEqual([
            {source: "jellyfin", title: "From Jellyfin", count: "1", chips: ["Kids"]},
            {source: "several", title: "From several sources", count: "1", chips: ["Both"]},
        ]);
        // The search holds no token of its own.
        expect(document.querySelector("#title-tag-editor-picker .token-field-token")).toBeNull();
    });

    it("carries no wand on any chip, because each heading names the source", () => {
        expect(document.querySelector(".title-tag-dialog-backdrop .title-tag-chip-auto")).toBeNull();
        expect(document.querySelector('[data-ttag-source="rule"] .title-tag-editor-source-aside')?.textContent).toBe("Remove a tag to keep its rule off this title");
        expect(document.querySelector('[data-ttag-source="jellyfin"] .title-tag-editor-source-aside')?.textContent).toBe("Changed in Jellyfin");
    });

    it("gives the rule's chip and yours a remove control, and the app's and several sources' none", () => {
        const removable = (source) => document.querySelector(`[data-ttag-source="${source}"] .token-field-remove`) !== null;

        expect([removable("manual"), removable("rule"), removable("jellyfin"), removable("several")]).toEqual([true, true, false, false]);
    });

    it("adds a picked tag to Added by you and posts it", async () => {
        await pickInLibrary("Spare");

        expect(drawnSections("[data-title-tag-sources]")[0].chips).toEqual(["Mine", "Spare"]);
        const posted = Array.from(document.querySelectorAll('#title-tag-editor-picker input[type="hidden"][name]'), (input) => input.value);
        expect(posted).toEqual(["1", "5"]);
    });

    it("drops a section once its last tag is removed", () => {
        document.querySelector('[data-ttag-source="manual"] .token-field-remove')?.dispatchEvent(new MouseEvent("click", {bubbles: true, cancelable: true}));

        expect(document.querySelector('[data-ttag-source="manual"]')).toBeNull();
        expect(document.querySelectorAll('#title-tag-editor-picker input[type="hidden"][name]')).toHaveLength(0);
    });

    it("moves focus to the search when a focused remove control takes the last tag of yours", () => {
        const remove = /** @type {HTMLButtonElement} */ (document.querySelector('[data-ttag-source="manual"] .token-field-remove'));
        remove.focus();
        remove.click();

        expect(document.activeElement).toBe(document.querySelector("#title-tag-editor-picker .token-field-text"));
    });

    it("moves focus to the next tag's remove control when a focused one takes a tag of yours", async () => {
        await pickInLibrary("Spare");
        const first = /** @type {HTMLButtonElement} */ (document.querySelector('[data-ttag-source="manual"] .token-field-remove'));
        first.focus();
        first.click();

        expect(document.activeElement).toBe(document.querySelector('[data-ttag-source="manual"] .token-field-remove'));
        expect(document.activeElement?.getAttribute("aria-label")).toBe("Remove \u2068Spare\u2069");
    });

    it("shows each tag of the add menu as its chip", async () => {
        const input = /** @type {HTMLInputElement} */ (document.querySelector("#title-tag-editor-picker .token-field-text"));
        input.focus();
        input.value = "Spa";
        input.dispatchEvent(new Event("input", {bubbles: true}));
        await vi.waitFor(() => expect(document.querySelector("#title-tag-editor-picker [role='option']")).not.toBeNull());

        const chip = document.querySelector("#title-tag-editor-picker [role='option'] .menu-item-label > .title-tag-chip");
        expect(chip?.textContent).toBe("Spare");
        expect(chip?.querySelector(".title-tag-chip-dot")).not.toBeNull();
    });
});

/** A Sonarr Main section, as TitleAppTagEditor builds it, for an editor with app sections. */
const SONARR = {
    connection_id: 4,
    name: "Sonarr Main",
    type: "sonarr",
    tag_noun: "tag",
    normalize_names: true,
    hidden_tags: [{mapping_id: 30, remote_key: "3", label: "Dont DL X265", color: "", icon: ""}],
    refused_pushes: [],
    options: [
        {
            remote_key: "3", remote_name: "dont-dl-x265", label: "Dont DL X265", color: "", icon: "", current: true, linked_tag: 12,
            links: [{mapping_id: 30, tag_id: 12, direction: "bidirectional", enabled: true, hidden: true}],
            add_warnings: [], remove_warnings: [],
        },
        {
            remote_key: "5", remote_name: "dual-audio-only", label: "dual-audio-only", color: "", icon: "", current: true, linked_tag: null,
            links: [], add_warnings: [], remove_warnings: ["Sonarr Main uses this tag for 1 delay profile."],
        },
        {
            remote_key: "8", remote_name: "anime", label: "Anime", color: "", icon: "", current: false, linked_tag: 7,
            links: [{mapping_id: 31, tag_id: 7, direction: "bidirectional", enabled: true, hidden: false}],
            add_warnings: [], remove_warnings: [],
        },
    ],
};

/** The editor with a Sonarr Main section, a refused add on it and the given results. */
function appEditor({selected = [], results = []} = {}) {
    return `
<div id="title-tag-dialog-mount">
<div class="modal-backdrop title-tag-dialog-backdrop" data-title-tag-dialog>
  <div class="modal-content">
  <form class="title-tag-editor-form" data-commit-when-changed>
    <div id="title-tag-editor-picker"></div>
    <div data-app-tag-section="4">
      <div data-app-tag-picker="4"></div>
      <div data-app-tag-warnings></div>
      <div class="inline-status inline-status--sm" role="alert" data-app-tag-status></div>
      <div class="title-tag-editor-refused"><button type="button" data-app-tag-readd="8">Add again</button></div>
    </div>
    <div data-app-tag-result><div class="callout-body"><p><button type="button" data-app-tag-hide="30">Hide on this title</button></p></div></div>
    <script type="application/json" id="title-tag-editor-config">${JSON.stringify({
        name: "tag_ids[]",
        options: [{id: 7, label: "Anime", color: "", icon: ""}, {id: 9, label: "Kids", color: "", icon: ""}],
        selected: selected,
        locked: [],
        exclude_url: "/ui/title/42/tags/exclude-rule",
        target: "#title-tags-42",
        connections: [SONARR],
        results: results,
        hide_url: "/ui/title/42/tags/hide?edit=1",
        show_url: "/ui/title/42/tags/show?edit=1",
        dialog_target: "#title-tag-dialog-mount",
    })}</script>
    <button type="submit" disabled>Save tags</button>
  </form>
  </div>
</div>
</div>`;
}

/** What the form would post, by name. */
function posted() {
    const form = /** @type {HTMLFormElement} */ (document.querySelector(".title-tag-editor-form"));
    const data = new FormData(form);
    return {tags: data.getAll("tag_ids[]"), apps: String(data.get("app_tag_changes") || "")};
}

/** @param {string} label */
function removeAppToken(label) {
    const token = Array.from(document.querySelectorAll("[data-app-tag-picker] .token-field-token"))
        .find((node) => node.querySelector(".token-field-label")?.textContent === label);
    token?.querySelector(".token-field-remove")?.dispatchEvent(new MouseEvent("click", {bubbles: true, cancelable: true}));
}

/** Picks a tag in this library's picker through its menu. */
async function pickInLibrary(label) {
    const input = /** @type {HTMLInputElement} */ (document.querySelector("#title-tag-editor-picker .token-field-text"));
    input.focus();
    input.value = label;
    input.dispatchEvent(new Event("input", {bubbles: true}));
    await new Promise((resolve) => {
        setTimeout(resolve, 250);
    });
    const row = Array.from(document.querySelectorAll("#title-tag-editor-picker [role='option']")).find((node) => node.textContent === label);
    row?.dispatchEvent(new MouseEvent("mousedown", {bubbles: true, cancelable: true}));
}

describe("the editor's app sections", () => {
    beforeEach(() => {
        window.htmx = {ajax: vi.fn()};
    });

    it("posts no app change while nothing is staged", () => {
        document.body.innerHTML = appEditor({selected: [9]});
        modal.initTitleTagEditorPicker();

        expect(posted()).toEqual({tags: ["9"], apps: ""});
    });

    it("moves a tag picked here with a Both Ways link into the app's section", async () => {
        document.body.innerHTML = appEditor();
        modal.initTitleTagEditorPicker();

        await pickInLibrary("Anime");

        expect(posted()).toEqual({tags: [], apps: JSON.stringify([{connection_id: 4, add: ["8"], remove: [], create: []}])});
        const notice = document.querySelector("#title-tag-editor-picker + [role='status']");
        expect(notice?.textContent).toBe("Save adds \u2068Anime\u2069 to \u2068Sonarr Main\u2069, because its link there runs both ways.");

        removeAppToken("Anime");

        expect(posted()).toEqual({tags: [], apps: ""});
        expect(notice?.textContent).toBe("");
    });

    it("keeps a tag this library gives the title by hand where it is", async () => {
        document.body.innerHTML = appEditor({selected: [7]});
        modal.initTitleTagEditorPicker();

        document.querySelector("#title-tag-editor-picker .token-field-remove")?.dispatchEvent(new MouseEvent("click", {bubbles: true, cancelable: true}));
        await pickInLibrary("Anime");

        expect(posted()).toEqual({tags: ["7"], apps: ""});
    });

    it("posts a removal from the app beside the tags here", () => {
        document.body.innerHTML = appEditor({selected: [9]});
        modal.initTitleTagEditorPicker();

        removeAppToken("dual-audio-only");

        expect(posted()).toEqual({tags: ["9"], apps: JSON.stringify([{connection_id: 4, add: [], remove: ["5"], create: []}])});
        expect(document.querySelector("[data-app-tag-warnings]")?.textContent).toContain("Sonarr Main uses this tag for 1 delay profile.");
    });

    it("offers a refused add again in its section", () => {
        document.body.innerHTML = appEditor();
        modal.initTitleTagEditorPicker();

        /** @type {HTMLButtonElement} */ (document.querySelector("[data-app-tag-readd]")).click();

        expect(JSON.parse(posted().apps)).toEqual([{connection_id: 4, add: ["8"], remove: [], create: []}]);
    });

    it("stages a failed write again and enables Save, and leaves a reverted one saved", async () => {
        document.body.innerHTML = appEditor({results: [
            {connection_id: 4, tag_key: "5", tag_label: "dual-audio-only", operation: "remove", status: "failed", created: false},
            {connection_id: 4, tag_key: "", tag_label: "phase-five", operation: "add", status: "failed", created: true},
            {connection_id: 4, tag_key: "8", tag_label: "anime", operation: "add", status: "reverted", created: false},
        ]});
        modal.initTitleTagEditorPicker();

        expect(JSON.parse(posted().apps)).toEqual([{connection_id: 4, add: [], remove: ["5"], create: ["phase-five"]}]);
        await vi.waitFor(() => expect(document.querySelector('button[type="submit"]').disabled).toBe(false));
    });

    it("posts Show here with the link's id and stages the unsaved choice on the editor it answers with", () => {
        document.body.innerHTML = appEditor({selected: [9]});
        modal.initTitleTagEditorPicker();
        removeAppToken("dual-audio-only");

        /** @type {HTMLButtonElement} */ (document.querySelector("[data-app-tag-show]")).click();

        expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/title/42/tags/show?edit=1", {
            target: "#title-tag-dialog-mount",
            swap: "innerHTML",
            values: {_csrf: "test-csrf", mapping_id: "30"},
        });
        document.body.innerHTML = appEditor({selected: [9]});
        modal.initTitleTagEditorPicker();
        expect(JSON.parse(posted().apps)).toEqual([{connection_id: 4, add: [], remove: ["5"], create: []}]);
    });

    it("keeps a refused Show here's reason in its section", () => {
        document.body.innerHTML = appEditor();
        modal.initTitleTagEditorPicker();
        const mount = /** @type {HTMLElement} */ (document.getElementById("title-tag-dialog-mount"));

        /** @type {HTMLButtonElement} */ (document.querySelector("[data-app-tag-show]")).click();
        mount.dispatchEvent(new CustomEvent("htmx:afterRequest", {
            bubbles: true,
            detail: {elt: mount, xhr: {status: 422, responseText: "<div class=\"empty-state\"><p>Lab Sonarr did not answer.</p></div>"}},
        }));

        expect(document.querySelector("[data-app-tag-status]")?.textContent).toBe("Lab Sonarr did not answer.");
    });

    it("posts Hide on this title and says why when it is refused", () => {
        document.body.innerHTML = appEditor();
        modal.initTitleTagEditorPicker();
        const mount = /** @type {HTMLElement} */ (document.getElementById("title-tag-dialog-mount"));

        /** @type {HTMLButtonElement} */ (document.querySelector("[data-app-tag-hide]")).click();
        mount.dispatchEvent(new CustomEvent("htmx:afterRequest", {bubbles: true, detail: {elt: mount, xhr: {status: 422, responseText: ""}}}));

        expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/title/42/tags/hide?edit=1", expect.objectContaining({
            values: {_csrf: "test-csrf", mapping_id: "30"},
        }));
        expect(document.querySelector("[data-app-tag-hide-status]")?.textContent).toBe("Could not hide the tag on this title.");
    });
});
