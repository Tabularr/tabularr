/**
 * Settings → Trash. The Restore button's response handling.
 *
 * Mirrors: web/assets/js/app/settings-trash.js
 *
 * The bug this pins: the button posts to a JSON API with `hx-swap="none"`, so a 409,
 * which is what the endpoint returns for every state conflict a user can act on. Has
 * nowhere to land. Without this module the confirm dialog closes, the row does not move,
 * and nothing anywhere says why.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {loadOnce} from "./support/load-once.js";

vi.mock("app/toast", () => ({toast: {error: vi.fn(), success: vi.fn(), info: vi.fn(), warning: vi.fn()}}));
vi.mock("app/confirm", () => ({confirmDialog: vi.fn()}));
vi.mock("app/csrf", () => ({postForm: vi.fn()}));
vi.mock("app/restore-job", async (importOriginal) => ({
    ...(await importOriginal()),
    followRestoreJob: vi.fn((jobId, done) => done({success: true, message: "File restored."})),
    followJob: vi.fn((jobId, done) => done({status: "completed", message: "Deleted 1 file from the trash."})),
}));

/** The answer of a restore that queued job 7. */
const QUEUED = JSON.stringify({ok: true, data: {job_id: 7, status: "starting"}, error: null});

/** The answer of a Delete that queued Empty Trash as job 12. */
const DELETE_QUEUED = {ok: true, json: async () => ({job_id: 12})};

/**
 * A fetch that answers the count and the offline question by URL.
 *
 * @param {{offline?: number, offline_folders?: string[]}} offline
 */
function answeringFetch(offline) {
    return vi.fn(async (url) => ({
        ok: true,
        json: async () => (String(url).includes("/settings/trash/empty-offline") ? offline : {count: 4, bytes: 4096}),
    }));
}

/** @type {any} */ let trash;
/** @type {any} */ let toastModule;

/** One restorable row, as partials/trash-table.php renders it inside the swapped shell. */
const PAGE = `
<form id="trash-filters">
    <input type="search" name="q" value="">
    <input type="hidden" name="state" value="">
    <input type="hidden" name="source" value="">
    <input type="hidden" name="task" value="">
    <input type="hidden" name="sort" value="">
    <input type="hidden" name="direction" value="desc">
    <button type="button" id="trash-find-unrecorded" data-all-recorded="Every file in the trash has a record.">Find Unrecorded Files</button>
    <span id="trash-empty-total">Counting…</span>
    <button type="button" id="trash-empty">Empty Trash</button>
    <div id="trash-find-status" class="callout" role="status"></div>
    <p id="trash-selection-count" hidden></p>
    <div id="trash-table" class="trash-table-shell">
        <table class="trash-table"><thead><tr><th><button type="button" data-trash-sort="file">File</button></th></tr></thead><tbody>
            <tr class="trash-row">
                <td class="trash-col-state">
                    <button type="button" class="trash-action" data-trash-restore
                            hx-post="/ui/files/42/restore"><span>Restore</span></button>
                </td>
            </tr>
        </tbody></table>
    </div>
</form>`;

/**
 * @param {Element | null} target
 * @param {{successful: boolean, status?: number, body?: string}} outcome
 */
function fireAfterRequest(target, outcome) {
    const xhr = outcome.body === undefined
        ? undefined
        : {status: outcome.status ?? 409, responseText: outcome.body};
    const event = new CustomEvent("htmx:afterRequest", {bubbles: true});
    Object.defineProperty(event, "detail", {value: {successful: outcome.successful, xhr}});
    target?.dispatchEvent(event);
}

function restoreButton() {
    return document.querySelector("[data-trash-restore]");
}

// The first test would load these modules cold inside its time limit. See support/load-once.
await loadOnce(async () => {
    await import("app/settings-trash");
    await import("app/toast");
});

