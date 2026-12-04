/**
 * Tests for the Notifications page: a row's fields, the switch that reverts on a refusal, and
 * the events the target dialog reads, the Script fields its save sends, and the rows and token
 * of a chat target.
 *
 * Mirrors: web/assets/js/app/settings-notifications.js, web/assets/js/app/notification-target-dialog.js
 */

import {describe, it, expect, beforeEach, vi} from "vitest";
import {rowFields, toggleTarget} from "app/settings-notifications";
import {EMPTY_SCRIPT_LIST_MESSAGE, initTargetDialog, openTargetDialog, readEvents, savePayload, showTestResult, testTarget} from "app/notification-target-dialog";
import {getCombobox} from "app/combobox";
import {requestJson} from "app/json-request";
import {installActionDelegation} from "app/actions";
import {toast} from "app/toast";

vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/toast", () => ({toast: {error: vi.fn(), success: vi.fn(), warning: vi.fn()}}));
vi.mock("app/mercure-stream", () => ({isMercureLive: vi.fn(() => true), onMercureOpen: vi.fn()}));

/**
 * @param {Record<string, unknown>} fields
 * @returns {HTMLElement}
 */
function targetRow(fields) {
    document.body.innerHTML = `<table><tbody><tr class="notifications-row"><td><input type="checkbox" checked></td></tr></tbody></table>`;
    const row = /** @type {HTMLElement} */ (document.querySelector(".notifications-row"));
    row.dataset.notificationTarget = JSON.stringify(fields);
    return row;
}

describe("rowFields", () => {
    it("reads the target a row names", () => {
        expect(rowFields(targetRow({id: 4, name: "Home Automation"}))).toEqual({id: 4, name: "Home Automation"});
    });

    it("answers null for a row with no stored target", () => {
        expect(rowFields(targetRow({id: 0}))).toBeNull();
        const row = targetRow({id: 1});
        row.dataset.notificationTarget = "{not json";
        expect(rowFields(row)).toBeNull();
    });
});

describe("toggleTarget", () => {
    beforeEach(() => {
        vi.mocked(requestJson).mockReset();
        vi.mocked(toast.error).mockReset();
    });

    it("puts the switch back and says why when the server refuses", async () => {
        const row = targetRow({id: 4, name: "Imported"});
        const input = /** @type {HTMLInputElement} */ (row.querySelector("input"));
        vi.mocked(requestJson).mockResolvedValue({ok: false, status: 400, message: "Cannot send. It has no address."});

        await toggleTarget(input);

        expect(vi.mocked(requestJson).mock.calls[0][0]).toBe("/ui/settings/notifications/4/enabled");
        expect(input.checked).toBe(false);
        expect(toast.error).toHaveBeenCalledWith("Cannot send. It has no address.");
    });

    it("dims a row whose target was switched off", async () => {
        const row = targetRow({id: 4, name: "Home Automation"});
        const input = /** @type {HTMLInputElement} */ (row.querySelector("input"));
        input.checked = false;
        vi.mocked(requestJson).mockResolvedValue({ok: true, status: 200, data: {}});

        await toggleTarget(input);

        expect(vi.mocked(requestJson).mock.calls[0][1]).toEqual({json: {enabled: false}});
        expect(row.classList.contains("is-disabled")).toBe(true);
    });
});

describe("readEvents", () => {
    it("reads only the checked events, each with its check conditions", () => {
        document.body.innerHTML = `
            <div id="nt-events">
                <div class="notification-event" data-event="task.finished">
                    <input type="checkbox" data-event-toggle checked>
                    <div data-conditions><input type="checkbox" data-condition="changedOnly" checked></div>
                </div>
                <div class="notification-event" data-event="scan.finished">
                    <input type="checkbox" data-event-toggle>
                    <div data-conditions><input type="checkbox" data-condition="changedOnly" checked></div>
                </div>
                <div class="notification-event" data-event="update.available">
                    <input type="checkbox" data-event-toggle checked>
                </div>
            </div>`;

        expect(readEvents()).toEqual({"task.finished": {changedOnly: true}, "update.available": {}});
    });
});

