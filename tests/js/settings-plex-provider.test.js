/** The Custom Metadata Provider for Plex section: what the page holds of the address, and what Add to Plex posts. */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

const actions = new Map();
const pageInits = [];
const PATH = "/plex-provider/q7YvSecretPart";

vi.mock("app/actions", () => ({registerActions: (map) => Object.entries(map).forEach(([name, run]) => actions.set(name, run))}));
vi.mock("app/page-init", () => ({registerPageInit: (page, run) => pageInits.push([page, run])}));
vi.mock("app/toast", () => ({toast: {info: vi.fn(), success: vi.fn(), error: vi.fn()}}));
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/clipboard", () => ({copyText: vi.fn()}));
vi.mock("app/confirm", () => ({confirmDialog: vi.fn()}));
vi.mock("app/settings-editor-core", () => ({
    openModal: (modal) => { modal.hidden = false; },
    closeModal: (modal) => { modal.hidden = true; },
    wireModalBackdropClose: vi.fn(),
}));

const ROWS = `
    <input id="plex-provider-base" name="plex_provider.host" data-saved-host="">
    <code id="plex-provider-address" data-secret-part="/plex-provider/••••"></code>
    <button data-action="plex-provider.reveal" aria-pressed="false"><i></i></button>
    <div id="plex-provider-status"><button type="button" data-action="plex-provider.requests" aria-controls="plex-provider-requests" aria-expanded="false">Show Recent Requests</button></div>
    <div data-plex-provider-status></div>
    <div id="plex-provider-requests" hidden></div>`;

const DIALOG = `
    <div data-plex-provider-steps="0">
        <div data-plex-provider-view="app">
            <div id="plex-provider-server"><input name="connection" value="plex-1"></div>
            <div id="plex-provider-libraries">
                <input type="checkbox" value="2" data-plex-provider-library>
                <input type="checkbox" value="3" data-plex-provider-library>
            </div>
        </div>
        <div data-plex-provider-view="steps" hidden></div>
        <div data-plex-provider-dialog-status></div>
    </div>
    <button data-action="plex-provider.toggle-steps" data-plex-provider-view="steps" hidden>Back</button>
    <button data-action="plex-provider.toggle-steps" data-plex-provider-view="app">Add It Manually</button>
    <button data-action="plex-provider.add" data-plex-provider-view="app" disabled></button>`;

let request;
let toast;
let copyText;
let confirmDialog;

const settle = () => new Promise((resolve) => { setTimeout(resolve, 0); });
const run = async (name, element = document.body) => {
    actions.get("plex-provider." + name)(element);
    await settle();
};
const address = () => document.getElementById("plex-provider-address").textContent;
const commit = () => document.querySelector("[data-action='plex-provider.add']");
const boxes = () => [...document.querySelectorAll("[data-plex-provider-library]")];

