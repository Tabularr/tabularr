/**
 * Tests for title-folder-choices.js, the Keep Names and Stop Keeping buttons of a Title Folder
 * Report's results view.
 *
 * Mirrors: web/assets/js/app/title-folder-choices.js
 */

import {beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/json-request", () => ({requestJson: vi.fn()}));

await import("../../web/assets/js/app/title-folder-choices.js");
const {installActionDelegation} = await import("app/actions");
const {requestJson} = await import("app/json-request");
const {clearAll, selectFile} = await import("app/selection-model");
const {clearRowFocus, focusRowKey} = await import("app/row-focus");

installActionDelegation();

/** @param {string} action */
function button(action) {
    document.body.innerHTML = `
        <nav>
            <button type="button" data-action="${action}" data-job-id="9">Keep Names</button>
            <span id="task-result-actions-status"></span>
        </nav>`;
    return /** @type {HTMLButtonElement} */ (document.querySelector("button"));
}

const status = () => document.getElementById("task-result-actions-status")?.textContent?.trim() ?? "";

describe("title folder keeps", () => {
    beforeEach(() => {
        clearAll();
        clearRowFocus();
        vi.mocked(requestJson).mockReset();
    });

    it("sends the run and the selected rows, and says what the server answered", async () => {
        vi.mocked(requestJson).mockResolvedValue({ok: true, data: {ok: true, message: "2 folder names are kept on purpose."}, message: "", status: 200});
        selectFile(41, "/media/Series/A/e1.mkv");
        selectFile(43, "/media/Series/B/e1.mkv");

        button("title-folder-choices.keep").click();
        await vi.waitFor(() => expect(status()).toBe("2 folder names are kept on purpose."));

        expect(requestJson).toHaveBeenCalledWith("/ui/title-folder-choices/keep", {json: {job_id: 9, media_file_ids: [41, 43]}});
    });

    /** The checkboxes are hidden by default, so a click on a row is how a person picks one. */
    it("acts on the row a click selected when no checkbox is checked", async () => {
        vi.mocked(requestJson).mockResolvedValue({ok: true, data: {ok: true, message: "1 folder name is kept on purpose."}, message: "", status: 200});
        focusRowKey("41");

        button("title-folder-choices.keep").click();
        await vi.waitFor(() => expect(status()).toBe("1 folder name is kept on purpose."));

        expect(requestJson).toHaveBeenCalledWith("/ui/title-folder-choices/keep", {json: {job_id: 9, media_file_ids: [41]}});
    });

    it("acts on the checked rows rather than the clicked row when boxes are checked", async () => {
        vi.mocked(requestJson).mockResolvedValue({ok: true, data: {ok: true, message: "2 folder names are no longer kept."}, message: "", status: 200});
        selectFile(43, "/media/Series/B/e1.mkv");
        selectFile(44, "/media/Series/C/e1.mkv");
        focusRowKey("41");

        button("title-folder-choices.forget").click();
        await vi.waitFor(() => expect(status()).toBe("2 folder names are no longer kept."));

        expect(requestJson).toHaveBeenCalledWith("/ui/title-folder-choices/forget", {json: {job_id: 9, media_file_ids: [43, 44]}});
    });

    it("asks for a row first when the selected row is a folder", () => {
        focusRowKey("path:/media/Series/A");

        button("title-folder-choices.keep").click();

        expect(status()).toBe("Select the rows first.");
        expect(requestJson).not.toHaveBeenCalled();
    });

    it("asks for rows first and sends nothing when none is selected", () => {
        button("title-folder-choices.forget").click();

        expect(status()).toBe("Select the rows first.");
        expect(requestJson).not.toHaveBeenCalled();
    });

    it("shows a refusal from the server", async () => {
        vi.mocked(requestJson).mockResolvedValue({ok: false, data: null, message: "The rows are not from a Find Renamed Title Folders", status: 400});
        selectFile(41, "/media/Series/A/e1.mkv");

        button("title-folder-choices.forget").click();
        await vi.waitFor(() => expect(status()).toBe("The rows are not from a Find Renamed Title Folders"));

        expect(requestJson).toHaveBeenCalledWith("/ui/title-folder-choices/forget", {json: {job_id: 9, media_file_ids: [41]}});
    });
});
