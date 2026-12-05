/**
 * The Delete Tag and Unlink confirms of the Title Tags page: each asks the question the
 * server wrote and posts the answer where its view expects it.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/confirm", () => ({confirmAsk: vi.fn(), confirmDialog: vi.fn()}));
vi.mock("app/toast", () => ({toast: {error: vi.fn(), success: vi.fn(), info: vi.fn(), warning: vi.fn()}}));

/** @type {any} */ let confirmModule;
/** @type {any} */ let confirms;
/** @type {any} */ let toastModule;

/** A fetch that answers every request with one JSON body. */
function answer(body, status = 200) {
    global.fetch = vi.fn().mockResolvedValue({ok: status < 300, status, json: () => Promise.resolve(body)});
}

/** The page's pane state, which every pane post carries. */
function paneState() {
    document.body.innerHTML = `<div id="ttag-pane-state"><input name="view" value="app:1"><input name="state" value="all"></div>`;
}

beforeEach(async () => {
    vi.resetModules();
    confirmModule = await import("app/confirm");
    toastModule = await import("app/toast");
    confirms = await import("app/settings-title-tags-confirms");
    window.htmx = {ajax: vi.fn()};
    paneState();
});

afterEach(() => {
    delete window.htmx;
    vi.clearAllMocks();
});

describe("Delete Tag", () => {
    it("posts the delete with the pane state and each checked link to clear", async () => {
        answer({ok: true, blocked: false, confirm: {title: "Delete Tag"}});
        confirmModule.confirmAsk.mockResolvedValue({
            confirmed: true, checkboxChecked: false,
            toggles: {"clear_remote:3": true, "clear_remote:4": false, other: true},
        });

        await confirms.confirmTagDelete("7");

        expect(global.fetch).toHaveBeenCalledWith("/ui/tags/delete-preview?id=7", expect.anything());
        expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/delete", {
            target: "#ttag-pane",
            swap: "outerHTML",
            values: {_csrf: "test-csrf", view: "app:1", state: "all", id: "7", "clear_remote[]": ["3"]},
        });
    });

    it("posts nothing when the answer is no", async () => {
        answer({ok: true, blocked: false, confirm: {title: "Delete Tag"}});
        confirmModule.confirmAsk.mockResolvedValue({confirmed: false, checkboxChecked: false, toggles: {}});

        await confirms.confirmTagDelete("7");

        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    it("opens Merge Into for a tag something matches on, and never posts the delete", async () => {
        answer({ok: true, blocked: true, merge_url: "/partials/tags/editor/7/merge", confirm: {okLabel: "Merge Into…"}});
        confirmModule.confirmAsk.mockResolvedValue({confirmed: true, checkboxChecked: false, toggles: {}});

        await confirms.confirmTagDelete("7");

        expect(confirmModule.confirmAsk).toHaveBeenCalledWith({okLabel: "Merge Into…"});
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/partials/tags/editor/7/merge", {target: "#ctx-dialog-anchor", swap: "innerHTML"});
    });

    it("says why when the tag cannot be loaded, and asks nothing", async () => {
        answer({ok: false, error: "This tag no longer exists."}, 404);

        await confirms.confirmTagDelete("7");

        expect(toastModule.toast.error).toHaveBeenCalledWith("This tag no longer exists.");
        expect(confirmModule.confirmAsk).not.toHaveBeenCalled();
    });
});

describe("Unlink", () => {
    it("asks once about the links selected on the Imported list and posts them together", async () => {
        answer({ok: true, confirm: {title: "Unlink 2 Tags from Sonarr A"}});
        confirmModule.confirmAsk.mockResolvedValueOnce({confirmed: true, checkboxChecked: true, toggles: {}});

        await confirms.confirmUnlinkSelected("1", ["10", "11"]);

        expect(global.fetch).toHaveBeenCalledWith("/ui/tags/unlink-preview?connection_id=1&mapping_ids%5B%5D=10&mapping_ids%5B%5D=11", expect.anything());
        expect(confirmModule.confirmAsk).toHaveBeenCalledWith({title: "Unlink 2 Tags from Sonarr A"});
        expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/links/unlink", {
            target: "#ttag-pane",
            swap: "outerHTML",
            values: {_csrf: "test-csrf", view: "app:1", state: "all", connection_id: "1", "mapping_ids[]": ["10", "11"], clear_remote: "1"},
        });
    });

    it("posts the unlink to the pane, with the clear only when it is checked", async () => {
        answer({ok: true, confirm: {title: "Unlink from Sonarr A"}});
        confirmModule.confirmAsk
            .mockResolvedValueOnce({confirmed: true, checkboxChecked: false, toggles: {}})
            .mockResolvedValueOnce({confirmed: true, checkboxChecked: true, toggles: {}});

        await confirms.confirmUnlink("1", "7");
        await confirms.confirmUnlink("1", "7");

        expect(global.fetch).toHaveBeenCalledWith("/ui/tags/unlink-preview?connection_id=1&remote_key=7", expect.anything());
        const base = {_csrf: "test-csrf", view: "app:1", state: "all", connection_id: "1", remote_key: "7"};
        expect(window.htmx.ajax).toHaveBeenNthCalledWith(1, "POST", "/ui/tags/links/unlink", {target: "#ttag-pane", swap: "outerHTML", values: base});
        expect(window.htmx.ajax).toHaveBeenNthCalledWith(2, "POST", "/ui/tags/links/unlink", {
            target: "#ttag-pane", swap: "outerHTML", values: {...base, clear_remote: "1"},
        });
    });

    it("asks the editor's question from its button and answers into the link section", async () => {
        const question = {title: "Unlink from Sonarr A", checkbox: {label: "Also remove it from the titles in Sonarr"}};
        document.body.insertAdjacentHTML("beforeend", `<button type="button" id="unlink" data-unlink-url="/ui/tags/editor/1/unlink"
            data-mapping-id="30" data-confirm='${JSON.stringify(question)}'></button>`);
        confirmModule.confirmAsk.mockResolvedValue({confirmed: true, checkboxChecked: true, toggles: {}});

        await confirms.confirmEditorUnlink(document.getElementById("unlink"));

        expect(confirmModule.confirmAsk).toHaveBeenCalledWith(question);
        expect(window.htmx.ajax).toHaveBeenCalledWith("POST", "/ui/tags/editor/1/unlink", {
            target: "#ttag-editor-links",
            swap: "outerHTML",
            values: {_csrf: "test-csrf", mapping_id: "30", clear_remote: "1"},
        });
    });

    it("asks nothing for a button whose question cannot be read", async () => {
        document.body.insertAdjacentHTML("beforeend", `<button type="button" id="unlink" data-confirm="{broken"></button>`);

        await confirms.confirmEditorUnlink(document.getElementById("unlink"));

        expect(confirmModule.confirmAsk).not.toHaveBeenCalled();
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });
});