describe("savePayload", () => {
    it("sends a Script target's file and time limit as the dialog opened them", () => {
        document.body.innerHTML = `
            <div id="notification-target-modal" class="modal-backdrop" hidden>
                <div class="modal-content">
                    <div id="notification-target-form" data-condition-choices="{}" data-event-defaults="{}">
                        <input type="text" id="nt-name">
                        <div id="nt-script" data-script-names='["notify.sh","backup.sh"]'></div>
                        <input type="number" id="nt-time-limit" value="60">
                        <div id="nt-events"></div>
                        <div id="nt-path-mappings"></div>
                    </div>
                    <button id="nt-save" hidden></button>
                </div>
            </div>`;

        openTargetDialog({id: 4, name: "Home Script", kind: "script", enabled: true, pathMappings: [], events: {}, stored: {url: false, headers: false}, script: "backup.sh", timeLimit: 30});

        expect(savePayload()).toMatchObject({kind: "script", name: "Home Script", script: "backup.sh", time_limit: "30"});
    });
});

describe("openTargetDialog", () => {
    it("shows the rows whose kind list names the target's kind and posts its token", () => {
        document.body.innerHTML = `
            <div id="notification-target-modal" hidden>
                <div class="modal-content">
                    <div id="notification-target-form" data-condition-choices="{}" data-event-defaults="{}">
                        <input id="nt-name">
                        <div id="address-row" data-target-kind="webhook discord ntfy apprise">
                            <p id="webhook-desc" data-target-kind="webhook"></p>
                            <p id="ntfy-desc" data-target-kind="ntfy"></p>
                            <input id="nt-url">
                            <p id="nt-url-hint" hidden></p>
                        </div>
                        <div id="headers-row" data-target-kind="webhook"><textarea id="nt-headers"></textarea></div>
                        <div id="token-row" data-target-kind="ntfy">
                            <input id="nt-token">
                            <p id="nt-token-hint" hidden><span id="nt-token-hint-text"></span><button type="button">Remove</button></p>
                        </div>
                        <div id="nt-events"></div>
                        <div id="nt-path-mappings"></div>
                    </div>
                    <button id="nt-save" type="button" hidden></button>
                </div>
            </div>`;

        openTargetDialog({id: 3, name: "Phone", kind: "ntfy", enabled: true, pathMappings: [], events: {}, stored: {url: true, headers: false, token: true}});

        const hidden = (/** @type {string} */ id) => /** @type {HTMLElement} */ (document.getElementById(id)).hidden;
        expect(hidden("address-row")).toBe(false);
        expect(hidden("ntfy-desc")).toBe(false);
        expect(hidden("webhook-desc")).toBe(true);
        expect(hidden("headers-row")).toBe(true);
        expect(hidden("token-row")).toBe(false);
        expect(hidden("nt-token-hint")).toBe(false);

        /** @type {HTMLInputElement} */ (document.getElementById("nt-token")).value = " tk_new ";
        expect(savePayload()).toMatchObject({kind: "ntfy", name: "Phone", url: "", token: "tk_new", token_cleared: false});
    });

    it("opens an Apprise target on its stored tag and posts the tag only for Apprise", () => {
        document.body.innerHTML = dialogMarkup();

        openTargetDialog({id: 6, name: "Apprise", kind: "apprise", enabled: true, pathMappings: [], events: {}, stored: {url: true, headers: false, token: false}, tag: "devops"});
        expect(/** @type {HTMLInputElement} */ (document.getElementById("nt-tag")).value).toBe("devops");
        /** @type {HTMLInputElement} */ (document.getElementById("nt-tag")).value = " devops, admin ";
        expect(savePayload()).toMatchObject({kind: "apprise", tag: "devops, admin"});

        openTargetDialog({id: 3, name: "Phone", kind: "ntfy", enabled: true, pathMappings: [], events: {}, stored: {url: true, headers: false, token: false}});
        /** @type {HTMLInputElement} */ (document.getElementById("nt-tag")).value = "left over";
        expect(savePayload()).toMatchObject({kind: "ntfy", tag: ""});
    });

    it("opens a Discord target on its stored name and posts the name only for Discord", () => {
        document.body.innerHTML = dialogMarkup();
        const postAs = () => /** @type {HTMLInputElement} */ (document.getElementById("nt-post-as"));

        openTargetDialog({id: 6, name: "Chat", kind: "discord", enabled: true, pathMappings: [], events: {}, stored: {url: true, headers: false, token: false}, postAs: "Tabularr"});
        expect(postAs().value).toBe("Tabularr");
        postAs().value = " Media ";
        expect(savePayload()).toMatchObject({kind: "discord", post_as: "Media"});

        openTargetDialog({id: 3, name: "Phone", kind: "ntfy", enabled: true, pathMappings: [], events: {}, stored: {url: true, headers: false, token: false}});
        postAs().value = "left over";
        expect(savePayload()).toMatchObject({kind: "ntfy", post_as: ""});
    });
});

