/**
 * The shared barrel.
 *
 * Mirrors: web/assets/js/app/shared.js
 *
 * A barrel is only ever wrong in one way: a name silently stops being
 * re-exported, and every importer gets `undefined` instead of an error. There
 * is no build step to catch it, the app is native ES modules, so the check is
 * that each name still arrives, and still arrives from the module that owns it.
 */

import {describe, expect, it} from "vitest";
import * as shared from "app/shared";
import * as core from "app/core";
import * as state from "app/state";
import * as bootstrap from "app/bootstrap";

const FROM_CORE = [
    "SHOW_ALL_FILTER_PRESET_ID",
    "SIMPLE_COLUMN_PRESET_ID",
    "UNSAVED_COLUMN_PRESET_ID",
    "DETAIL_REQUEST_TIMEOUT_MS",
    "VIRTUAL_SCROLL_MAX_CONTENT_PX",
    "escapeHtml",
    "formatSystemPresetLabel",
    "extractErrorMessage",
    "liveUpdateLog",
    "headerPanelDebugLog",
    "initDiagnosticsBridge",
];

const FROM_BOOTSTRAP = [
    "parseBootstrap",
    "saveRememberedState",
    "syncColumnPresetsBootstrap",
    "syncFilterPresetsBootstrap",
];

describe("the shared barrel", () => {
    it("re-exports every name it claims, and nothing arrives undefined", () => {
        [...FROM_CORE, ...FROM_BOOTSTRAP, "appState"].forEach((name) => {
            expect(shared, `${name} is missing from the barrel`).toHaveProperty(name);
            expect(shared[name], `${name} re-exported as undefined`).toBeDefined();
        });
    });

    /**
     * Identity, not just presence: a name re-declared in the barrel instead of
     * forwarded would still be defined, and would then drift from the module
     * that actually owns it.
     */
    it("forwards the very same binding the owning module exports", () => {
        FROM_CORE.forEach((name) => expect(shared[name], name).toBe(core[name]));
        FROM_BOOTSTRAP.forEach((name) => expect(shared[name], name).toBe(bootstrap[name]));
        expect(shared.appState).toBe(state.appState);
    });

    it("re-exports exactly these names, so a new one has to be declared here too", () => {
        expect(Object.keys(shared).sort())
            .toEqual([...FROM_CORE, ...FROM_BOOTSTRAP, "appState"].sort());
    });
});
