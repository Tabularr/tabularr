import {openBuilderFromFixture} from "./builder-catalog-fixture";
/**
 * Escape across real surfaces: each press closes the one on top and nothing behind it.
 *
 * Mirrors: web/assets/js/app/escape-layers.js, and the modules that put their surfaces on it
 *
 * The cases are the ones that broke on the live page while every module's own test passed.
 * An image preview closed the detail panel behind it. Escape in the New tag dialog closed
 * the tag dialog under it and left New tag open. Leaving a builder's preset flyout closed
 * the whole builder. A popover inside Edit tracks took the dialog with it. So each case opens
 * its surfaces through the modules that own them, with page listeners in both phases
 * registered before any of those modules load, and presses the key where focus is.
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

/** @type {number} */
let pageHeard = 0;

/** @param {KeyboardEvent} event */
function pageListener(event) {
    if (event.key === "Escape") {
        pageHeard += 1;
    }
}

/** @type {any} */ let layers;
/** @type {any} */ let detail;
/** @type {any} */ let preview;
/** @type {any} */ let tagPanel;
/** @type {any} */ let tagModal;
/** @type {any} */ let builderModes;
/** @type {any} */ let filterBuilder;
/** @type {any} */ let combobox;
/** @type {any} */ let confirm;
/** @type {any} */ let state;

beforeAll(async () => {
    document.addEventListener("keydown", pageListener, true);
    document.addEventListener("keydown", pageListener);
    Element.prototype.scrollIntoView = vi.fn();
    layers = await import("app/escape-layers");
    detail = await import("app/detail-panel");
    preview = await import("app/preview-modals");
    tagPanel = await import("app/title-tag-panel");
    tagModal = await import("app/title-tag-modal");
    builderModes = await import("app/builder-modes");
    filterBuilder = await import("app/filter-builder");
    combobox = await import("app/combobox");
    confirm = await import("app/confirm");
    state = await import("app/state");
    // initApp() wires the dialog anchor on a real page.
    (await import("app/context-menus")).wireCtxDialogHtmxEvents();
});

beforeEach(() => {
    pageHeard = 0;
    // No request in these cases needs an answer, and one that never settles changes nothing.
    vi.stubGlobal("fetch", vi.fn(() => new Promise(() => {})));
});

afterEach(() => {
    layers.resetEscapeLayersForTests();
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
});

/** Presses Escape where focus is, as a real keypress arrives. */
function pressEscape() {
    const target = document.activeElement instanceof HTMLElement ? document.activeElement : document.body;
    target.dispatchEvent(new KeyboardEvent("keydown", {key: "Escape", bubbles: true, cancelable: true}));
}

describe("a preview over the detail panel", () => {
    it("closes the preview and leaves the panel on its row, which Escape never closes", () => {
        document.body.innerHTML = `<div id="media-detail-panel"></div>`;
        detail.openDetailForFile(5);
        expect(state.appState.activeDetailRowId).toBe(5);
        preview.buildPreviewShell("cover.jpg");

        pressEscape();
        expect(document.getElementById("preview-modal-overlay")).toBeNull();
        expect(state.appState.activeDetailRowId).toBe(5);
        expect(pageHeard).toBe(0);

        pressEscape();
        expect(state.appState.activeDetailRowId).toBe(5);
        expect(pageHeard).toBe(2);
    });
});

describe("the tag dialog, New tag and the icon picker", () => {
    const MOUNT = `<div id="title-tag-dialog-mount"><div class="modal-backdrop title-tag-dialog-backdrop" data-title-tag-dialog>
        <form><div id="title-tag-editor-picker"></div>
        <script type="application/json" id="title-tag-editor-config">{"name":"tag_ids[]","options":[],"selected":[],"locked":[]}</script>
        <button type="button" data-ttag-new-tag>New tag</button></form></div></div>`;
    const NEW_TAG = `<div id="ttag-tag-modal" class="modal-backdrop" hidden><div class="modal-content">
        <form id="ttag-tag-form" data-ttag-media-tag-form>
        <input type="hidden" id="ttag-tag-id"><input type="text" id="ttag-tag-label">
        <div id="ttag-icon-quick-picks"></div>
        <button type="button" id="ttag-icon-more"><span data-icon-picker-preview></span>More icons</button>
        <input type="hidden" id="ttag-tag-icon"><input type="hidden" id="ttag-tag-color">
        <span id="ttag-tag-preview"></span><div class="inline-status" data-ttag-message></div>
        </form></div></div>`;

    it("closes one dialog per press, from the picker down to the detail panel", () => {
        document.body.innerHTML = MOUNT + NEW_TAG;
        tagPanel.initTitleTagPanel();
        tagModal.initSharedTitleTagModal();
        document.getElementById("title-tag-dialog-mount")?.dispatchEvent(new CustomEvent("htmx:afterSwap", {bubbles: true}));
        const tagDialog = () => document.querySelector(".title-tag-dialog-backdrop");
        const newTag = /** @type {HTMLElement} */ (document.getElementById("ttag-tag-modal"));
        const more = /** @type {HTMLElement} */ (document.getElementById("ttag-icon-more"));

        /** @type {HTMLElement} */ (document.querySelector("[data-ttag-new-tag]")).click();
        expect(newTag.hidden).toBe(false);
        more.focus();
        more.click();
        const picker = () => /** @type {HTMLElement|null} */ (document.querySelector("body > .icon-search-panel, body > .icon-picker-panel"));
        expect(more.getAttribute("aria-expanded")).toBe("true");

        pressEscape();
        expect(more.getAttribute("aria-expanded")).toBe("false");
        expect(picker()?.hidden ?? true).toBe(true);
        expect(newTag.hidden).toBe(false);
        expect(tagDialog()).not.toBeNull();

        pressEscape();
        expect(newTag.hidden).toBe(true);
        expect(tagDialog()).not.toBeNull();

        pressEscape();
        expect(tagDialog()).toBeNull();
        expect(pageHeard).toBe(0);
    });
});