describe("message choices", () => {
    /** The dialog with two events, each holding the message choices a chat target shows. */
    function messageMarkup() {
        const event = (/** @type {string} */ kind, /** @type {string} */ conditions) => `
            <div class="notification-event" data-event="${kind}">
                <input type="checkbox" data-event-toggle>
                <button type="button" data-event-expand aria-expanded="false" hidden></button>
                <span data-desc="each" data-target-kind="webhook script"></span>
                <span data-desc="run" data-target-kind="discord ntfy apprise"></span>
                <div data-conditions hidden>
                    ${conditions}
                    <details data-message data-target-kind="discord ntfy apprise">
                        <summary><span data-message-meta hidden>Changed</span></summary>
                        <input type="checkbox" data-message-fact="started_by" checked>
                        <input type="checkbox" data-message-fact="duration" checked>
                        <textarea data-message-template>{message}</textarea>
                        <button type="button" data-action="notifications.insert-name" data-name="started_by"></button>
                    </details>
                </div>
            </div>`;
        return `
            <div id="notification-target-modal" hidden>
                <div class="modal-content">
                    <div id="notification-target-form" data-condition-choices="{}" data-event-defaults="{}">
                        <input id="nt-name">
                        <input id="nt-url">
                        <div id="nt-events">
                            ${event("task.finished", '<div class="grid"><input type="checkbox" data-condition="changedOnly"></div>')}
                            ${event("update.available", "")}
                            ${event("file.changed", '<div class="grid"><div id="nt-file-changed-tasks" data-condition="tasks" data-condition-control="multi" data-condition-required></div></div>')}
                        </div>
                        <div id="nt-path-mappings"></div>
                    </div>
                    <p id="nt-status"></p>
                    <button id="nt-save" type="button" data-action="notifications.save-target" hidden></button>
                </div>
            </div>`;
    }

    /** @param {string} kind */
    function settings(kind) {
        return /** @type {HTMLElement} */ (row(kind).querySelector("[data-conditions]"));
    }

    /** @param {string} kind */
    function chevron(kind) {
        return /** @type {HTMLButtonElement} */ (row(kind).querySelector("[data-event-expand]"));
    }

    /** @param {string} kind */
    function row(kind) {
        return /** @type {HTMLElement} */ (document.querySelector(`[data-event="${kind}"]`));
    }

    it("opens a chat target on its stored choices and posts them for the checked events", () => {
        document.body.innerHTML = messageMarkup();

        openTargetDialog({
            id: 2, name: "Discord", kind: "discord", enabled: true, pathMappings: [], stored: {url: true, headers: false, token: false},
            events: {"task.finished": {}, "update.available": {}},
            messages: {"task.finished": {template: "{subject} by {started_by}", hiddenFacts: ["duration"]}},
        });

        const finished = row("task.finished");
        expect(/** @type {HTMLTextAreaElement} */ (finished.querySelector("[data-message-template]")).value).toBe("{subject} by {started_by}");
        expect(/** @type {HTMLInputElement} */ (finished.querySelector("[data-message-fact='duration']")).checked).toBe(false);
        expect(/** @type {HTMLDetailsElement} */ (finished.querySelector("[data-message]")).open).toBe(true);
        expect(/** @type {HTMLElement} */ (finished.querySelector("[data-message-meta]")).hidden).toBe(false);
        expect(/** @type {HTMLDetailsElement} */ (row("update.available").querySelector("[data-message]")).open).toBe(false);
        expect(/** @type {HTMLElement} */ (finished.querySelector("[data-desc='run']")).hidden).toBe(false);
        expect(/** @type {HTMLElement} */ (finished.querySelector("[data-desc='each']")).hidden).toBe(true);
        expect(settings("task.finished").hidden).toBe(false);
        expect(chevron("task.finished").getAttribute("aria-expanded")).toBe("true");
        expect(settings("update.available").hidden).toBe(true);
        expect(chevron("update.available").hidden).toBe(false);
        expect(savePayload().messages).toEqual({
            "task.finished": {template: "{subject} by {started_by}", hiddenFacts: ["duration"]},
            "update.available": {template: "{message}", hiddenFacts: []},
        });
    });

    it("closes a fold whose choices went back to the defaults when the dialog opens again", () => {
        document.body.innerHTML = messageMarkup();
        initTargetDialog();
        const custom = {"task.finished": {hiddenFacts: ["duration"]}};
        openTargetDialog({id: 2, name: "Discord", kind: "discord", enabled: true, pathMappings: [], stored: {url: true, headers: false, token: false}, events: {"task.finished": {}}, messages: custom});
        const box = /** @type {HTMLInputElement} */ (row("task.finished").querySelector("[data-message-fact='duration']"));
        box.click();

        expect(/** @type {HTMLElement} */ (row("task.finished").querySelector("[data-message-meta]")).hidden).toBe(true);
        expect(/** @type {HTMLDetailsElement} */ (row("task.finished").querySelector("[data-message]")).open).toBe(true);

        openTargetDialog({id: 2, name: "Discord", kind: "discord", enabled: true, pathMappings: [], stored: {url: true, headers: false, token: false}, events: {"task.finished": {}}});
        expect(/** @type {HTMLDetailsElement} */ (row("task.finished").querySelector("[data-message]")).open).toBe(false);
    });

    it("hides a block that holds nothing the kind shows and posts no choices for a webhook", () => {
        document.body.innerHTML = messageMarkup();

        openTargetDialog({id: 1, name: "Hook", kind: "webhook", enabled: true, pathMappings: [], stored: {url: true, headers: false, token: false}, events: {"task.finished": {}, "update.available": {}}});

        expect(settings("task.finished").hidden).toBe(true);
        expect(chevron("task.finished").hidden).toBe(false);
        expect(settings("update.available").hidden).toBe(true);
        expect(chevron("update.available").hidden).toBe(true);
        expect(/** @type {HTMLElement} */ (row("task.finished").querySelector("[data-desc='each']")).hidden).toBe(false);
        expect(/** @type {HTMLElement} */ (row("task.finished").querySelector("[data-desc='run']")).hidden).toBe(true);
        expect(savePayload().messages).toEqual({});

    });

    it("opens an event's settings from its chevron and leaves them as they are on a check", () => {
        document.body.innerHTML = messageMarkup();
        initTargetDialog();
        openTargetDialog({id: 1, name: "Hook", kind: "webhook", enabled: true, pathMappings: [], stored: {url: true, headers: false, token: false}, events: {}});

        /** @type {HTMLInputElement} */ (row("task.finished").querySelector("[data-event-toggle]")).click();
        expect(settings("task.finished").hidden).toBe(true);

        chevron("task.finished").click();
        expect(settings("task.finished").hidden).toBe(false);
        expect(chevron("task.finished").getAttribute("aria-expanded")).toBe("true");

        chevron("task.finished").click();
        expect(settings("task.finished").hidden).toBe(true);
    });

    it("opens the settings of a checked event that cannot work until a field is filled", () => {
        document.body.innerHTML = messageMarkup();
        initTargetDialog();
        openTargetDialog({id: 1, name: "Hook", kind: "webhook", enabled: true, pathMappings: [], stored: {url: true, headers: false, token: false}, events: {}});

        /** @type {HTMLInputElement} */ (row("file.changed").querySelector("[data-event-toggle]")).click();

        expect(settings("file.changed").hidden).toBe(false);
    });

    it("writes a name at the cursor, replacing the selection", () => {
        document.body.innerHTML = messageMarkup();
        openTargetDialog({id: 2, name: "Discord", kind: "discord", enabled: true, pathMappings: [], stored: {url: true, headers: false, token: false}, events: {"task.finished": {}}});
        const template = /** @type {HTMLTextAreaElement} */ (row("task.finished").querySelector("[data-message-template]"));
        template.value = "Run by NAME.";
        template.setSelectionRange(7, 11);
        installActionDelegation();

        /** @type {HTMLButtonElement} */ (row("task.finished").querySelector("[data-action='notifications.insert-name']")).click();

        expect(template.value).toBe("Run by {started_by}.");
    });

    // The test above installed the action delegation, which a second install would double.
    it("closes on a stored save and stays open on a refusal", async () => {
        document.body.innerHTML = messageMarkup();
        initTargetDialog();
        const modal = /** @type {HTMLElement} */ (document.getElementById("notification-target-modal"));
        const save = /** @type {HTMLButtonElement} */ (document.getElementById("nt-save"));

        vi.mocked(requestJson).mockResolvedValueOnce({ok: false, status: 400, message: "It has no address."});
        openTargetDialog({id: 1, name: "Hook", kind: "webhook", enabled: true, pathMappings: [], stored: {url: true, headers: false, token: false}, events: {}});
        /** @type {HTMLInputElement} */ (document.getElementById("nt-name")).value = "Home Hook";
        save.hidden = false;
        save.disabled = false;
        save.click();
        await vi.waitFor(() => expect(document.getElementById("nt-status")?.textContent).toContain("It has no address."));
        expect(modal.hidden).toBe(false);

        vi.mocked(requestJson).mockResolvedValueOnce({ok: true, status: 200, data: {data: {id: 1}}});
        save.click();
        await vi.waitFor(() => expect(modal.hidden).toBe(true));
    });
});

