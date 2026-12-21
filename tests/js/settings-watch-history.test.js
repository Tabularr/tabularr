/** The Watch History section: what its dialogs post, and when Restore may run. */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {installTaskKeys, TASK_KEYS} from "./support/task-keys-fixture.js";

const actions = new Map();
const follow = new Map();
const pageInits = [];
const fieldValues = {current: []};

vi.mock("app/actions", () => ({registerActions: (map) => Object.entries(map).forEach(([name, run]) => actions.set(name, run))}));
vi.mock("app/page-init", () => ({registerPageInit: (page, run) => pageInits.push([page, run])}));
vi.mock("app/restore-job", () => ({followJob: (id, done) => follow.set(id, done)}));
vi.mock("app/toast", () => ({toast: {info: vi.fn(), success: vi.fn(), error: vi.fn()}}));
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/token-field", () => ({
    createTokenField: vi.fn((host) => host.append(document.createElement("i"))),
    getTokenField: () => ({getValues: () => fieldValues.current, setValues: (values) => { fieldValues.current = values; }}),
}));
vi.mock("app/settings-editor-core", () => ({
    openModal: (modal) => { modal.hidden = false; },
    closeModal: (modal) => { modal.hidden = true; },
    wireModalBackdropClose: vi.fn(),
}));

const RESTORE = `
    <div class="modal-body" data-watch-restore="watch-history-1" data-watch-allowed data-watch-connected>
        <div id="watch-history-preview">
            <input type="checkbox" data-watch-account="1" checked><input type="checkbox" data-watch-account="2" checked>
        </div>
        <input type="radio" id="watch-history-chosen-titles" name="titles">
        <div id="watch-history-title-field" data-watch-titles='[{"value":"7","label":"Some Show"}]' hidden></div>
        <input type="checkbox" id="watch-history-clear">
        <div data-watch-status></div>
        <div id="watch-history-lines"></div>
    </div>
    <button data-watch-dry-run disabled>Dry Run</button><button data-watch-commit disabled>Restore</button>`;

const PREVIEW = `<table data-watch-preview="41" data-watch-changes="12"></table>
    <input type="checkbox" data-watch-account="1" checked><input type="checkbox" data-watch-account="2" checked>`;

let request;
let toast;

const commit = () => document.querySelector("[data-watch-commit]");
const again = () => document.querySelector("[data-watch-dry-run]");
const status = () => document.querySelector("[data-watch-status]").textContent;
const settle = () => new Promise((resolve) => { setTimeout(resolve, 0); });
const run = (name, element = document.body) => actions.get("watch-history." + name)(element);

/** Opens the Restore dialog and waits for its dry run to be queued. */
async function openRestore() {
    document.querySelector("#watch-history-restore-modal .modal-content").innerHTML = RESTORE;
    document.getElementById("watch-history-restore-modal").hidden = false;
    run("restore-opened");
    await settle();
}

async function endDryRun(end = {status: "completed", message: "12 marks would change for 2 accounts."}) {
    follow.get("41")(end);
    await settle();
}

