import {installActionDelegation} from "app/actions";
import {initSettingsForms, installToggleMirror, SETTINGS_SAVE_SETTLE_DELAY_MS} from "app/settings-form";
import {commitDefaults} from "app/settings-defaults";

function render() {
    document.body.innerHTML = `
        <form class="js-settings-form" hx-post="/settings/general/save">
            <input name="general.theme" value="system">
            <div data-settings-form-exclude>
                <input name="client_prefix[]" value="Z:">
                <input name="client_prefix[]" value="X:">
            </div>
            <span id="settings-save-status" class="settings-save-status"></span>
            <button id="settings-save-btn" type="submit">Save Changes</button>
        </form>
    `;
}

function form() {
    return document.querySelector("form");
}

function input() {
    return document.querySelector("input");
}

function saveButton() {
    return document.getElementById("settings-save-btn");
}

function status() {
    return document.getElementById("settings-save-status");
}

function changeValue(value) {
    input().value = value;
    input().dispatchEvent(new Event("input", {bubbles: true}));
}

function requestEvent(name, successful = true) {
    form().dispatchEvent(new CustomEvent(name, {
        detail: {
            elt: form(),
            requestConfig: {path: "/settings/general/save"},
            target: status(),
            successful,
        },
    }));
}

describe("Settings form save state", () => {
    beforeEach(() => {
        render();
        initSettingsForms();
    });

    it("disables Save as soon as a save request starts", () => {
        changeValue("dark");
        expect(saveButton().disabled).toBe(false);

        requestEvent("htmx:beforeRequest");

        expect(saveButton().disabled).toBe(true);
    });

    it("warns before leaving with unsaved settings, including while a save is pending", () => {
        const leave = () => {
            const event = new Event("beforeunload", {cancelable: true});
            window.dispatchEvent(event);
            return event.defaultPrevented;
        };

        expect(leave()).toBe(false);
        changeValue("dark");
        expect(leave()).toBe(true);
        requestEvent("htmx:beforeRequest");
        expect(leave()).toBe(true);
    });

    it("ignores an unrelated HTMX request from another control inside the form", () => {
        changeValue("dark");

        form().dispatchEvent(new CustomEvent("htmx:beforeRequest", {
            detail: {
                elt: input(),
                requestConfig: {path: "/settings/validate-directory"},
            },
        }));

        expect(saveButton().disabled).toBe(false);
    });

    it("advances the baseline and leaves Save disabled after HTMX cleanup", async () => {
        changeValue("dark");
        requestEvent("htmx:beforeRequest");
        status().innerHTML = '<div class="inline-status inline-status--success inline-status--fade"><span class="inline-status__text">Saved.</span></div>';

        requestEvent("htmx:afterRequest");
        // HTMX may restore the submit button even after afterSettle.
        saveButton().disabled = false;
        await new Promise((resolve) => setTimeout(resolve, SETTINGS_SAVE_SETTLE_DELAY_MS + 10));

        expect(saveButton().disabled).toBe(true);
        const leave = new Event("beforeunload", {cancelable: true});
        window.dispatchEvent(leave);
        expect(leave.defaultPrevented).toBe(false);
    });

    it("restores Save after a validation error returned in a normal HTMX response", async () => {
        changeValue("invalid");
        requestEvent("htmx:beforeRequest");
        status().innerHTML = '<div class="inline-status inline-status--error"><span class="inline-status__text">Invalid value.</span></div>';

        requestEvent("htmx:afterRequest");
        await new Promise((resolve) => setTimeout(resolve, SETTINGS_SAVE_SETTLE_DELAY_MS + 10));

        expect(saveButton().disabled).toBe(false);
    });

    it("restores Save after a failed request", async () => {
        changeValue("dark");
        requestEvent("htmx:beforeRequest");

        requestEvent("htmx:afterRequest", false);
        await new Promise((resolve) => setTimeout(resolve, SETTINGS_SAVE_SETTLE_DELAY_MS + 10));

        expect(saveButton().disabled).toBe(false);
    });
});

/**
 * Settings → Security cannot nest its action bar inside the form: the API Tokens
 * card below the form is not part of it. Its Save button therefore sits outside
 * and associates with `form="…"`. A descendant-only lookup found nothing there,
 * wireSettingsForm() bailed out, and the page shipped a Save button that was
 * always enabled and never reflected a save. The inconsistency these pin.
 */