describe("testTarget", () => {

    beforeEach(() => {
        vi.mocked(requestJson).mockReset();
    });

    it("drops a test's answer that arrives after the dialog opened on another target", async () => {
        document.body.innerHTML = dialogMarkup();
        /** @type {(value: unknown) => void} */
        let answer = () => {};
        vi.mocked(requestJson).mockReturnValue(new Promise((resolve) => {
            answer = resolve;
        }));
        openTargetDialog({id: 4, name: "Home Automation", kind: "webhook", enabled: true, pathMappings: [], events: {}, stored: {url: true, headers: false, token: false}});

        const sending = testTarget();
        await Promise.resolve();
        expect(vi.mocked(requestJson).mock.calls[0][0]).toBe("/ui/settings/notifications/4/test");
        openTargetDialog({id: 5, name: "Phone", kind: "ntfy", enabled: true, pathMappings: [], events: {}, stored: {url: true, headers: false, token: false}});
        answer({ok: true, status: 200, data: {data: {eventId: "evt-old"}}});
        await sending;

        showTestResult({event_id: "evt-old", state: "delivered", status: 204, duration_ms: 12});
        expect(document.getElementById("nt-status")?.textContent?.trim()).toBe("");
    });

    it("shows the result of a test whose dialog is still open", async () => {
        document.body.innerHTML = dialogMarkup();
        vi.mocked(requestJson).mockResolvedValue({ok: true, status: 200, data: {data: {eventId: "evt-new"}}});
        openTargetDialog({id: 4, name: "Home Automation", kind: "webhook", enabled: true, pathMappings: [], events: {}, stored: {url: true, headers: false, token: false}});

        await testTarget();
        showTestResult({event_id: "evt-new", state: "delivered", status: 204, duration_ms: 12});

        expect(document.getElementById("nt-status")?.textContent).toContain("Delivered with HTTP 204 in 12 ms.");
    });
});

