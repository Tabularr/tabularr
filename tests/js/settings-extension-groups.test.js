/**
 * Mirrors: web/assets/js/app/settings-extension-groups.js
 *
 * The Extension groups card adds and edits a group through delegated actions, and every
 * successful change forgets the extension catalog, so the extension fields' next menu offers
 * the group as it now stands.
 */
import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {installActionDelegation} from "app/actions";
import {forgetCatalogAfterGroupRequest, mutateExtensionGroup} from "app/settings-extension-groups";
import {clearValueCatalogCache, loadedValueCatalog, prefetchValueCatalogs} from "app/value-catalogs";

const askWhatASaveRetires = vi.hoisted(() => vi.fn());
vi.mock("app/settings-scanning", () => ({askWhatASaveRetires}));

installActionDelegation();

const CARD = `
    <div id="extension-groups-settings" class="card">
        <table><tbody>
            <tr id="extension-group-row-video">
                <td><input id="extension-group-edit-exts-video" value="mkv, mp4"></td>
                <td><button type="button" id="save" data-action="extension-groups.save" data-group="video">Save</button></td>
            </tr>
            <tr>
                <td><input id="extension-group-new-name" value="anime"></td>
                <td><input id="extension-group-new-exts" value="mkv, ass"></td>
                <td><button type="button" id="add" data-action="extension-groups.add">Add</button></td>
            </tr>
        </tbody></table>
    </div>`;

/** @type {ReturnType<typeof vi.fn>} */
let fetchMock;

/** Loads an extension catalog, so a test can see it forgotten. */
async function loadCatalog() {
    fetchMock.mockImplementationOnce(async () => ({ok: true, json: async () => ({catalogs: {extension: {entries: [{value: "mkv", label: "mkv"}], library: null}}})}));
    await prefetchValueCatalogs(["extension"]);
    expect(loadedValueCatalog("extension")).not.toBeNull();
}

/** @param {number} status @param {string} html */
function answer(status, html) {
    fetchMock.mockImplementationOnce(async () => ({ok: status < 400, status, text: async () => html}));
}

beforeEach(() => {
    askWhatASaveRetires.mockReset();
    clearValueCatalogCache();
    document.body.innerHTML = CARD;
    fetchMock = vi.fn();
    vi.stubGlobal("fetch", fetchMock);
    window.htmx = /** @type {*} */ ({process: vi.fn()});
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe("the card's actions", () => {
    it("Save puts the edited list to the group and the answer in place of the card", async () => {
        await loadCatalog();
        askWhatASaveRetires.mockResolvedValue(true);
        answer(200, '<div id="extension-groups-settings" class="card">saved</div>');

        document.getElementById("save")?.click();
        await vi.waitFor(() => expect(document.getElementById("extension-groups-settings")?.textContent).toBe("saved"));

        const [url, init] = fetchMock.mock.calls[1];
        expect(url).toBe("/ui/settings/extension-groups/video");
        expect(init.method).toBe("PUT");
        expect(new URLSearchParams(init.body).get("extensions")).toBe("mkv, mp4");
        expect(loadedValueCatalog("extension")).toBeNull();
        expect(window.htmx.process).toHaveBeenCalledWith(document.getElementById("extension-groups-settings"));
    });

    it("Save counts the files the new list retires first, and puts nothing on a no", async () => {
        askWhatASaveRetires.mockResolvedValue(false);

        document.getElementById("save")?.click();
        await vi.waitFor(() => expect(askWhatASaveRetires).toHaveBeenCalledTimes(1));
        await Promise.resolve();

        expect(askWhatASaveRetires).toHaveBeenCalledWith("/ui/settings/scanning/extension-group-preview", {name: "video", extensions: "mkv, mp4"}, "Save Extension Group");
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it("asks once for a Save pressed twice", async () => {
        /** @type {(save: boolean) => void} */
        let settle = () => {};
        askWhatASaveRetires.mockImplementation(() => new Promise((resolve) => { settle = resolve; }));

        document.getElementById("save")?.click();
        document.getElementById("save")?.click();

        expect(askWhatASaveRetires).toHaveBeenCalledTimes(1);
        settle(false);
        await vi.waitFor(() => expect(fetchMock).not.toHaveBeenCalled());
    });

    it("Add posts the new name and list", async () => {
        answer(200, '<div id="extension-groups-settings">added</div>');

        document.getElementById("add")?.click();
        await vi.waitFor(() => expect(document.getElementById("extension-groups-settings")?.textContent).toBe("added"));

        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe("/ui/settings/extension-groups");
        expect(init.method).toBe("POST");
        const body = new URLSearchParams(init.body);
        expect([body.get("name"), body.get("extensions")]).toEqual(["anime", "mkv, ass"]);
    });

    it("keeps the rows and the catalog on a refusal, and shows the server's message above the table", async () => {
        await loadCatalog();
        answer(422, '<div id="extension-groups-settings"><div class="callout callout--danger" role="alert">No extensions given.</div><table></table></div>');

        await mutateExtensionGroup("/ui/settings/extension-groups", "POST", {name: "x", extensions: ""});

        const card = /** @type {HTMLElement} */ (document.getElementById("extension-groups-settings"));
        expect(card.querySelector(".callout")?.textContent).toBe("No extensions given.");
        expect(card.firstElementChild?.classList.contains("callout")).toBe(true);
        expect(document.getElementById("extension-group-new-name")).not.toBeNull();
        expect(loadedValueCatalog("extension")).not.toBeNull();
    });
});

describe("a Delete or a Reset through HTMX", () => {
    /** @param {Record<string, unknown>} detail */
    const afterRequest = (detail) => new CustomEvent("htmx:afterRequest", {detail});

    it("forgets the extension catalog once it succeeds", async () => {
        await loadCatalog();

        document.dispatchEvent(afterRequest({successful: true, requestConfig: {verb: "delete", path: "/ui/settings/extension-groups/anime"}}));

        expect(loadedValueCatalog("extension")).toBeNull();
    });

    it("keeps it after a failed request, a read, or a request elsewhere", async () => {
        await loadCatalog();

        forgetCatalogAfterGroupRequest(afterRequest({successful: false, requestConfig: {verb: "delete", path: "/ui/settings/extension-groups/anime"}}));
        forgetCatalogAfterGroupRequest(afterRequest({successful: true, requestConfig: {verb: "get", path: "/ui/settings/extension-groups"}}));
        forgetCatalogAfterGroupRequest(afterRequest({successful: true, requestConfig: {verb: "post", path: "/settings/scanning/save"}}));

        expect(loadedValueCatalog("extension")).not.toBeNull();
    });
});