describe("Settings form save state — button associated by form=\"…\"", () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div class="settings-action-bar">
                <span id="settings-save-status" class="settings-save-status"></span>
                <button id="settings-save-btn" type="submit" form="security-auth-form" disabled>
                    Save Changes
                </button>
            </div>
            <form id="security-auth-form" class="js-settings-form" hx-post="/settings/security/save">
                <input name="username" value="admin">
            </form>
            <section>Not part of the form.</section>
        `;
        initSettingsForms();
    });

    it("starts disabled and enables on the first edit", () => {
        expect(saveButton().disabled).toBe(true);

        const field = document.querySelector("input[name=username]");
        field.value = "someone";
        field.dispatchEvent(new Event("input", {bubbles: true}));

        expect(saveButton().disabled).toBe(false);
    });

    it("disables again once the save succeeds", async () => {
        const field = document.querySelector("input[name=username]");
        field.value = "someone";
        field.dispatchEvent(new Event("input", {bubbles: true}));

        form().dispatchEvent(new CustomEvent("htmx:beforeRequest", {
            detail: {elt: form(), requestConfig: {path: "/settings/security/save"}},
        }));
        status().innerHTML = '<div class="inline-status inline-status--success inline-status--fade"><span class="inline-status__text">Saved.</span></div>';
        form().dispatchEvent(new CustomEvent("htmx:afterRequest", {
            detail: {
                elt: form(),
                requestConfig: {path: "/settings/security/save"},
                target: status(),
                successful: true,
            },
        }));
        saveButton().disabled = false;
        await new Promise((resolve) => setTimeout(resolve, SETTINGS_SAVE_SETTLE_DELAY_MS + 10));

        expect(saveButton().disabled).toBe(true);
    });
});

/**
 * Fields mode (Settings → Libraries): the form also encloses the library list and the
 * action bar, so it listens per control rather than form-wide. That list of controls was
 * once literal. The first `input[type=checkbox][onchange]` and the Sonarr layout
 * textarea, and the page grew four exclusion fields and a second toggle past it, none of
 * which could enable Save. It is now derived from the page's own `data-defaults` names.
 */
describe("Settings form save state — fields mode", () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <form id="settings-libraries-form" class="js-settings-form"
                  data-settings-form-mode="fields"
                  hx-post="/settings/libraries/save"
                  data-defaults='{"skip_hidden":"1","scan.parallel_enrichment":"1","library.exclude.ignore_extensions":""}'>
                <label class="switch">
                    <input type="hidden" name="skip_hidden" value="1">
                    <input type="checkbox" checked onchange="">
                </label>
                <label class="switch">
                    <input type="hidden" name="scan.parallel_enrichment" value="1">
                    <input type="checkbox" checked onchange="">
                </label>
                <input name="library.exclude.ignore_extensions" value="">
                <div id="library-list"><button type="button">Add Path</button></div>
                <span id="settings-save-status" class="settings-save-status"></span>
                <button id="settings-reset-btn" type="button" disabled>Reset to Defaults</button>
                <button id="settings-save-btn" type="submit" disabled>Save Changes</button>
            </form>
        `;
        initSettingsForms();
    });

    function resetButton() {
        return document.getElementById("settings-reset-btn");
    }

    it("starts with Save and Reset both disabled when everything is at its default", () => {
        expect(saveButton().disabled).toBe(true);
        expect(resetButton().disabled).toBe(true);
    });

    it("enables Save and Reset when an exclusion field is edited", () => {
        const field = document.querySelector("input[name='library.exclude.ignore_extensions']");
        field.value = "nfo";
        field.dispatchEvent(new Event("input", {bubbles: true}));

        expect(saveButton().disabled).toBe(false);
        expect(resetButton().disabled).toBe(false);
    });

    it("leaves the unchanged settings out of its own save when it opts in", () => {
        form().setAttribute("data-settings-form-post", "changed");
        document.body.innerHTML = document.body.innerHTML;
        initSettingsForms();
        const field = document.querySelector("input[name='library.exclude.ignore_extensions']");
        field.value = "nfo";
        field.dispatchEvent(new Event("input", {bubbles: true}));
        const parameters = Object.fromEntries(new FormData(form()));

        form().dispatchEvent(new CustomEvent("htmx:configRequest", {
            detail: {elt: form(), path: "/settings/libraries/save", parameters},
        }));

        expect(parameters["library.exclude.ignore_extensions"]).toBe("nfo");
        expect(parameters).not.toHaveProperty("skip_hidden");
        expect(parameters).not.toHaveProperty("scan.parallel_enrichment");
    });

    it("posts the stored value of an inverted switch, the opposite of what it shows", () => {
        document.body.innerHTML = `
            <form id="settings-media-table-form" class="js-settings-form" hx-post="/settings/media-table/save"
                  data-defaults='{"ui.top_search_all_libraries":"1"}'>
                <label class="switch">
                    <input type="hidden" name="ui.top_search_all_libraries" value="1">
                    <input type="checkbox" data-action-change="settings.toggle" data-inverted="1">
                </label>
                <button id="settings-reset-btn" type="button" disabled>Reset to Defaults</button>
                <button id="settings-save-btn" type="submit" disabled>Save Changes</button>
            </form>
        `;
        initSettingsForms();
        installActionDelegation();
        const hidden = document.querySelector("input[name='ui.top_search_all_libraries']");
        const box = hidden.nextElementSibling;
        expect(resetButton().disabled).toBe(true);

        box.checked = true;
        box.dispatchEvent(new Event("change", {bubbles: true}));

        expect(hidden.value).toBe("0");
        expect(saveButton().disabled).toBe(false);
        expect(resetButton().disabled).toBe(false);

        commitDefaults(resetButton());

        expect(hidden.value).toBe("1");
        expect(box.checked).toBe(false);
    });

    it("enables Save when the SECOND toggle is switched, not just the first", () => {
        const hidden = document.querySelector("input[name='scan.parallel_enrichment']");
        const box = hidden.nextElementSibling;
        box.checked = false;
        box.dispatchEvent(new Event("change", {bubbles: true}));

        expect(saveButton().disabled).toBe(false);
    });
});

