/**
 * initTooltips starts the development-mode watch for native titles, so a page that boots the
 * tooltips reports a native title outside a clipped value without any other call. The watch
 * itself is covered by tooltip-native-title-report.test.js, and this file is separate because
 * the listeners initTooltips installs stay for the rest of a file.
 */

import {expect, it, vi} from "vitest";

const requestJson = vi.fn(async () => ({ok: true, data: null, message: "", status: 204}));
vi.mock("app/json-request", () => ({requestJson}));

const {initTooltips, NATIVE_TITLE_REPORT_URL} = await import("app/tooltip");

it("reports a native title on the page once the tooltips start in development mode", () => {
    const consoleError = vi.spyOn(console, "error").mockImplementation(() => {});
    document.body.dataset.developmentMode = "1";
    document.body.innerHTML = '<button type="button" class="btn" title="Opens the connection">Open</button>';

    initTooltips();

    expect(requestJson).toHaveBeenCalledWith(NATIVE_TITLE_REPORT_URL, {json: {
        page: window.location.pathname,
        element: '<button type="button" class="btn" title="Opens the connection">',
    }});
    consoleError.mockRestore();
    document.body.innerHTML = "";
    delete document.body.dataset.developmentMode;
});