describe("plex provider", () => {
    beforeEach(async () => {
        vi.resetModules();
        actions.clear();
        pageInits.length = 0;
        document.body.innerHTML = `
            <form id="settings-metadata-form" hx-post="/settings/metadata/save"><div id="plex-provider-rows">${ROWS}</div></form>
            <div id="plex-provider-modal" hidden><div class="modal-content"></div></div>`;
        window.htmx = {ajax: vi.fn(), process: vi.fn()};
        ({requestJson: request} = await import("app/json-request"));
        ({toast} = await import("app/toast"));
        ({copyText} = await import("app/clipboard"));
        ({confirmDialog} = await import("app/confirm"));
        request.mockReset().mockResolvedValue({ok: true, data: {data: {path: PATH}}, message: ""});
        copyText.mockReset().mockResolvedValue(true);
        confirmDialog.mockReset().mockResolvedValue(true);
        toast.success.mockReset();
        await import("app/settings-plex-provider");
        pageInits.forEach(([page, init]) => { expect(page).toBe("metadata"); init(); });
    });

    afterEach(() => { document.body.innerHTML = ""; });

    it("opens and closes Recent Requests, which starts closed, and keeps the button's words when the status is read again", async () => {
        const requests = document.getElementById("plex-provider-requests");
        const button = () => document.querySelector("[data-action='plex-provider.requests']");

        await run("requests", button());
        expect([requests.hidden, button().getAttribute("aria-expanded"), button().textContent]).toEqual([false, "true", "Hide Recent Requests"]);

        const status = document.getElementById("plex-provider-status");
        status.innerHTML = `<button type="button" data-action="plex-provider.requests" aria-controls="plex-provider-requests" aria-expanded="false">Show Recent Requests</button>`;
        status.dispatchEvent(new Event("htmx:afterSettle", {bubbles: true}));
        expect([button().getAttribute("aria-expanded"), button().textContent]).toEqual(["true", "Hide Recent Requests"]);

        await run("requests", button());
        expect([requests.hidden, button().getAttribute("aria-expanded"), button().textContent]).toEqual([true, "false", "Show Recent Requests"]);
    });

    /** No address is saved, so the empty field shows the page's own as its placeholder, which the address uses. */
    it("starts with the page's own host as the placeholder and no secret part", () => {
        expect(document.getElementById("plex-provider-base").value).toBe("");
        expect(document.getElementById("plex-provider-base").placeholder).toBe(globalThis.location.origin);
        expect(address()).toBe(globalThis.location.origin + "/plex-provider/••••");
        expect(request).not.toHaveBeenCalled();
    });

    it("shows the address on request and forgets it on the next press", async () => {
        await run("reveal");
        expect(address()).toBe(globalThis.location.origin + PATH);
        expect(document.querySelector("[data-action='plex-provider.reveal']").getAttribute("aria-pressed")).toBe("true");

        await run("reveal");
        expect(address()).not.toContain("SecretPart");
        expect(document.body.innerHTML).not.toContain("SecretPart");
        expect(request).toHaveBeenCalledTimes(1);
    });

    /** A host typed and not saved is not what Plex is given, so Copy uses the saved one. */
    it("copies the whole address under the saved host, not the one typed and not saved, and shows nothing", async () => {
        const field = document.getElementById("plex-provider-base");
        field.dataset.savedHost = "http://192.0.2.20:7676/";
        field.value = "http://192.0.2.99:1";
        await run("copy");

        expect(copyText).toHaveBeenCalledWith("http://192.0.2.20:7676" + PATH);
        expect(document.body.innerHTML).not.toContain("SecretPart");
    });

    /** A Save that went through moves the saved host on, and the address follows it at once. */
    it("follows the host a successful page Save posted", () => {
        const form = document.getElementById("settings-metadata-form");
        const status = document.createElement("span");
        const saved = (host, successful = true) => form.dispatchEvent(new CustomEvent("htmx:afterRequest", {bubbles: true, detail: {
            successful, target: status, requestConfig: {path: "/settings/metadata/save", parameters: {"plex_provider.host": host}},
        }}));

        saved("http://192.0.2.30:7676");
        expect(address()).toBe("http://192.0.2.30:7676/plex-provider/••••");

        saved("http://192.0.2.31:7676", false);
        expect(address()).toBe("http://192.0.2.30:7676/plex-provider/••••");

        saved("");
        expect(address()).toBe(globalThis.location.origin + "/plex-provider/••••");
    });

    it("says so when the address cannot be read or copied", async () => {
        request.mockResolvedValue({ok: false, data: null, message: "The Tabularr Metadata Provider is off."});
        await run("copy");
        expect(document.querySelector("[data-plex-provider-status]").textContent).toContain("The Tabularr Metadata Provider is off.");
        expect(copyText).not.toHaveBeenCalled();

        request.mockResolvedValue({ok: true, data: {data: {path: PATH}}, message: ""});
        copyText.mockResolvedValue(false);
        await run("copy");
        expect(document.querySelector("[data-plex-provider-status]").textContent).toContain("could not be copied");
    });

    it("hides the address again when the rows are drawn anew", async () => {
        await run("reveal");
        const rows = document.getElementById("plex-provider-rows");
        rows.innerHTML = ROWS;
        rows.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));

        expect(address()).toBe(globalThis.location.origin + "/plex-provider/••••");
    });

    it("replaces the address after a confirmation alone, and copies the new one", async () => {
        confirmDialog.mockResolvedValueOnce(false);
        await run("replace");
        expect(request).not.toHaveBeenCalled();

        const refreshed = vi.fn();
        document.getElementById("plex-provider-status").addEventListener("refresh", refreshed);
        await run("reveal");
        await run("replace");
        expect(request).toHaveBeenLastCalledWith("/settings/connections/plex-provider/replace", {json: {}});
        expect(copyText).toHaveBeenCalledWith(globalThis.location.origin + PATH);
        expect(address()).not.toContain("SecretPart");
        expect(refreshed).toHaveBeenCalledTimes(1);
    });

    it("turns Add to Plex on once a library is checked, and posts the checked ones alone", async () => {
        await openDialog();
        expect(commit().disabled).toBe(true);
        boxes()[1].checked = true;
        await run("sync");
        expect(commit().disabled).toBe(false);

        request.mockResolvedValue({ok: true, data: {data: {changed: ["Anime"], failed: []}}, message: ""});
        await run("add", commit());
        expect(request).toHaveBeenCalledWith("/settings/connections/plex-provider/add", {json: {connection: "plex-1", base: globalThis.location.origin, libraries: ["3"]}});

        document.getElementById("plex-provider-base").dataset.savedHost = "http://192.0.2.20:7676";
        boxes()[1].checked = true;
        await run("add", commit());
        expect(request).toHaveBeenLastCalledWith("/settings/connections/plex-provider/add", {json: {connection: "plex-1", base: "http://192.0.2.20:7676", libraries: ["3"]}});
        expect(document.getElementById("plex-provider-modal").hidden).toBe(true);
        expect(toast.success).toHaveBeenCalledWith("Anime uses the Tabularr Metadata Provider now.");
    });

    it("needs no library where one has the agent already", async () => {
        await openDialog();
        boxes()[0].dataset.plexProviderAdded = "";
        await run("sync");
        expect(commit().disabled).toBe(false);

        request.mockResolvedValue({ok: true, data: {data: {changed: [], failed: []}}, message: ""});
        await run("add", commit());
        expect(toast.success).toHaveBeenCalledWith("Plex has the new address.");
    });

    it("says which agents took their new name when no library was checked", async () => {
        await openDialog();
        boxes()[0].dataset.plexProviderAdded = "";
        await run("sync");

        request.mockResolvedValue({ok: true, data: {data: {changed: [], failed: [], renamed: ["Tabularr Metadata Provider (TV Shows)", "Tabularr Metadata Provider (Movies)"]}}, message: ""});
        await run("add", commit());
        expect(toast.success).toHaveBeenCalledWith("Plex now names the agents Tabularr Metadata Provider (TV Shows) and Tabularr Metadata Provider (Movies).");
    });

    it("stays off without the permission", async () => {
        await openDialog();
        document.getElementById("plex-provider-libraries").insertAdjacentHTML("beforeend", "<p data-plex-provider-refused></p>");
        boxes()[0].checked = true;
        await run("sync");
        expect(commit().disabled).toBe(true);
    });

    it("keeps the dialog open and says why when Plex refuses or a library is left", async () => {
        await openDialog();
        boxes()[0].checked = true;
        request.mockResolvedValueOnce({ok: false, data: null, message: "Plex answered 400."});
        await run("add", commit());
        expect(document.querySelector("[data-plex-provider-dialog-status]").textContent).toContain("Plex answered 400.");
        expect(commit().disabled).toBe(false);

        request.mockResolvedValueOnce({ok: true, data: {data: {changed: [], failed: [{library: "TV", reason: "Plex did not keep the agent."}]}}, message: ""});
        await run("add", commit());
        expect(document.querySelector("[data-plex-provider-dialog-status]").textContent).toContain("TV: Plex did not keep the agent.");
        expect(document.getElementById("plex-provider-modal").hidden).toBe(false);
    });

    it("names the libraries that changed, reads the list again, and brings the reason into view when only some are left", async () => {
        await openDialog();
        const status = document.querySelector("[data-plex-provider-dialog-status]");
        status.scrollIntoView = vi.fn();
        boxes()[0].checked = true;
        boxes()[1].checked = true;
        window.htmx.ajax.mockClear();
        request.mockResolvedValueOnce({ok: true, data: {data: {changed: ["PPT"], failed: [{library: "Films", reason: "Plex answered HTTP 400."}]}}, message: ""});

        await run("add", commit());

        expect(status.textContent).toContain("Films: Plex answered HTTP 400.");
        expect(status.scrollIntoView).toHaveBeenCalledWith({block: "nearest"});
        expect(toast.success).toHaveBeenCalledWith("PPT uses the Tabularr Metadata Provider now.");
        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/partials/settings/plex-provider/libraries?connection=plex-1",
            {target: document.getElementById("plex-provider-libraries"), swap: "innerHTML"});
        expect(document.getElementById("plex-provider-modal").hidden).toBe(false);
    });

    it("turns the dialog to the steps and back", async () => {
        await openDialog();
        await run("toggle-steps");
        const hidden = () => [...document.querySelectorAll("[data-plex-provider-view]")].map((part) => part.dataset.plexProviderView + ":" + part.hidden);
        // Back shows alone with the steps, and Add It Manually and Add to Plex with the libraries.
        expect(hidden()).toEqual(["app:true", "steps:false", "steps:false", "app:true", "app:true"]);
        await run("toggle-steps");
        expect(hidden()).toEqual(["app:false", "steps:true", "steps:true", "app:false", "app:false"]);
    });

    it("asks before the Tabularr Metadata Provider turns on, sends the switch on Turn On, and turns it off again on Cancel", async () => {
        document.body.insertAdjacentHTML("beforeend", `<template id="plex-provider-turn-on"><p data-turn-on>What can go wrong</p></template>`);
        document.getElementById("plex-provider-rows").insertAdjacentHTML("afterbegin",
            `<div class="settings-row" data-setting-key="plex_provider.enabled" hx-post="/settings/connections/plex-provider/switch" hx-trigger="change"><input type="checkbox" name="enabled"></div>`);
        const row = document.querySelector('[data-setting-key="plex_provider.enabled"]');
        const box = row.querySelector("input");
        const modal = document.getElementById("plex-provider-modal");
        const ask = () => {
            const issueRequest = vi.fn();
            const event = new CustomEvent("htmx:confirm", {bubbles: true, cancelable: true, detail: {issueRequest}});
            row.dispatchEvent(event);
            return {event, issueRequest};
        };

        box.checked = false;
        expect(ask().event.defaultPrevented).toBe(false);
        expect(modal.hidden).toBe(true);

        box.checked = true;
        let asked = ask();
        expect(asked.event.defaultPrevented).toBe(true);
        expect(modal.hidden).toBe(false);
        expect(modal.querySelector("[data-turn-on]")).not.toBeNull();
        await run("close");
        expect([modal.hidden, box.checked, asked.issueRequest.mock.calls.length]).toEqual([true, false, 0]);

        box.checked = true;
        asked = ask();
        await run("turn-on");
        expect([modal.hidden, box.checked]).toEqual([true, true]);
        expect(asked.issueRequest).toHaveBeenCalledWith(true);
    });

    it("opens the steps straight from Last Asked", async () => {
        await run("steps");
        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/partials/settings/plex-provider/dialog?steps=1", expect.anything());
    });
});

async function openDialog() {
    await run("open");
    document.querySelector("#plex-provider-modal .modal-content").innerHTML = DIALOG;
    await run("sync");
}