/**
 * A settings tab left open posts only what was edited in it. The same key changed in another
 * tab, or through `/settings/save`, keeps that newer value, because the stale tab no longer
 * sends its old copy. The server writes the keys a request carries and no others.
 */
describe("Settings form save request — changed settings only", () => {
    const SAVE_PATH = "/settings/media-table/save";
    const MARKUP = `
        <div class="settings-page" data-hide-advanced>
            <form id="settings-media-table-form" class="js-settings-form"
                  hx-post="${SAVE_PATH}"
                  data-defaults='{"ui.bulk_rename_confirm_threshold":"200","ui.table_auto_expand_columns":"1","ui.table_pinned_columns":"1","ui.path_display":"server"}'
                  data-settings-form-post="changed">
                <input type="hidden" name="_csrf" value="token">
                <div class="settings-row">
                    <input name="ui.bulk_rename_confirm_threshold" value="250">
                </div>
                <div class="settings-row">
                    <label class="switch">
                        <input type="hidden" name="ui.table_auto_expand_columns" value="0">
                        <input type="checkbox" data-action-change="settings.toggle">
                    </label>
                </div>
                <div class="settings-row" data-advanced>
                    <label class="switch">
                        <input type="hidden" name="ui.table_pinned_columns" value="0">
                        <input type="checkbox" data-action-change="settings.toggle">
                    </label>
                </div>
                <div class="settings-row">
                    <select name="ui.path_display">
                        <option value="server" selected>Server</option>
                        <option value="client">Client</option>
                    </select>
                </div>
                <div data-settings-form-exclude>
                    <input name="server_path[]" value="/media">
                </div>
                <span id="settings-save-status" class="settings-save-status"></span>
                <button id="settings-reset-btn" type="button">Reset defaults</button>
                <button id="settings-save-btn" type="submit">Save</button>
            </form>
        </div>
    `;

    beforeEach(() => {
        document.body.innerHTML = MARKUP;
        initSettingsForms();
    });

    /** @param {string} name */
    function field(name) {
        return document.querySelector(`[name='${name}']`);
    }

    /** @param {string} name */
    function flipToggle(name) {
        const checkbox = field(name).nextElementSibling;
        checkbox.checked = !checkbox.checked;
        checkbox.dispatchEvent(new Event("change", {bubbles: true}));
    }

    /**
     * @param {string} name
     * @param {string} value
     */
    function edit(name, value) {
        field(name).value = value;
        field(name).dispatchEvent(new Event("input", {bubbles: true}));
    }

    /**
     * Builds the parameters HTMX would send for the form, then lets the form edit them the
     * way htmx:configRequest allows.
     *
     * @returns {Object<string, string>}
     */
    function configureSave(elt = form(), path = SAVE_PATH) {
        const parameters = Object.fromEntries(new FormData(form()));
        elt.dispatchEvent(new CustomEvent("htmx:configRequest", {
            bubbles: true,
            detail: {elt, path, parameters},
        }));

        return parameters;
    }

    /** @param {string} statusClass */
    function saveAnswers(statusClass) {
        status().innerHTML = `<div class="inline-status ${statusClass}"><span class="inline-status__text">Answer.</span></div>`;
        form().dispatchEvent(new CustomEvent("htmx:afterRequest", {
            detail: {elt: form(), requestConfig: {path: SAVE_PATH}, target: status(), successful: true},
        }));
    }

    it("leaves an untouched setting out and sends the one that changed", () => {
        edit("ui.bulk_rename_confirm_threshold", "300");

        const sent = configureSave();

        expect(sent["ui.bulk_rename_confirm_threshold"]).toBe("300");
        expect(sent).not.toHaveProperty("ui.table_auto_expand_columns");
        expect(sent).not.toHaveProperty("ui.table_pinned_columns");
        expect(sent).not.toHaveProperty("ui.path_display");
    });

    it("keeps the CSRF token and the fields that are not settings of the page", () => {
        edit("ui.bulk_rename_confirm_threshold", "300");

        const sent = configureSave();

        expect(sent._csrf).toBe("token");
        expect(sent["server_path[]"]).toBe("/media");
    });

    it("sends a switch that changed as the value of its hidden field", () => {
        flipToggle("ui.table_auto_expand_columns");

        const sent = configureSave();

        expect(sent["ui.table_auto_expand_columns"]).toBe("1");
        expect(sent).not.toHaveProperty("ui.bulk_rename_confirm_threshold");
    });

    it("sends a changed advanced setting while advanced rows are hidden", () => {
        flipToggle("ui.table_pinned_columns");

        const sent = configureSave();

        expect(Object.keys(sent).filter((name) => name.startsWith("ui."))).toEqual(["ui.table_pinned_columns"]);
        expect(sent["ui.table_pinned_columns"]).toBe("1");
    });

    it("sends every setting a Reset loaded, including one that already showed its default", () => {
        commitDefaults(document.getElementById("settings-reset-btn"));

        const sent = configureSave();

        expect(sent["ui.bulk_rename_confirm_threshold"]).toBe("200");
        expect(sent["ui.table_auto_expand_columns"]).toBe("1");
        expect(sent["ui.table_pinned_columns"]).toBe("1");
        expect(sent["ui.path_display"]).toBe("server");
    });

    it("sends only the edits made since the last successful save", () => {
        commitDefaults(document.getElementById("settings-reset-btn"));
        configureSave();
        saveAnswers("inline-status--success");

        edit("ui.path_display", "client");
        const sent = configureSave();

        expect(sent["ui.path_display"]).toBe("client");
        expect(sent).not.toHaveProperty("ui.bulk_rename_confirm_threshold");
        expect(sent).not.toHaveProperty("ui.table_auto_expand_columns");
    });

    it("keeps an edit made while the save was in flight for the next save", async () => {
        edit("ui.bulk_rename_confirm_threshold", "300");
        configureSave();
        edit("ui.bulk_rename_confirm_threshold", "400");
        saveAnswers("inline-status--success");
        await new Promise((resolve) => setTimeout(resolve, SETTINGS_SAVE_SETTLE_DELAY_MS + 10));

        expect(saveButton().disabled).toBe(false);
        expect(configureSave()["ui.bulk_rename_confirm_threshold"]).toBe("400");
    });

    it("sends the same edits again after a save the server refused", () => {
        edit("ui.bulk_rename_confirm_threshold", "300");
        configureSave();
        saveAnswers("inline-status--error");

        expect(configureSave()["ui.bulk_rename_confirm_threshold"]).toBe("300");
    });

    it("leaves a request from another control inside the form alone", () => {
        const probe = field("ui.bulk_rename_confirm_threshold");

        const sent = configureSave(probe, "/settings/validate-directory");

        expect(sent["ui.path_display"]).toBe("server");
        expect(sent["ui.table_pinned_columns"]).toBe("0");
    });

    it("sends every field from a form that does not opt in", () => {
        document.body.innerHTML = MARKUP.replace('data-settings-form-post="changed"', "");
        initSettingsForms();
        edit("ui.bulk_rename_confirm_threshold", "300");

        const sent = configureSave();

        expect(sent["ui.path_display"]).toBe("server");
        expect(sent["ui.table_auto_expand_columns"]).toBe("0");
    });
});