describe("watch history", () => {
    beforeEach(async () => {
        installTaskKeys();
        vi.resetModules();
        actions.clear();
        follow.clear();
        pageInits.length = 0;
        fieldValues.current = [];
        document.body.innerHTML = `<div id="watch-history-table"></div>
            <div id="watch-history-save-modal" hidden><div class="modal-content"></div></div>
            <div id="watch-history-restore-modal" hidden><div class="modal-content"></div></div>`;
        window.htmx = {ajax: vi.fn(async () => {
            const holder = document.getElementById("watch-history-preview");
            if (holder) {
                holder.innerHTML = PREVIEW;
            }
        })};
        request = (await import("app/json-request")).requestJson;
        request.mockReset().mockResolvedValue({ok: true, data: {data: {job_id: 41}}, message: ""});
        toast = (await import("app/toast")).toast;
        await import("app/settings-watch-history");
    });

    afterEach(() => {
        document.body.innerHTML = "";
        delete window.htmx;
        vi.clearAllMocks();
    });

    it("opens the Restore dialog on a dry run's choices for Edit Options, and its dry run takes them", async () => {
        const {DRY_RUN_EDIT_EVENT} = await import("app/dry-run-edit");
        document.dispatchEvent(new CustomEvent(DRY_RUN_EDIT_EVENT, {detail: {job_id: 40, task_key: TASK_KEYS.watchHistoryRestore ?? "restore", dialog: "watch-history-restore",
            options: {save: "watch-history-1", accounts: ["2"], title_ids: [7], clear: true, dry_run: true}, targets: []}}));

        expect(document.getElementById("watch-history-restore-modal").hidden).toBe(false);
        expect(window.htmx.ajax).toHaveBeenCalledWith("GET", "/partials/settings/watch-history/watch-history-1/restore", expect.anything());
        await openRestore();

        expect(request).toHaveBeenCalledWith("/ui/settings/watch-history/watch-history-1/restore", {json: {account_ids: ["2"], title_ids: [7], clear: true, dry_run: true}});
        expect(document.getElementById("watch-history-chosen-titles").checked).toBe(true);
    });

    it("starts a dry run as the Restore dialog opens, and Restore waits for it", async () => {
        await openRestore();
        expect(request).toHaveBeenCalledWith("/ui/settings/watch-history/watch-history-1/restore", {json: {account_ids: [], title_ids: [], clear: false, dry_run: true}});
        expect([commit().disabled, again().disabled]).toEqual([true, true]);

        await endDryRun();
        expect(window.htmx.ajax.mock.calls.at(-1)[1]).toBe("/partials/settings/watch-history/watch-history-1/preview?job=41");
        expect([commit().disabled, commit().textContent, again().disabled]).toEqual([false, "Restore 12 Marks", false]);
        expect(status()).toContain("12 marks would change");
    });

    it("holds Restore from a changed option until another dry run", async () => {
        await openRestore();
        await endDryRun();
        document.getElementById("watch-history-clear").checked = true;
        run("changed");
        expect([commit().disabled, commit().textContent]).toEqual([true, "Restore"]);
        run("restore");
        expect(request).toHaveBeenCalledTimes(1);

        run("dry-run");
        await settle();
        expect(request.mock.calls[1][1].json).toEqual({account_ids: [], title_ids: [], clear: true, dry_run: true});
    });

    it("keeps an option changed while the dry run went on from being restored", async () => {
        await openRestore();
        run("changed");
        await endDryRun();
        expect(window.htmx.ajax).not.toHaveBeenCalled();
        expect(commit().disabled).toBe(true);
        expect(status()).toContain("The options changed");
    });

    it("posts the restore as the dry run had it, and closes", async () => {
        await openRestore();
        await endDryRun();
        run("restore");
        await settle();
        expect(request.mock.calls[1][1].json).toEqual({account_ids: [], title_ids: [], clear: false, dry_run: false});
        expect(document.getElementById("watch-history-restore-modal").hidden).toBe(true);
        follow.get("41")({status: "completed", message: "Restored 12 marks for 2 accounts."});
        expect(toast.success).toHaveBeenCalledWith("Restored 12 marks for 2 accounts.", {placement: "stack"});
    });

    it("names the accounts only when some are left out, and needs one", async () => {
        await openRestore();
        await endDryRun();
        document.querySelectorAll("[data-watch-account]")[1].checked = false;
        run("changed");
        run("dry-run");
        await settle();
        expect(request.mock.calls[1][1].json.account_ids).toEqual(["1"]);
        await endDryRun();

        document.querySelectorAll("[data-watch-account]").forEach((box) => { box.checked = false; });
        run("changed");
        run("dry-run");
        await settle();
        expect(request).toHaveBeenCalledTimes(2);
        expect(status()).toBe("Choose an account.");
    });

    it("posts chosen titles by id, and needs one", async () => {
        await openRestore();
        await endDryRun();
        document.getElementById("watch-history-chosen-titles").checked = true;
        run("titles");
        expect(document.getElementById("watch-history-title-field").hidden).toBe(false);
        run("dry-run");
        await settle();
        expect(status()).toBe("Choose a title.");

        fieldValues.current = ["7"];
        run("dry-run");
        await settle();
        expect(request.mock.calls[1][1].json.title_ids).toEqual([7]);
    });

    it("offers no restore without the connection's permission, and still compares", async () => {
        await openRestore();
        delete document.querySelector("[data-watch-restore]").dataset.watchAllowed;
        await endDryRun();
        expect(commit().disabled).toBe(true);
        expect(again().disabled).toBe(false);
    });

    it("says why a dry run did not start or finish", async () => {
        request.mockResolvedValueOnce({ok: false, data: null, message: "That watch history is no longer there."});
        await openRestore();
        expect(status()).toBe("That watch history is no longer there.");

        run("dry-run");
        await settle();
        await endDryRun({status: "failed", message: "Plex did not answer."});
        expect(status()).toBe("Plex did not answer.");
        expect(commit().disabled).toBe(true);
    });

    it("saves every account of the server, or the chosen ones", async () => {
        document.querySelector("#watch-history-save-modal .modal-content").innerHTML = `
            <div id="watch-history-server"><input name="connection" value="2"></div>
            <input type="radio" id="watch-history-every" name="accounts" checked><input type="radio" id="watch-history-chosen" name="accounts">
            <div id="watch-history-accounts"><input type="checkbox" data-watch-account="1" checked><input type="checkbox" data-watch-account="2" checked></div>
            <input id="watch-history-keep" value="5"><div data-watch-status></div><button id="go"></button>`;
        run("sync-accounts");
        const boxes = [...document.querySelectorAll("[data-watch-account]")];
        expect(boxes.every((box) => box.disabled)).toBe(true);
        run("save", document.getElementById("go"));
        await settle();
        expect(request.mock.calls[0]).toEqual(["/ui/settings/watch-history/save", {json: {connection: 2, account_ids: [], keep: 5}}]);

        document.getElementById("watch-history-chosen").checked = true;
        run("sync-accounts");
        boxes[0].checked = false;
        run("save", document.getElementById("go"));
        await settle();
        expect(request.mock.calls[1][1].json.account_ids).toEqual(["2"]);

        boxes[1].checked = false;
        run("save", document.getElementById("go"));
        await settle();
        expect(request).toHaveBeenCalledTimes(2);
        expect(status()).toBe("Choose an account.");
    });

    it("checks and clears every account from the header box, which shows the list's state", () => {
        document.querySelector("#watch-history-save-modal .modal-content").innerHTML = `
            <input type="radio" id="watch-history-every" name="accounts" checked><input type="radio" id="watch-history-chosen" name="accounts">
            <table><thead><tr><th><input type="checkbox" data-watch-all></th></tr></thead><tbody>
                <tr><td><input type="checkbox" data-watch-account="1" checked></td></tr>
                <tr><td><input type="checkbox" data-watch-account="2" checked></td></tr>
            </tbody></table>`;
        const all = document.querySelector("[data-watch-all]");
        const boxes = [...document.querySelectorAll("[data-watch-account]")];
        run("sync-accounts");
        expect([all.checked, all.indeterminate, all.disabled]).toEqual([true, false, true]);

        document.getElementById("watch-history-chosen").checked = true;
        run("sync-accounts");
        expect(all.disabled).toBe(false);
        boxes[0].checked = false;
        run("account", boxes[0]);
        expect([all.checked, all.indeterminate]).toEqual([false, true]);

        all.checked = true;
        run("all", all);
        expect(boxes.map((box) => box.checked)).toEqual([true, true]);
        expect(all.indeterminate).toBe(false);
        all.checked = false;
        run("all", all);
        expect(boxes.map((box) => box.checked)).toEqual([false, false]);
        expect([all.checked, all.indeterminate]).toEqual([false, false]);
    });

    it("checks every account of a restore from the header box, which needs another dry run", async () => {
        await openRestore();
        await endDryRun();
        const holder = document.getElementById("watch-history-preview");
        holder.innerHTML = `<table data-watch-preview="41" data-watch-changes="12"><thead><tr><th><input type="checkbox" data-watch-all checked></th></tr></thead>
            <tbody><tr><td><input type="checkbox" data-watch-account="1" checked></td></tr><tr><td><input type="checkbox" data-watch-account="2" disabled></td></tr></tbody></table>`;
        const all = holder.querySelector("[data-watch-all]");
        all.checked = false;
        run("all", all);
        expect(holder.querySelector('[data-watch-account="1"]').checked).toBe(false);
        expect(holder.querySelector('[data-watch-account="2"]').checked).toBe(false);
        expect(commit().disabled).toBe(true);
        expect(status()).toBe("The options changed. Dry Run compares again.");

        holder.querySelector('[data-watch-account="1"]').checked = true;
        run("changed");
        expect([all.checked, all.indeterminate]).toEqual([true, false]);
    });

    describe("the account boxes during a dry run", () => {
        const TABLE = `<table><thead><tr><th><input type="checkbox" data-watch-all checked></th></tr></thead><tbody>
            <tr><td><input type="checkbox" data-watch-account="1" checked></td></tr>
            <tr><td><input type="checkbox" data-watch-account="2" checked></td></tr>
            <tr class="is-disabled"><td><input type="checkbox" data-watch-account="3" disabled></td></tr></tbody></table>`;
        const boxes = () => [...document.querySelectorAll("[data-watch-account], [data-watch-all]")].map((box) => box.disabled);

        /** Opens the Restore dialog with a head box, two accounts, and one the server no longer has. */
        async function openWithTable() {
            document.querySelector("#watch-history-restore-modal .modal-content").innerHTML = RESTORE.replace(/(<div id="watch-history-preview">)[\s\S]*?(<\/div>)/, "$1" + TABLE + "$2");
            document.getElementById("watch-history-restore-modal").hidden = false;
            run("restore-opened");
            await settle();
        }

        it("are grayed out with the head box while it runs, after it read them", async () => {
            await openWithTable();
            expect(request.mock.calls[0][1].json.account_ids).toEqual([]);
            expect(boxes()).toEqual([true, true, true, true]);
            run("changed");
            expect(boxes()).toEqual([true, true, true, true]);
        });

        it("come back when its answer arrives", async () => {
            window.htmx.ajax.mockImplementationOnce(async () => {
                document.getElementById("watch-history-preview").innerHTML = `<table data-watch-preview="41" data-watch-changes="12">${TABLE.slice("<table>".length)}`;
            });
            await openWithTable();
            await endDryRun();
            expect(boxes()).toEqual([false, false, false, true]);
            expect(commit().disabled).toBe(false);
        });

        it("come back when it fails, and the one the server lacks stays off", async () => {
            await openWithTable();
            await endDryRun({status: "failed", message: "Plex did not answer."});
            expect(boxes()).toEqual([false, false, false, true]);
        });

        it("come back when an option changed while it ran", async () => {
            await openWithTable();
            document.getElementById("watch-history-clear").checked = true;
            run("changed");
            await endDryRun();
            expect(boxes()).toEqual([false, false, false, true]);
        });

        it("come back when its answer cannot be read", async () => {
            window.htmx.ajax.mockImplementationOnce(async () => {});
            await openWithTable();
            await endDryRun();
            expect(boxes()).toEqual([false, false, false, true]);
            expect(commit().disabled).toBe(true);
        });

        it("come back when its results do not load, and Restore stays off", async () => {
            window.htmx.ajax.mockImplementationOnce(async () => {
                throw new Error("htmx:sendError");
            });
            await openWithTable();
            await endDryRun();
            expect(boxes()).toEqual([false, false, false, true]);
            expect([commit().disabled, again().disabled]).toEqual([true, false]);
            expect(status()).toBe("The dry run finished, but its results did not load. Press Dry Run to compare again.");
        });

        it("leave Restore off when the next dry run's results are not swapped in", async () => {
            window.htmx.ajax.mockImplementationOnce(async () => {
                document.getElementById("watch-history-preview").innerHTML = `<table data-watch-preview="41" data-watch-changes="12">${TABLE.slice("<table>".length)}`;
            });
            await openWithTable();
            await endDryRun();
            document.getElementById("watch-history-clear").checked = true;
            run("changed");
            request.mockResolvedValueOnce({ok: true, data: {data: {job_id: 42}}, message: ""});
            window.htmx.ajax.mockImplementationOnce(async () => {});
            run("dry-run");
            await settle();
            follow.get("42")({status: "completed", message: "3 marks would change for 2 accounts."});
            await settle();
            expect(document.querySelector("[data-watch-preview]").dataset.watchPreview).toBe("41");
            expect([commit().disabled, commit().textContent]).toEqual([true, "Restore"]);
            expect(boxes()).toEqual([false, false, false, true]);
            expect(status()).toBe("The dry run finished, but its results did not load. Press Dry Run to compare again.");
        });

        it("come back when it does not start", async () => {
            request.mockResolvedValueOnce({ok: false, data: null, message: "That watch history is no longer there."});
            await openWithTable();
            expect(boxes()).toEqual([false, false, false, true]);
        });

        it("are read as before by the next dry run", async () => {
            await openWithTable();
            await endDryRun({status: "failed", message: "Plex did not answer."});
            document.querySelector('[data-watch-account="2"]').checked = false;
            run("account", document.querySelector('[data-watch-account="2"]'));
            run("dry-run");
            await settle();
            expect(request.mock.calls[1][1].json.account_ids).toEqual(["1"]);
        });
    });

    it("reads the table again when any save ends", () => {
        const refresh = vi.fn();
        document.getElementById("watch-history-table").addEventListener("refresh", refresh);
        expect(pageInits[0][0]).toBe("backups");
        pageInits[0][1]();
        window.dispatchEvent(new CustomEvent("task-progress-event", {detail: {task_key: TASK_KEYS.watchHistorySave, status: "running"}}));
        expect(refresh).not.toHaveBeenCalled();
        window.dispatchEvent(new CustomEvent("task-progress-event", {detail: {task_key: TASK_KEYS.watchHistorySave, status: "completed"}}));
        expect(refresh).toHaveBeenCalledTimes(1);
    });

    it("reads the table again when the page comes back into view, and not when it leaves", () => {
        const refresh = vi.fn();
        document.getElementById("watch-history-table").addEventListener("refresh", refresh);
        pageInits[0][1]();
        const state = vi.spyOn(document, "visibilityState", "get");
        state.mockReturnValue("hidden");
        document.dispatchEvent(new Event("visibilitychange"));
        expect(refresh).not.toHaveBeenCalled();
        state.mockReturnValue("visible");
        document.dispatchEvent(new Event("visibilitychange"));
        // Earlier tests' fresh copies of the module listen too, so the count is not one here.
        expect(refresh).toHaveBeenCalled();
        state.mockRestore();
    });
});