/** A dialog with the fields every kind uses, the Apprise tag among them, and its status line. */
function dialogMarkup() {
    return `
        <div id="notification-target-modal" hidden>
            <div class="modal-content">
                <div id="notification-target-form" data-condition-choices="{}" data-event-defaults="{}">
                    <input id="nt-name">
                    <input id="nt-url">
                    <p id="nt-url-hint" hidden></p>
                    <div id="tag-row" data-target-kind="apprise"><input id="nt-tag"></div>
                    <div id="post-as-row" data-target-kind="discord"><input id="nt-post-as"></div>
                    <div id="nt-events"></div>
                    <div id="nt-path-mappings"></div>
                </div>
                <p id="nt-status"></p>
                <button id="nt-save" type="button" hidden></button>
            </div>
        </div>`;
}

describe("lists that open with no choices", () => {
    // The registry outlives a test's markup, so a list an earlier test built under the same id
    // goes first.
    beforeEach(() => {
        ["nt-script", "nt-task-libraries", "nt-task-tasks"].forEach((id) => getCombobox(id)?.destroy());
    });

    /** @param {string} names the scripts folder's files, as JSON */
    function dialogWith(names) {
        document.body.innerHTML = `
            <div id="notification-target-modal" class="modal-backdrop" hidden>
                <div class="modal-content">
                    <div id="notification-target-form" data-condition-choices='{"libraries":[],"tasks":[{"value":"a1","label":"Library Scan"}]}' data-event-defaults="{}">
                        <input type="text" id="nt-name">
                        <div id="nt-script" data-script-names='${names}'></div>
                        <input type="number" id="nt-time-limit" value="60">
                        <div id="nt-events">
                            <div class="notification-event" data-event="task.finished">
                                <input type="checkbox" data-event-toggle>
                                <div id="nt-task-libraries" data-condition="libraries" data-condition-control="multi" data-condition-source="libraries"></div>
                                <div id="nt-task-tasks" data-condition="tasks" data-condition-control="multi" data-condition-source="tasks"></div>
                            </div>
                        </div>
                        <div id="nt-path-mappings"></div>
                    </div>
                    <button id="nt-save" hidden></button>
                </div>
            </div>`;
        openTargetDialog({id: 4, name: "Home Script", kind: "script", enabled: true, pathMappings: [], events: {}, stored: {url: false, headers: false}, script: "", timeLimit: 60});
    }

    /** @param {string} id */
    function emptyLineOf(id) {
        getCombobox(id).open();
        return document.getElementById(id)?.querySelector(".combobox-menu__empty");
    }

    it("says where a script goes while the scripts folder holds none", () => {
        dialogWith("[]");

        expect(emptyLineOf("nt-script")?.textContent).toBe(EMPTY_SCRIPT_LIST_MESSAGE);
        expect(EMPTY_SCRIPT_LIST_MESSAGE).toBe("There is no script in the scripts folder yet. The line under this list says where to put one.");
    });

    it("lists the scripts and says nothing more once the folder holds one", () => {
        dialogWith('["notify.sh"]');

        expect(emptyLineOf("nt-script")).toBeNull();
    });

    it("says that a target with no libraries matches every library, and where to add one", () => {
        dialogWith("[]");

        const line = emptyLineOf("nt-task-libraries");
        expect(line?.textContent).toBe("You have no libraries yet, so this matches every library. Add one on the Libraries page.");
        expect(line?.querySelector(".option-name")?.textContent).toBe("Libraries");
        expect(emptyLineOf("nt-task-tasks")).toBeNull();
    });
});