/**
 * The action bar's status is a full-width row of its own, so a message left behind after
 * its fade keeps that row, and the gap it opened above the first section, for the rest of
 * the page's life. Errors set `animation: none` and so never fire this event, which is what
 * keeps them on screen until the next save.
 */
describe("Action bar save status", () => {
    // jsdom does not run animations, and its CustomEvent carries no animationName, so the
    // property is defined on the event the way the module reads it.
    function fadeEnd(element, animationName) {
        const event = new CustomEvent("animationend", {bubbles: true});
        if (animationName !== undefined) {
            Object.defineProperty(event, "animationName", {value: animationName});
        }
        element.dispatchEvent(event);
    }

    beforeEach(() => {
        document.body.innerHTML = `
            <form class="js-settings-form" hx-post="/settings/general/save">
                <div class="settings-action-bar">
                    <h1 class="settings-action-bar-title">General</h1>
                    <div class="settings-action-bar-actions">
                        <button id="settings-save-btn" type="submit">Save Changes</button>
                        <span id="settings-save-status" class="settings-save-status"></span>
                    </div>
                </div>
                <span id="outside-status" class="settings-save-status"></span>
            </form>
        `;
        initSettingsForms();
    });

    it("clears the message beneath Save once it finishes fading", () => {
        const host = document.getElementById("settings-save-status");
        host.innerHTML = '<div class="inline-status inline-status--success inline-status--fade"><span class="inline-status__text">Settings saved.</span></div>';

        fadeEnd(host.firstElementChild, "inline-status-fade");

        expect(host.innerHTML).toBe("");
    });

    it("leaves an unrelated animation on the same element alone", () => {
        const host = document.getElementById("settings-save-status");
        host.innerHTML = '<div class="inline-status inline-status--success inline-status--fade"><span class="inline-status__text">Settings saved.</span></div>';

        fadeEnd(host.firstElementChild, "settings-save-pulse");
        fadeEnd(host.firstElementChild);

        expect(host.textContent).toBe("Settings saved.");
    });

    it("leaves a status outside the action bar alone", () => {
        const inline = document.getElementById("outside-status");
        inline.innerHTML = '<div class="inline-status inline-status--success inline-status--fade"><span class="inline-status__text">Saved.</span></div>';

        fadeEnd(inline.firstElementChild, "inline-status-fade");

        expect(inline.textContent).toBe("Saved.");
    });
});
/**
 * A refused save's message takes a row of its own across the header, because a reason of a
 * sentence or two does not fit beside Save, and a success stays beside Save.
 */