describe("settings-trash restore feedback", () => {
    function selectionPage(ids, restored = []) {
        const table = document.getElementById("trash-table");
        table.innerHTML = '<div id="trash-columns"></div><table><thead><tr><th data-trash-column="checkboxes"><input type="checkbox" data-trash-select-all></th></tr></thead><tbody>'
            + ids.map((id) => `<tr data-trash-row="file:${id}"><td data-trash-column="checkboxes"><input type="checkbox" data-trash-select="file:${id}"></td></tr>`).join("")
            + restored.map((id) => `<tr data-trash-row="file:${id}"><td data-trash-column="checkboxes"></td></tr>`).join("")
            + '</tbody></table>';
        document.getElementById("trash-columns").setAttribute("data-combo", JSON.stringify({
            options: [{value: "checkboxes", label: "Checkboxes"}], value: ["checkboxes"], multiSelect: true,
        }));
        table.dispatchEvent(new Event("htmx:afterSwap"));
        return table;
    }

    beforeEach(async () => {
        vi.resetModules();
        window.htmx = {trigger: vi.fn(), ajax: vi.fn()};
        document.body.innerHTML = PAGE;
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ok: true, json: async () => ({count: 4, bytes: 4096})}));
        trash = await import("app/settings-trash");
        toastModule = await import("app/toast");
        trash.initTrashPage();
    });

    afterEach(() => {
        document.body.innerHTML = "";
        localStorage.removeItem("trash-visible-columns-v2");
        delete window.htmx;
        vi.unstubAllGlobals();
        vi.clearAllMocks();
    });

    it("sets the master checkbox to none, indeterminate and all on the current page", () => {
        const table = selectionPage([1, 2]);
        const master = table.querySelector("[data-trash-select-all]");
        expect(master.checked).toBe(false);
        expect(master.indeterminate).toBe(false);
        table.querySelector('[data-trash-select="file:1"]').click();
        expect(master.indeterminate).toBe(true);
        expect(master.checked).toBe(false);
        master.click();
        expect(master.checked).toBe(true);
        expect(master.indeterminate).toBe(false);
        expect(table.querySelectorAll("[data-trash-select]:checked")).toHaveLength(2);
        master.click();
        expect(table.querySelectorAll("[data-trash-select]:checked")).toHaveLength(0);
        expect(master.indeterminate).toBe(false);
    });

    it("keeps selections across page swaps and includes their total in the label and confirmation", async () => {
        let table = selectionPage([1, 2]);
        table.querySelector('[data-trash-select="file:1"]').click();
        table.querySelector('[data-trash-select="file:2"]').click();
        table = selectionPage([3, 4]);
        table.querySelector('[data-trash-select="file:3"]').click();
        expect(document.getElementById("trash-selection-count").textContent).toBe("3 files selected");
        await vi.waitFor(() => expect(document.getElementById("trash-empty-total").textContent).toBe("4 files, 4.00 KB"));
        expect(document.getElementById("trash-empty").textContent).toBe("Delete Selected");
        const {confirmDialog} = await import("app/confirm");
        confirmDialog.mockResolvedValue(false);
        document.getElementById("trash-empty").click();
        await vi.waitFor(() => expect(confirmDialog).toHaveBeenCalledWith(expect.objectContaining({
            title: "Delete Selected",
            message: "This permanently deletes 4 files from the trash, 4.00 KB in all, not counting kept copies whose size was never recorded. A file that is already gone from the disk is marked as gone.",
        })));
        const url = fetch.mock.calls.at(-1)[0];
        expect(JSON.parse(new URL(url, "http://test").searchParams.get("selected_ids"))).toEqual(["file:1", "file:2", "file:3"]);
        table = selectionPage([1, 2]);
        expect(table.querySelectorAll("[data-trash-select]:checked")).toHaveLength(2);
    });

    it("clears selection on a filter change and when checkboxes are hidden", async () => {
        const table = selectionPage([1, 2]);
        table.querySelector('[data-trash-select="file:1"]').click();
        const search = document.querySelector('[name="q"]');
        search.value = "Show";
        search.dispatchEvent(new Event("input", {bubbles: true}));
        expect(table.querySelector('[data-trash-select="file:1"]').checked).toBe(false);
        await vi.waitFor(() => expect(document.getElementById("trash-empty-total").textContent).toBe("4 files, 4.00 KB"));
        expect(document.getElementById("trash-empty").textContent).toBe("Delete Matches");
        table.querySelector('[data-trash-select="file:2"]').click();
        const {getCombobox} = await import("app/combobox");
        getCombobox("trash-columns").setValue([]);
        expect(document.getElementById("trash-selection-count").hidden).toBe(true);
        expect(table.querySelector('[data-trash-select="file:2"]').checked).toBe(false);
        expect(table.querySelector('[data-trash-column="checkboxes"]').hidden).toBe(true);
    });

    it("clears selection when sorting changes and after selected deletion", async () => {
        const table = selectionPage([1, 2]);
        table.querySelector('[data-trash-select="file:1"]').click();
        table.insertAdjacentHTML("beforeend", '<button data-trash-sort="file">File</button>');
        table.querySelector('[data-trash-sort="file"]').click();
        expect(table.querySelector('[data-trash-select="file:1"]').checked).toBe(false);
        table.querySelector('[data-trash-select="file:2"]').click();
        const {confirmDialog} = await import("app/confirm");
        const {postForm} = await import("app/csrf");
        confirmDialog.mockResolvedValue(true);
        postForm.mockResolvedValue(DELETE_QUEUED);
        await vi.waitFor(() => expect(document.getElementById("trash-empty").disabled).toBe(false));
        document.getElementById("trash-empty").click();
        await vi.waitFor(() => expect(postForm).toHaveBeenCalledWith("/settings/trash/empty", expect.objectContaining({selected_ids: '["file:2"]'}), {}, expect.any(Function)));
        await vi.waitFor(() => expect(document.getElementById("trash-selection-count").hidden).toBe(true));
        expect(table.querySelector('[data-trash-select="file:2"]').checked).toBe(false);
    });

    it("shows the count and size beside the unfiltered action after counting", async () => {
        await vi.waitFor(() => expect(document.getElementById("trash-empty-total").textContent).toBe("4 files, 4.00 KB"));
        expect(document.getElementById("trash-empty").textContent).toBe("Empty Trash");
        expect(document.getElementById("trash-empty-total").dataset.tooltip).toBe("The count includes copies that may be skipped. Size excludes backups without recorded sizes.");
    });

    it("keeps the selection when a restore response refreshes the table", () => {
        let table = selectionPage([1, 2]);
        table.querySelector('[data-trash-select="file:1"]').click();
        table.insertAdjacentHTML("beforeend", '<button type="button" data-trash-restore>Restore</button>');
        fireAfterRequest(table.querySelector("[data-trash-restore]"), {successful: true, status: 200, body: QUEUED});
        expect(window.htmx.ajax).toHaveBeenCalled();
        table = selectionPage([1, 3]);
        expect(table.querySelector('[data-trash-select="file:1"]').checked).toBe(true);
        expect(table.querySelector('[data-trash-select-all]').indeterminate).toBe(true);
    });

    it("drops a selected file from the selection once its row has left the trash", async () => {
        let table = selectionPage([1, 2]);
        table.querySelector('[data-trash-select="file:1"]').click();
        table.querySelector('[data-trash-select="file:2"]').click();
        expect(document.getElementById("trash-selection-count").textContent).toBe("2 files selected");
        table = selectionPage([2], [1]);
        expect(document.getElementById("trash-selection-count").textContent).toBe("1 file selected");
        await vi.waitFor(() => {
            const urls = fetch.mock.calls.map((call) => String(call[0]));
            expect(urls.at(-1)).toContain(`selected_ids=${encodeURIComponent('["file:2"]')}`);
        });
    });

    it("sorts the full ledger through the table refresh", () => {
        document.querySelector('[data-trash-sort="file"]').click();

        expect(document.querySelector('input[name="sort"]').value).toBe("file");
        expect(document.querySelector('input[name="direction"]').value).toBe("asc");
        expect(window.htmx.trigger).toHaveBeenCalledWith(document.getElementById("trash-table"), "refresh");
    });

    it("chooses ascending order on the first manual sort and toggles it afterward", () => {
        const table = document.getElementById("trash-table");
        const filters = document.getElementById("trash-filters");
        trash.sortTrashTable(table, filters, "trashed");
        expect(document.querySelector('input[name="direction"]').value).toBe("asc");
        trash.sortTrashTable(table, filters, "trashed");
        expect(document.querySelector('input[name="direction"]').value).toBe("desc");
        trash.sortTrashTable(table, filters, "why");
        expect(document.querySelector('input[name="sort"]').value).toBe("why");
        expect(document.querySelector('input[name="direction"]').value).toBe("asc");
    });

    it("keeps column choices across pagination swaps and page visits", async () => {
        const table = document.getElementById("trash-table");
        const menuConfig = {
            options: [{value: "size", label: "Size"}, {value: "extension", label: "File extension"}],
            value: ["size"], multiSelect: true,
        };
        function renderColumns() {
            table.innerHTML = '<div id="trash-columns"></div><table><tr><td data-trash-column="size">1 MB</td><td data-trash-column="extension" hidden>mkv</td></tr></table>';
            document.getElementById("trash-columns").setAttribute("data-combo", JSON.stringify(menuConfig));
        }
        renderColumns();
        trash.restoreTrashColumns(table);
        const {getCombobox} = await import("app/combobox");
        expect(table.querySelector('[data-trash-column="extension"]').hidden).toBe(true);

        getCombobox("trash-columns").setValue(["extension"]);
        expect(table.querySelector('[data-trash-column="extension"]').hidden).toBe(false);
        expect(table.querySelector('[data-trash-column="size"]').hidden).toBe(true);

        renderColumns();
        table.dispatchEvent(new CustomEvent("htmx:afterSwap", {bubbles: true}));
        expect(table.querySelector('[data-trash-column="extension"]').hidden).toBe(false);
        expect(table.querySelector('[data-trash-column="size"]').hidden).toBe(true);

        renderColumns();
        trash.restoreTrashColumns(table);
        expect(getCombobox("trash-columns").getValue()).toEqual(["extension"]);
    });

    it("says the restore is queued, then re-reads the ledger when its job completes", async () => {
        const {followRestoreJob} = await import("app/restore-job");
        fireAfterRequest(restoreButton(), {successful: true, status: 200, body: QUEUED});

        expect(toastModule.toast.info).toHaveBeenCalledWith("Restore queued.");
        expect(followRestoreJob).toHaveBeenCalledWith("7", expect.any(Function));
        expect(toastModule.toast.success).toHaveBeenCalledWith("File restored.", {placement: "stack"});
        expect(toastModule.toast.error).not.toHaveBeenCalled();
        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/settings/trash/table?page=1", {
            source: document.getElementById("trash-table"),
            target: document.getElementById("trash-table"),
            swap: "innerHTML",
        });
    });

    it("refreshes the current page after deleting matches", async () => {
        const {confirmDialog} = await import("app/confirm");
        const {postForm} = await import("app/csrf");
        confirmDialog.mockResolvedValue(true);
        postForm.mockResolvedValue(DELETE_QUEUED);
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ok: true, json: async () => ({count: 1})}));
        document.getElementById("trash-table").insertAdjacentHTML("beforeend",
            '<nav id="trash-pagination" data-page="3"></nav>');
        await vi.waitFor(() => expect(document.getElementById("trash-empty").disabled).toBe(false));

        document.getElementById("trash-empty").click();

        await vi.waitFor(() => expect(postForm).toHaveBeenCalled());
        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/settings/trash/table?page=3", {
            source: document.getElementById("trash-table"),
            target: document.getElementById("trash-table"),
            swap: "innerHTML",
        });
    });

    it("speaks the job's failure and re-reads the ledger", async () => {
        const {followRestoreJob} = await import("app/restore-job");
        followRestoreJob.mockImplementationOnce((jobId, done) => done({success: false, message: "The original file is no longer available."}));

        fireAfterRequest(restoreButton(), {successful: true, status: 200, body: QUEUED});

        expect(toastModule.toast.error).toHaveBeenCalledWith("The original file is no longer available.", {placement: "stack"});
        expect(toastModule.toast.success).not.toHaveBeenCalled();
        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/settings/trash/table?page=1", expect.anything());
    });

    it("speaks the endpoint's own 409 message rather than swallowing it", () => {
        fireAfterRequest(restoreButton(), {
            successful: false,
            body: JSON.stringify({error: "The trashed copy is no longer on disk."}),
        });

        expect(toastModule.toast.error).toHaveBeenCalledWith("The trashed copy is no longer on disk.");
        expect(toastModule.toast.success).not.toHaveBeenCalled();
    });

    /**
     * A failed restore means the row on screen is describing a state that has already moved
     * on. The copy went, or the file is live again. Leaving it as it was invites a second
     * click on a button that cannot work.
     */
    it("re-reads the ledger after a failure too", () => {
        fireAfterRequest(restoreButton(), {successful: false, body: "{}"});

        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/settings/trash/table?page=1", {
            source: document.getElementById("trash-table"),
            target: document.getElementById("trash-table"),
            swap: "innerHTML",
        });
    });

    it("falls back to a generic message when the body is not JSON", () => {
        fireAfterRequest(restoreButton(), {successful: false, status: 502, body: "<html>Bad Gateway</html>"});

        expect(toastModule.toast.error).toHaveBeenCalledWith("Restore failed.");
    });

    /**
     * The table issues its own requests, the refresh above is one of them, and they bubble
     * through the same listener. Toasting "Restore queued." every time the pager moved would
     * be worse than saying nothing.
     */
    it("ignores requests the table itself made", () => {
        fireAfterRequest(document.getElementById("trash-table"), {successful: true});

        expect(toastModule.toast.success).not.toHaveBeenCalled();
        expect(toastModule.toast.error).not.toHaveBeenCalled();
        expect(window.htmx.ajax).not.toHaveBeenCalled();
    });

    it("binds to the container, so the wiring survives a table swap", () => {
        const shell = document.getElementById("trash-table");
        if (shell) {
            shell.innerHTML = `<button type="button" class="trash-action" data-trash-restore>Restore</button>`;
        }

        fireAfterRequest(restoreButton(), {successful: true, status: 200, body: QUEUED});

        expect(toastModule.toast.success).toHaveBeenCalledWith("File restored.", {placement: "stack"});
    });

    it("does nothing at all on a page without the table", () => {
        document.body.innerHTML = "<div>Some other settings page</div>";

        expect(() => trash.initTrashPage()).not.toThrow();
    });

    it("changes the action to filtered deletion and disables it for removed history", async () => {
        const button = document.getElementById("trash-empty");
        const state = document.querySelector('[name="state"]');
        const search = document.querySelector('[name="q"]');

        expect(button.textContent).toBe("Empty Trash");
        state.value = "removed";
        state.dispatchEvent(new Event("change", {bubbles: true}));
        expect(button.textContent).toBe("Delete Matches");
        expect(button.disabled).toBe(true);
        expect(document.getElementById("trash-empty-total").hidden).toBe(true);

        state.value = "";
        search.value = "Show";
        search.dispatchEvent(new Event("change", {bubbles: true}));
        await vi.waitFor(() => expect(button.disabled).toBe(false));
        expect(button.textContent).toBe("Delete Matches");
        expect(document.getElementById("trash-empty-total").textContent).toBe("4 files, 4.00 KB");
    });

    it("stays disabled when no files match and enables when matches return", async () => {
        const button = document.getElementById("trash-empty");
        const search = document.querySelector('[name="q"]');
        fetch.mockImplementation(async (url) => ({
            ok: true,
            json: async () => ({count: url.includes("q=missing") ? 0 : 2}),
        }));

        await vi.waitFor(() => expect(button.disabled).toBe(false));
        search.value = "missing";
        search.dispatchEvent(new Event("change", {bubbles: true}));
        expect(button.disabled).toBe(true);
        await vi.waitFor(() => expect(button.dataset.tooltip).toBe("No matching files remain in the trash"));
        expect(button.disabled).toBe(true);

        search.value = "Show";
        search.dispatchEvent(new Event("change", {bubbles: true}));
        await vi.waitFor(() => expect(button.disabled).toBe(false));
    });

    it("recounts after a table refresh", async () => {
        const button = document.getElementById("trash-empty");
        await vi.waitFor(() => expect(button.disabled).toBe(false));
        fetch.mockResolvedValue({ok: true, json: async () => ({count: 0})});

        document.getElementById("trash-table").dispatchEvent(new Event("htmx:afterSwap", {bubbles: true}));

        expect(button.disabled).toBe(true);
        await vi.waitFor(() => expect(button.dataset.tooltip).toBe("No matching files remain in the trash"));
    });

    it("confirms the matching count and sends the same filters to deletion", async () => {
        const {confirmDialog} = await import("app/confirm");
        const {postForm} = await import("app/csrf");
        confirmDialog.mockResolvedValue(true);
        postForm.mockResolvedValue(DELETE_QUEUED);
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ok: true, json: async () => ({count: 2, bytes: 2048})}));
        document.querySelector('[name="q"]').value = "Show";
        document.querySelector('[name="source"]').value = "user";
        document.querySelector('[name="source"]').dispatchEvent(new Event("change", {bubbles: true}));
        await vi.waitFor(() => expect(document.getElementById("trash-empty").disabled).toBe(false));
        document.getElementById("trash-empty").click();

        await vi.waitFor(() => expect(postForm).toHaveBeenCalled());
        expect(fetch.mock.calls.some(([url]) => url.includes("q=Show"))).toBe(true);
        expect(confirmDialog).toHaveBeenCalledWith(expect.objectContaining({
            variant: "danger",
            message: "This permanently deletes 2 files from the trash, 2.00 KB in all, not counting kept copies whose size was never recorded. A file that is already gone from the disk is marked as gone.",
        }));
        expect(postForm).toHaveBeenCalledWith("/settings/trash/empty", {q: "Show", state: "", source: "user", task: ""}, {}, expect.any(Function));
        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/settings/trash/table?page=1", {
            source: document.getElementById("trash-table"),
            target: document.getElementById("trash-table"),
            swap: "innerHTML",
        });
    });

    it("sends the selected task to the count and delete endpoints", async () => {
        const {confirmDialog} = await import("app/confirm");
        const {postForm} = await import("app/csrf");
        confirmDialog.mockResolvedValue(true);
        postForm.mockResolvedValue(DELETE_QUEUED);
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ok: true, json: async () => ({count: 1})}));
        document.querySelector('[name="task"]').value = "convert-to-mp4";
        document.querySelector('[name="task"]').dispatchEvent(new Event("change", {bubbles: true}));
        await vi.waitFor(() => expect(document.getElementById("trash-empty").disabled).toBe(false));
        document.getElementById("trash-empty").click();

        await vi.waitFor(() => expect(postForm).toHaveBeenCalled());
        expect(fetch.mock.calls.some(([url]) => url.includes("task=convert-to-mp4"))).toBe(true);
        expect(postForm).toHaveBeenCalledWith("/settings/trash/empty", {
            q: "", state: "", source: "", task: "convert-to-mp4",
        }, {}, expect.any(Function));
    });

    it("keeps every copy when the warning is canceled", async () => {
        const {confirmDialog} = await import("app/confirm");
        const {postForm} = await import("app/csrf");
        confirmDialog.mockResolvedValue(false);
        vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ok: true, json: async () => ({count: 4, bytes: 4096})}));

        await vi.waitFor(() => expect(document.getElementById("trash-empty").disabled).toBe(false));
        document.getElementById("trash-empty").click();

        await vi.waitFor(() => expect(confirmDialog).toHaveBeenCalled());
        expect(postForm).not.toHaveBeenCalled();
    });

    it("queues the delete as a job, follows it and speaks its closing sentence", async () => {
        const {confirmDialog} = await import("app/confirm");
        const {postForm} = await import("app/csrf");
        const {followJob} = await import("app/restore-job");
        followJob.mockImplementationOnce((jobId, done) => done({status: "completed", message: "Deleted 2 files from the trash."}));
        confirmDialog.mockResolvedValue(true);
        postForm.mockResolvedValue(DELETE_QUEUED);
        await vi.waitFor(() => expect(document.getElementById("trash-empty").disabled).toBe(false));
        document.getElementById("trash-empty").click();

        await vi.waitFor(() => expect(toastModule.toast.success).toHaveBeenCalledWith("Deleted 2 files from the trash.", {placement: "stack"}));
        expect(toastModule.toast.info).toHaveBeenCalledWith("Deleting from the trash.");
        expect(followJob).toHaveBeenCalledWith("12", expect.any(Function));
        expect(toastModule.toast.warning).not.toHaveBeenCalled();
        expect(fetch.mock.calls.some(([url]) => String(url).includes("empty-offline"))).toBe(false);
    });

    it("speaks a refused launch and follows no job", async () => {
        const {confirmDialog} = await import("app/confirm");
        const {postForm} = await import("app/csrf");
        const {followJob} = await import("app/restore-job");
        confirmDialog.mockResolvedValue(true);
        postForm.mockResolvedValue({ok: false, status: 409, json: async () => ({error: "Queue unavailable."})});
        await vi.waitFor(() => expect(document.getElementById("trash-empty").disabled).toBe(false));
        document.getElementById("trash-empty").click();

        await vi.waitFor(() => expect(toastModule.toast.error).toHaveBeenCalledWith("Queue unavailable."));
        expect(followJob).not.toHaveBeenCalled();
        expect(toastModule.toast.info).not.toHaveBeenCalled();
    });

    it("warns with the job's sentence when copies stay, and offers nothing when none is offline", async () => {
        const {confirmDialog} = await import("app/confirm");
        const {postForm} = await import("app/csrf");
        const {followJob} = await import("app/restore-job");
        const sentence = "Deleted 1 file from the trash. 2 files could not be deleted. The log says why.";
        followJob.mockImplementationOnce((jobId, done) => done({status: "completed_with_errors", message: sentence}));
        vi.stubGlobal("fetch", answeringFetch({offline: 0, offline_folders: []}));
        confirmDialog.mockResolvedValue(true);
        postForm.mockResolvedValue(DELETE_QUEUED);
        await vi.waitFor(() => expect(document.getElementById("trash-empty").disabled).toBe(false));
        document.getElementById("trash-empty").click();

        await vi.waitFor(() => expect(fetch.mock.calls.some(([url]) => String(url).includes("/settings/trash/empty-offline?"))).toBe(true));
        expect(toastModule.toast.warning).toHaveBeenCalledWith(sentence, {placement: "stack"});
        expect(toastModule.toast.success).not.toHaveBeenCalled();
        expect(confirmDialog).toHaveBeenCalledTimes(1);
    });

    it("says when copies stay because their trash folder is offline, and offers to forget them", async () => {
        const {confirmDialog} = await import("app/confirm");
        const {postForm} = await import("app/csrf");
        const {followJob} = await import("app/restore-job");
        followJob.mockImplementationOnce((jobId, done) => done({status: "completed_with_errors", message: "3 files stay in the trash, because /mnt/films/.trash is not reachable."}));
        vi.stubGlobal("fetch", answeringFetch({offline: 3, offline_folders: ["/mnt/films/.trash"]}));
        confirmDialog.mockResolvedValueOnce(true).mockResolvedValueOnce(false);
        postForm.mockResolvedValue(DELETE_QUEUED);
        await vi.waitFor(() => expect(document.getElementById("trash-empty").disabled).toBe(false));
        document.getElementById("trash-empty").click();

        await vi.waitFor(() => expect(confirmDialog).toHaveBeenCalledTimes(2));
        expect(confirmDialog).toHaveBeenLastCalledWith(expect.objectContaining({
            title: "Trash Folder Not Reachable",
            message: "3 files stay in trash because the trash folder /\u2068mnt\u2069/\u2068films\u2069/\u2068.trash\u2069 is not reachable. Reconnect the drive or share and delete again.",
            okLabel: "Forget Files",
            cancelLabel: "Keep Files",
        }));
        expect(toastModule.toast.success).not.toHaveBeenCalled();
        expect(postForm).toHaveBeenCalledTimes(1);
    });

    it("forgets the offline copies of the same selection once asked", async () => {
        const {confirmDialog} = await import("app/confirm");
        const {postForm} = await import("app/csrf");
        const {followJob} = await import("app/restore-job");
        followJob.mockImplementationOnce((jobId, done) => done({status: "completed_with_errors", message: "2 files stay in the trash, because E:/Films/.trash is not reachable."}));
        vi.stubGlobal("fetch", answeringFetch({offline: 2, offline_folders: ["E:/Films/.trash"]}));
        confirmDialog.mockResolvedValue(true);
        postForm
            .mockResolvedValueOnce(DELETE_QUEUED)
            .mockResolvedValueOnce({ok: true, json: async () => ({forgotten: 2, reachable: 1})});
        await vi.waitFor(() => expect(document.getElementById("trash-empty").disabled).toBe(false));
        document.getElementById("trash-empty").click();

        await vi.waitFor(() => expect(toastModule.toast.success).toHaveBeenCalledWith("2 files forgotten."));
        expect(postForm).toHaveBeenLastCalledWith("/settings/trash/forget", postForm.mock.calls[0][1], {}, expect.any(Function));
        const offlineUrl = fetch.mock.calls.map(([url]) => String(url)).find((url) => url.includes("empty-offline"));
        expect(offlineUrl).toBe(`/settings/trash/empty-offline?${new URLSearchParams(postForm.mock.calls[0][1])}`);
        expect(toastModule.toast.info).toHaveBeenCalledWith("1 file kept, because the trash folder answers now. Use Delete instead.");
    });

    it("names one, two or no offline trash folders in a sentence", async () => {
        const {offlineFoldersText} = await import("app/settings-trash");

        expect(offlineFoldersText(["/a/.trash"])).toBe("the trash folder /\u2068a\u2069/\u2068.trash\u2069 is not reachable");
        expect(offlineFoldersText(["/a/.trash", "/b/.trash", "/c/.trash"]))
            .toBe("the trash folders /\u2068a\u2069/\u2068.trash\u2069, /\u2068b\u2069/\u2068.trash\u2069, and /\u2068c\u2069/\u2068.trash\u2069 are not reachable");
        expect(offlineFoldersText(undefined)).toBe("its trash folder is not reachable");
    });

    it("offers to forget copies missing with no record of their drive, with or without offline ones", async () => {
        const {forgetMessage, forgettable} = await import("app/settings-trash");

        expect(forgettable({offline: 0, unrecorded: 2})).toBe(2);
        expect(forgettable({offline: 1})).toBe(1);
        expect(forgetMessage({offline: 0, unrecorded: 1}))
            .toBe("1 file was not found, and no record says which drive it was on. Reconnect the drive or share and delete again.");
        expect(forgetMessage({offline: 2, offline_folders: ["/a/.trash"], unrecorded: 3}))
            .toBe("2 files stay in trash because the trash folder /\u2068a\u2069/\u2068.trash\u2069 is not reachable."
                + " 3 files were not found, and no record says which drive they were on. Reconnect the drive or share and delete again.");
    });

    it("says which copies stayed because their trash folder gave no answer, and offers nothing for them", async () => {
        const {forgettable, silentMessage} = await import("app/settings-trash");

        expect(forgettable({offline: 0, unrecorded: 0, silent: 4})).toBe(0);
        expect(silentMessage(1, false)).toBe("1 file stays in trash, because its trash folder did not answer. Try again once it answers.");
        expect(silentMessage(3, true)).toBe("3 files kept in trash, because their trash folders did not answer. Try again once they answer.");
        expect(silentMessage(0, true)).toBe("");
        expect(silentMessage(undefined, false)).toBe("");
    });

    it("lists with Find Unrecorded Files and offers Record in Trash and Delete for what it found", async () => {
        const {postForm} = await import("app/csrf");
        const {followJob} = await import("app/restore-job");
        const found = "2 files in the trash have no record. The log names each one. A run with Record in Trash lists them in Trash, and one with Delete removes them.";
        followJob.mockImplementationOnce((jobId, done) => done({status: "completed", message: found}));
        postForm.mockResolvedValue({ok: true, json: async () => ({job_id: 31})});

        document.getElementById("trash-find-unrecorded").click();

        const status = document.getElementById("trash-find-status");
        await vi.waitFor(() => expect(status.querySelector('[data-find-unrecorded="record"]')).not.toBeNull());
        expect(postForm.mock.calls[0][0]).toBe("/settings/trash/find-unrecorded");
        expect(postForm.mock.calls[0][1]).toEqual({found_files: "list"});
        expect(followJob).toHaveBeenCalledWith("31", expect.any(Function));
        expect(status.querySelector(".callout-body").textContent.replace(/ /g, " ")).toBe(found);
        expect(status.classList.contains("callout--info")).toBe(true);
        expect(status.querySelector('[data-find-unrecorded="delete"]').textContent).toBe("Delete");
        expect(document.getElementById("trash-find-unrecorded").disabled).toBe(false);
    });

    it("records what the listing found and re-reads the ledger and the count", async () => {
        const {postForm} = await import("app/csrf");
        const {followJob} = await import("app/restore-job");
        followJob.mockImplementationOnce((jobId, done) => done({status: "completed", message: "2 files in the trash have no record. The log names each one."}))
            .mockImplementationOnce((jobId, done) => done({status: "completed", message: "2 files in the trash had no record, and 2 are listed in Trash now."}));
        postForm.mockResolvedValue({ok: true, json: async () => ({job_id: 32})});
        document.getElementById("trash-find-unrecorded").click();
        const status = document.getElementById("trash-find-status");
        await vi.waitFor(() => expect(status.querySelector('[data-find-unrecorded="record"]')).not.toBeNull());
        window.htmx.ajax.mockClear();

        status.querySelector('[data-find-unrecorded="record"]').click();

        await vi.waitFor(() => expect(status.textContent.replace(/ /g, " ")).toBe("2 files in the trash had no record, and 2 are listed in Trash now."));
        expect(postForm.mock.calls.at(-1)[1]).toEqual({found_files: "record"});
        expect(status.classList.contains("callout--success")).toBe(true);
        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/settings/trash/table?page=1", expect.anything());
    });

    it("deletes what the listing found only once the warning is accepted", async () => {
        const {confirmDialog} = await import("app/confirm");
        const {postForm} = await import("app/csrf");
        const {followJob} = await import("app/restore-job");
        followJob.mockImplementationOnce((jobId, done) => done({status: "completed", message: "1 file in the trash has no record. The log names each one."}));
        postForm.mockResolvedValue({ok: true, json: async () => ({job_id: 33})});
        document.getElementById("trash-find-unrecorded").click();
        const status = document.getElementById("trash-find-status");
        await vi.waitFor(() => expect(status.querySelector('[data-find-unrecorded="delete"]')).not.toBeNull());
        confirmDialog.mockResolvedValueOnce(false);

        status.querySelector('[data-find-unrecorded="delete"]').click();

        await vi.waitFor(() => expect(confirmDialog).toHaveBeenCalled());
        expect(postForm).toHaveBeenCalledTimes(1);
    });

    it("says when every file in the trash has a record and offers nothing", async () => {
        const {postForm} = await import("app/csrf");
        const {followJob} = await import("app/restore-job");
        followJob.mockImplementationOnce((jobId, done) => done({status: "completed", message: "Every file in the trash has a record."}));
        postForm.mockResolvedValue({ok: true, json: async () => ({job_id: 34})});

        document.getElementById("trash-find-unrecorded").click();

        const status = document.getElementById("trash-find-status");
        await vi.waitFor(() => expect(status.textContent.replace(/ /g, " ")).toBe("Every file in the trash has a record."));
        expect(status.querySelector("button")).toBeNull();
        expect(status.classList.contains("callout--success")).toBe(true);
    });

    it("speaks a refused Find Unrecorded Files launch and follows no job", async () => {
        const {postForm} = await import("app/csrf");
        const {followJob} = await import("app/restore-job");
        postForm.mockResolvedValue({ok: false, status: 409, json: async () => ({error: "Find Unrecorded Trash Files is already running."})});

        document.getElementById("trash-find-unrecorded").click();

        const status = document.getElementById("trash-find-status");
        await vi.waitFor(() => expect(status.textContent.replace(/ /g, " ")).toBe("Find Unrecorded Trash Files is already running."));
        expect(status.classList.contains("callout--danger")).toBe(true);
        expect(followJob).not.toHaveBeenCalled();
        expect(document.getElementById("trash-find-unrecorded").disabled).toBe(false);
    });

    it("tells a listing that found files from one that found none or did not finish", async () => {
        const {listingFoundFiles, findResultTone} = await import("app/settings-trash");
        const all = "Every file in the trash has a record.";

        expect(listingFoundFiles("completed", "3 files in the trash have no record.", all)).toBe(true);
        expect(listingFoundFiles("completed_with_errors", "1 file in the trash has no record. /x did not answer.", all)).toBe(true);
        expect(listingFoundFiles("completed", "Every file in the trash has a record. /x did not answer, so it was not looked through.", all)).toBe(false);
        expect(listingFoundFiles("failed", "The run reached its time limit.", all)).toBe(false);
        expect(listingFoundFiles("completed", "3 files.", "")).toBe(false);
        expect([findResultTone("completed"), findResultTone("completed_with_errors"), findResultTone("canceled")]).toEqual(["success", "warning", "danger"]);
    });
});