describe("a builder's preset flyout", () => {
    it("closes the flyout and leaves the builder open", async () => {
        document.body.innerHTML = `<div id="filter-builder-modal" hidden>
            <div class="shared-builder-hamburger"><button type="button" class="shared-builder-hamburger-btn">Presets</button>
                <div id="filter-builder-hamburger-menu" hidden><button type="button">New Preset</button></div></div>
            <button id="filter-builder-delete-btn"></button><input id="filter-builder-name" value="">
            <input id="filter-builder-preset-id" value="">
            <div id="filter-builder-preset-combo"></div><div id="filter-builder-rows"></div></div>`;
        combobox.createComboBox({
            container: document.getElementById("filter-builder-preset-combo"),
            options: [{value: "6", label: "ASS Subs"}],
            selectedValue: "6",
            registryId: "filter-builder-preset-combo",
        });
        state.appState.filterPresets = [{id: "6", name: "ASS Subs", rules: []}];
        await openBuilderFromFixture("filter", () => filterBuilder.openFilterBuilderWithRules([{source: "video", field: "codec_id", operator: "contains", values: ["hevc"]}]));
        const modal = /** @type {HTMLElement} */ (document.getElementById("filter-builder-modal"));
        const menu = /** @type {HTMLElement} */ (document.getElementById("filter-builder-hamburger-menu"));
        const button = /** @type {HTMLElement} */ (document.querySelector(".shared-builder-hamburger-btn"));
        expect(modal.hidden).toBe(false);
        button.focus();
        builderModes.toggleBuilderHamburger("filter");
        expect(menu.hidden).toBe(false);

        pressEscape();
        expect(menu.hidden).toBe(true);
        expect(modal.hidden).toBe(false);
        expect(document.activeElement).toBe(button);

        pressEscape();
        expect(modal.hidden).toBe(true);
        expect(pageHeard).toBe(0);
    });
});

describe("Edit tracks in the dialog anchor", () => {
    /** Swaps a dialog into the anchor the way HTMX does. */
    function swapInDialog() {
        document.body.innerHTML = `<button id="opener">Edit tracks</button><div id="ctx-dialog-anchor"></div>`;
        /** @type {HTMLElement} */ (document.getElementById("opener")).focus();
        const anchor = /** @type {HTMLElement} */ (document.getElementById("ctx-dialog-anchor"));
        anchor.innerHTML = `<div class="modal-backdrop"><div class="modal-content" role="dialog">
            <div id="preset-combo"></div></div></div>`;
        anchor.dispatchEvent(new CustomEvent("htmx:afterSwap", {bubbles: true}));
        return anchor;
    }

    it("closes a menu inside the dialog first and the dialog on the next press", () => {
        const anchor = swapInDialog();
        combobox.createComboBox({
            container: document.getElementById("preset-combo"),
            options: [{value: "a", label: "Anime dual audio"}, {value: "b", label: "Foreign"}],
            selectedValue: "a",
        });
        const input = /** @type {HTMLInputElement} */ (anchor.querySelector(".combobox-input"));
        input.focus();
        input.dispatchEvent(new KeyboardEvent("keydown", {key: "ArrowDown", bubbles: true}));
        const menu = /** @type {HTMLElement} */ (anchor.querySelector(".combobox-menu"));
        expect(menu.hidden).toBe(false);

        pressEscape();
        expect(menu.hidden).toBe(true);
        expect(anchor.querySelector(".modal-backdrop")).not.toBeNull();

        pressEscape();
        expect(anchor.querySelector(".modal-backdrop")).toBeNull();
        expect(document.activeElement?.id).toBe("opener");
        expect(pageHeard).toBe(0);
    });

    it("cancels a confirm raised inside the dialog and leaves the dialog open", async () => {
        const anchor = swapInDialog();
        const answer = confirm.confirmAsk({title: "Delete this Tracks Preset?"});

        pressEscape();

        expect((await answer).confirmed).toBe(false);
        expect(anchor.querySelector(".modal-backdrop")).not.toBeNull();

        pressEscape();
        expect(anchor.querySelector(".modal-backdrop")).toBeNull();
        expect(pageHeard).toBe(0);
    });
});