describe("Refused save row", () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <form class="js-settings-form" hx-post="/settings/general/save">
                <header class="settings-action-bar">
                    <h1 class="settings-action-bar-title">General</h1>
                    <div class="settings-action-bar-actions">
                        <button id="settings-save-btn" type="submit">Save</button>
                        <span id="settings-save-status" class="settings-save-status"></span>
                    </div>
                </header>
                <input name="general.theme" value="system">
            </form>
        `;
        initSettingsForms();
    });

    function swap(responseText, path = "/settings/general/save") {
        const detail = {
            elt: path === "/settings/general/save" ? form() : input(),
            requestConfig: {path},
            target: status(),
            xhr: {responseText},
        };
        form().dispatchEvent(new CustomEvent("htmx:beforeSwap", {detail}));
        return detail;
    }

    const REFUSED = '<div class="inline-status inline-status--error"><span class="inline-status__text">Not saved, because the folder does not exist.</span></div>';
    const SAVED = '<div class="inline-status inline-status--success inline-status--fade"><span class="inline-status__text">Saved.</span></div>';

    it("swaps a refusal into a row of its own under the header and empties the status beside Save", () => {
        status().innerHTML = SAVED;

        const detail = swap(REFUSED);

        const row = document.querySelector(".settings-action-bar > .settings-save-error");
        expect(row).not.toBeNull();
        expect(row.getAttribute("role")).toBe("alert");
        expect(detail.target).toBe(row);
        expect(status().innerHTML).toBe("");
    });

    it("keeps a success beside Save and empties the row", () => {
        swap(REFUSED).target.innerHTML = REFUSED;

        const detail = swap(SAVED);

        expect(detail.target).toBe(status());
        expect(document.querySelector(".settings-save-error").innerHTML).toBe("");
    });

    it("adds no row until a save is refused", () => {
        swap(SAVED);

        expect(document.querySelector(".settings-save-error")).toBeNull();
    });

    it("leaves another request inside the form alone", () => {
        const detail = swap(REFUSED, "/settings/validate-directory");

        expect(detail.target).toBe(status());
        expect(document.querySelector(".settings-save-error")).toBeNull();
    });
});

// One dispatcher per module instance. Installing it twice would double every call.
installActionDelegation();

/**
 * The Enabled / Disabled caption is a second copy of a setting's state, rendered from it
 * once at page load. A switch that moves without bringing its caption reports the state
 * before the click, which is worse than no caption.
 *
 * The two file-checking switches also imply each other, so each click moves two rows and
 * both captions have to follow.
 */
describe("Settings toggle captions", () => {
    /**
     * One settings row: the hidden field the form posts, the checkbox, and the caption.
     *
     * @param {string} name
     * @param {string} action
     * @param {boolean} on
     * @returns {string}
     */
    function row(name, action, on) {
        return `
            <div class="settings-row">
                <div class="settings-row-value">
                    <label class="switch">
                        <input type="hidden" name="${name}" value="${on ? "1" : "0"}">
                        <input type="checkbox" ${on ? "checked" : ""} data-action-change="${action}">
                    </label>
                    <span class="switch-label">${on ? "Enabled" : "Disabled"}</span>
                </div>
            </div>`;
    }

    /**
     * @param {string} name
     * @returns {{checkbox: HTMLInputElement, hidden: HTMLInputElement, caption: Element}}
     */
    function parts(name) {
        const hidden = document.querySelector(`input[name='${name}']`);

        return {
            hidden,
            checkbox: hidden.nextElementSibling,
            caption: hidden.closest(".settings-row").querySelector(".switch-label"),
        };
    }

    /** @param {HTMLInputElement} checkbox */
    function flip(checkbox) {
        checkbox.checked = !checkbox.checked;
        checkbox.dispatchEvent(new Event("change", {bubbles: true}));
    }

    beforeEach(() => {
        document.body.innerHTML = `<form class="js-settings-form">
            ${row("ui.tree_double_click_navigate", "settings.toggle", true)}
            ${row("ui.check_file", "settings.check-file", true)}
            ${row("ui.check_file_auto_scan", "settings.check-file-auto-scan", true)}
        </form>`;
        initSettingsForms();
    });

    it("brings the caption with an ordinary switch", () => {
        const {checkbox, caption, hidden} = parts("ui.tree_double_click_navigate");

        flip(checkbox);

        expect(caption.textContent).toBe("Disabled");
        expect(hidden.value).toBe("0");
    });

    it("brings the caption back when the switch goes on again", () => {
        const {checkbox, caption} = parts("ui.tree_double_click_navigate");

        flip(checkbox);
        expect(caption.textContent).toBe("Disabled");

        flip(checkbox);

        expect(caption.textContent).toBe("Enabled");
    });

    it("brings its own caption when the file check is switched off", () => {
        const check = parts("ui.check_file");

        flip(check.checkbox);

        expect(check.caption.textContent).toBe("Disabled");
        expect(check.hidden.value).toBe("0");
    });

    it("brings the auto-scan caption with it, because switching the check off takes it too", () => {
        const check = parts("ui.check_file");
        const autoScan = parts("ui.check_file_auto_scan");

        flip(check.checkbox);

        expect(autoScan.checkbox.checked).toBe(false);
        expect(autoScan.caption.textContent).toBe("Disabled");
    });

    it("brings its own caption when the auto-scan is switched on", () => {
        const check = parts("ui.check_file");
        const autoScan = parts("ui.check_file_auto_scan");
        flip(check.checkbox);

        flip(autoScan.checkbox);

        expect(autoScan.caption.textContent).toBe("Enabled");
        expect(autoScan.hidden.value).toBe("1");
    });

    it("brings the check caption back, because switching the auto-scan on turns the check on", () => {
        const check = parts("ui.check_file");
        const autoScan = parts("ui.check_file_auto_scan");
        flip(check.checkbox);

        flip(autoScan.checkbox);

        expect(check.checkbox.checked).toBe(true);
        expect(check.caption.textContent).toBe("Enabled");
    });

    it("leaves a switch with no caption alone rather than throwing", () => {
        document.body.innerHTML = `<form class="js-settings-form">
            <label class="switch">
                <input type="hidden" name="value" value="1">
                <input type="checkbox" checked data-action-change="settings.toggle">
            </label>
        </form>`;
        initSettingsForms();
        const checkbox = document.querySelector("input[type='checkbox']");

        flip(checkbox);

        expect(document.querySelector("input[name='value']").value).toBe("0");
    });
});

describe("a settings choice", () => {
    it("names the checked value on its row, which shows that value's sentence", () => {
        document.body.innerHTML = `<form class="js-settings-form">
            <div class="settings-row" data-choice="0">
                <input type="radio" name="library_read_only" value="1" data-action-change="settings.choice">
                <input type="radio" name="library_read_only" value="0" checked data-action-change="settings.choice">
            </div>
        </form>`;
        initSettingsForms();
        const readOnly = /** @type {HTMLInputElement} */ (document.querySelector("input[value='1']"));

        readOnly.checked = true;
        readOnly.dispatchEvent(new Event("change", {bubbles: true}));

        expect(/** @type {HTMLElement} */ (document.querySelector(".settings-row")).dataset.choice).toBe("1");
    });
});

/**
 * A form that saves on `change` reads its fields in a listener on the form, the way htmx's
 * `hx-trigger="change"` does, and that listener runs before the document's action
 * delegation. The memory widget's auto-release switch is one such form. The listener on the
 * form here stands in for htmx and records what the request would carry.
 */
describe("a switch in a form that saves on change", () => {
    beforeAll(() => {
        installToggleMirror();
    });

    /**
     * @param {boolean} on
     * @returns {{form: HTMLFormElement, checkbox: HTMLInputElement, posted: string[]}}
     */
    function render(on) {
        document.body.innerHTML = `
            <form class="mem-auto-release" hx-post="/settings/general/save" hx-trigger="change">
                <label class="switch switch--sm">
                    <input type="hidden" name="memory.auto_release_enabled" value="${on ? "1" : "0"}">
                    <input type="checkbox" role="switch" data-action-change="settings.toggle" ${on ? "checked" : ""}>
                </label>
            </form>`;
        const form = /** @type {HTMLFormElement} */ (document.querySelector("form"));
        /** @type {string[]} */
        const posted = [];
        form.addEventListener("change", () => {
            posted.push(String(new FormData(form).get("memory.auto_release_enabled")));
        });

        return {form, checkbox: /** @type {HTMLInputElement} */ (form.querySelector('input[type="checkbox"]')), posted};
    }

    it("posts 0 when the switch is turned off", () => {
        const {checkbox, posted} = render(true);

        checkbox.click();

        expect(posted).toEqual(["0"]);
    });

    it("posts 1 when the switch is turned on", () => {
        const {checkbox, posted} = render(false);

        checkbox.click();

        expect(posted).toEqual(["1"]);
    });

    it("leaves a named checkbox's hidden fallback alone", () => {
        document.body.innerHTML = `
            <label class="switch">
                <input type="hidden" name="sync" value="0">
                <input type="checkbox" role="switch" name="sync" value="1">
            </label>`;
        const checkbox = /** @type {HTMLInputElement} */ (document.querySelector('input[type="checkbox"]'));

        checkbox.click();

        expect(/** @type {HTMLInputElement} */ (document.querySelector('input[type="hidden"]')).value).toBe("0");
    });
});
