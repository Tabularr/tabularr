/**
 * The setup's Connections step at /setup/connections.
 *
 * Add Connection and Edit open the Connections page's dialog over the step. A found app
 * connects in its own row through the same Test and save that dialog uses, so every check it
 * makes holds here too. A found Plex signs in through the dialog's Plex sign-in, which picks
 * the server that answered here among the account's servers, and a found Jellyfin's Quick
 * Connect runs in the dialog the same way. A found Jellyfin or Emby signs in with a username
 * and password in its row, through the dialog's own password sign-in. Each of the three takes a
 * pasted key in place of its sign-in. Once anything saves, the step's apps are drawn again from
 * the server, or the row of a metadata provider.
 *
 * The rows are drawn again only while no row connects, so each refusal reaches its row. What a
 * row holds is carried over by its type and its address as drawn. A typed key stays a value in
 * the page, and only the row's own Connect sends it.
 *
 * The section of choices for every connection is drawn with the apps, and a drawing tells the
 * step its fields hold what the settings hold. A choice the person touched is carried over, and
 * its note says that saving the step sets every connection to it. The warning under Scan
 * Requests follows its checked choice.
 */

import {registerActions} from "app/actions";
import {extractErrorMessage} from "app/core";
import {postForm} from "app/csrf";
import {toast} from "app/toast";
import {requestJson} from "app/json-request";
import {startSignInFor} from "app/connection-autofill";
import {SETUP_FIELDS_DRAWN_EVENT} from "app/setup-events";
import {installFillGuard} from "app/fill-guard";
import {connectionIdFromName, initConnectionDialog, openConnectionDialog, openConnectionDialogFor} from "app/settings-connections";

/** The event `#setup-apps` asks the server for its rows again on. */
const REFRESH_EVENT = "setup-apps-refresh";

/** The connection dialog's save, which the step watches to draw its apps again. */
const UPSERT_PATH = "/settings/connections/upsert";

/** The grants of the found rows being connected, which a page that is left drops. @type {Set<string>} */
const heldGrants = new Set();

/** Tells the server to drop grants no row will save. @param {string[]} grants */
function cancelGrants(grants) {
    void requestJson("/settings/connections/sign-in/cancel", {json: {grants}, keepalive: true});
}

/** The dialog's password sign-in, which a found Jellyfin or Emby row signs in through. */
const PASSWORD_SIGN_IN_PATH = "/settings/connections/sign-in/password";

/** What a save that failed with no reason of its own says. */
const NOT_SAVED_TEXT = "The connection was not saved.";

/** What a save the server answered with the sign-in page says. */
const SIGNED_OUT_TEXT = "The connection was not saved, because this browser is signed out. Sign in, then connect it again.";

/**
 * An address typed as `host:port`, such as `127.0.0.1:8989` or `[::1]:8989`.
 *
 * @param {string} text
 * @returns {{address: string, port: number}|null}
 */
export function parseAddress(text) {
    const match = /^(\[[0-9A-Fa-f:.]+\]|[^\s:/[\]]+):(\d{1,5})$/.exec(text.trim());
    if (!match) {
        return null;
    }
    const port = Number(match[2]);
    return port >= 1 && port <= 65535 ? {address: match[1], port} : null;
}

/**
 * The found rows that connect now.
 *
 * @type {Set<HTMLFormElement>}
 */
const connectingRows = new Set();

/** Whether the apps are to be drawn again once no row connects. */
let redrawWaits = false;

/**
 * The rows whose connection was saved, which the next drawing leaves out.
 *
 * @type {WeakSet<HTMLFormElement>}
 */
const connectedRows = new WeakSet();

/**
 * What one found row holds that its drawing did not give it.
 *
 * @typedef {object} RowState
 * @property {Map<string, string>} values each typed field by name
 * @property {string} status
 * @property {{name: string, start: number|null, end: number|null}|null} focus
 */

/**
 * The rows' states between a drawing's answer and its swap.
 *
 * @type {Map<string, RowState>}
 */
let heldRows = new Map();

/** Whether a row on the page connects now. */
function rowConnects() {
    return [...connectingRows].some(form => form.isConnected);
}

/** Asks the server for the step's apps again, or once no row connects. */
function refreshApps() {
    redrawWaits = rowConnects();
    if (!redrawWaits) {
        document.getElementById("setup-apps")?.dispatchEvent(new CustomEvent(REFRESH_EVENT));
    }
}

/**
 * @param {HTMLElement} apps
 * @returns {HTMLFormElement[]}
 */
function foundRows(apps) {
    return [...apps.querySelectorAll("form[data-setup-found]")].filter(form => form instanceof HTMLFormElement);
}

/**
 * The inputs of a row that hold something typed, or could.
 *
 * @param {HTMLFormElement} form
 * @returns {HTMLInputElement[]}
 */
function rowInputs(form) {
    return [...form.elements].filter(field => field instanceof HTMLInputElement && field.name !== "");
}

/**
 * A row's type and its address as the server drew it, which name the same app in every drawing.
 *
 * @param {HTMLFormElement} form
 * @returns {string}
 */
function rowKey(form) {
    const address = form.elements.namedItem("address");
    return `${form.dataset.type || ""} ${address instanceof HTMLInputElement ? address.defaultValue : ""}`;
}

/**
 * What each row holds now, apart from the rows that connected.
 *
 * @param {HTMLElement} apps
 * @returns {Map<string, RowState>}
 */
function rowStates(apps) {
    /** @type {Map<string, RowState>} */
    const states = new Map();
    for (const form of foundRows(apps).filter(row => !connectedRows.has(row))) {
        const inputs = rowInputs(form);
        const focused = inputs.find(input => input === document.activeElement);
        states.set(rowKey(form), {
            values: new Map(inputs.filter(input => input.value !== input.defaultValue).map(input => [input.name, input.value])),
            status: form.querySelector("[data-setup-found-status]")?.textContent ?? "",
            focus: focused ? {name: focused.name, start: focused.selectionStart, end: focused.selectionEnd} : null,
        });
    }
    return states;
}

/**
 * Gives each row drawn again what it held. Values are set as properties, so the page's markup
 * never carries a typed key.
 *
 * @param {HTMLElement} apps
 * @param {Map<string, RowState>} states
 */
function restoreRows(apps, states) {
    for (const form of foundRows(apps)) {
        const state = states.get(rowKey(form));
        if (!state) {
            continue;
        }
        for (const input of rowInputs(form)) {
            input.value = state.values.get(input.name) ?? input.value;
            if (state.focus?.name === input.name) {
                input.focus();
                input.setSelectionRange(state.focus.start, state.focus.end);
            }
        }
        if (state.status !== "") {
            setStatus(form, state.status);
        }
    }
}

/**
 * @param {HTMLFormElement} form
 * @param {string} text
 */
function setStatus(form, text) {
    const status = form.querySelector("[data-setup-found-status]");
    if (status instanceof HTMLElement) {
        status.textContent = text;
        status.classList.toggle("inline-status--error", text !== "");
    }
}

/**
 * @param {HTMLFormElement} form
 * @param {string} name
 * @returns {string}
 */
function fieldValue(form, name) {
    const field = form.elements.namedItem(name);
    return field instanceof HTMLInputElement ? field.value : "";
}

/**
 * Why a request of a row was refused. A request the browser answered with the sign-in page
 * comes back as a 200 that holds no JSON.
 *
 * @param {import("app/json-request").JsonResult} answer
 * @param {string} fallback
 * @returns {string}
 */
function refusalText(answer, fallback) {
    return answer.status === 200 && answer.data === null
        ? SIGNED_OUT_TEXT
        : extractErrorMessage(answer.data, answer.message || fallback);
}

/**
 * The field Enter was last pressed in, which says the way of the submit it sends, because a
 * browser sends that submit from the form's first Connect whichever field held the focus.
 *
 * @type {HTMLInputElement|null}
 */
let enterField = null;

/**
 * Whether a found row connects with its sign-in rather than its pasted key. A Plex, Jellyfin, or
 * Emby row shows both, so Enter takes the way of the field it was pressed in, a Connect takes
 * its own way, and the sign-in's is the way when neither says. Any other row takes its key.
 *
 * @param {HTMLFormElement} form
 * @param {HTMLElement|null} submitter the button that sent the form, or null
 * @returns {boolean}
 */
function signsIn(form, submitter) {
    const field = enterField?.form === form ? enterField : null;
    enterField = null;
    if (!form.querySelector("[data-setup-sign-in-field]")) {
        return false;
    }
    if (field) {
        return !field.closest("[data-setup-key-field]");
    }
    return submitter?.dataset.setupConnect !== "key";
}

/**
 * Saves one found app's new connection, and says why when it is refused. The save redirects
 * nowhere, so an answer that did is the sign-in page, and nothing was saved.
 *
 * @param {HTMLFormElement} form
 * @param {Record<string, string>} fields
 * @returns {Promise<boolean>}
 */
async function saveFound(form, fields) {
    let saved;
    try {
        saved = await postForm(UPSERT_PATH, fields);
    } catch {
        setStatus(form, NOT_SAVED_TEXT);
        return false;
    }
    if (saved.redirected) {
        setStatus(form, SIGNED_OUT_TEXT);
        return false;
    }
    if (saved.ok) {
        return true;
    }
    let body = null;
    try {
        body = JSON.parse(await saved.text());
    } catch {
        // The answer is not JSON, so the general line stands.
    }
    const text = extractErrorMessage(body, NOT_SAVED_TEXT);
    if (body?.field === "name") {
        // Another connection took the row's name since the rows were drawn. The rows drawn
        // again carry a free one.
        toast.error(text);
        refreshApps();
        return false;
    }
    setStatus(form, text);
    return false;
}

/**
 * Connects one found app: a sign-in first when the row connects with a username and password,
 * then the Connections page's Test, then its save. The sign-in holds a session on the server until the
 * save turns it into a key, so a test or a save that fails, or a page that is left before the
 * save is asked for, releases it at once. The password field is emptied as soon as the sign-in
 * answers.
 *
 * A blank `_prev_id` says the connection is new, as Add Connection says it. Without one the
 * save takes a connection of the same id for the one being edited, and writes over it.
 *
 * @param {HTMLFormElement} form
 * @param {boolean} signIn whether the row connects with its sign-in rather than its key
 * @returns {Promise<void>}
 */
async function connectFound(form, signIn) {
    const target = parseAddress(fieldValue(form, "address"));
    if (!target) {
        setStatus(form, "Enter the address as a host and a port, such as 127.0.0.1:8989.");
        return;
    }
    // A key field is read-only until it is focused, which a browser's own check of a required
    // field passes over, so the row asks for a blank key itself.
    const key = form.elements.namedItem("api_key");
    const needsKey = key instanceof HTMLInputElement && (key.required || form.querySelector("[data-setup-sign-in-field]") !== null);
    if (!signIn && needsKey && fieldValue(form, "api_key").trim() === "") {
        setStatus(form, "Enter the API key.");
        return;
    }
    const type = form.dataset.type || "";
    const name = form.dataset.name || "";
    /** @type {Record<string, string>} */
    const fields = {
        _prev_id: "", type, name, id: connectionIdFromName(name), enabled: "1",
        address: target.address, port: String(target.port), ssl: form.dataset.ssl || "0", base_url: "", web_url: "",
    };
    const buttons = [...form.querySelectorAll('button[type="submit"]')].filter(button => button instanceof HTMLButtonElement);
    for (const button of buttons) {
        button.disabled = true;
    }
    setStatus(form, "");
    let connected = false;
    connectingRows.add(form);
    try {
        const password = form.elements.namedItem("password");
        if (signIn) {
            const answer = await requestJson(PASSWORD_SIGN_IN_PATH, {
                json: {type, address: fields.address, port: fields.port, ssl: fields.ssl, base_url: "", username: fieldValue(form, "username").trim(), password: fieldValue(form, "password")},
            });
            if (password instanceof HTMLInputElement) {
                password.value = "";
            }
            if (!answer.ok || !answer.data?.ok) {
                setStatus(form, refusalText(answer, "The sign-in did not finish."));
                return;
            }
            const servers = Array.isArray(answer.data?.servers) ? answer.data.servers : [];
            fields.api_key_grant = String(servers[0]?.grant || "");
            heldGrants.add(fields.api_key_grant);
        } else {
            // The password of the way not taken is not kept in the row.
            if (password instanceof HTMLInputElement) {
                password.value = "";
            }
            fields.api_key = fieldValue(form, "api_key");
        }

        const test = await requestJson("/settings/connections/test", {form: fields});
        if (!test.ok) {
            setStatus(form, refusalText(test, "The connection test failed."));
            return;
        }

        heldGrants.delete(fields.api_key_grant);
        connected = await saveFound(form, fields);
        if (connected) {
            connectedRows.add(form);
            refreshApps();
        }
    } finally {
        connectingRows.delete(form);
        heldGrants.delete(fields.api_key_grant);
        if (!connected && fields.api_key_grant) {
            cancelGrants([fields.api_key_grant]);
        }
        for (const button of buttons) {
            button.disabled = connected;
        }
        if (redrawWaits) {
            refreshApps();
        }
    }
}

/** What the note of a touched choice says in place of how the connections differ. */
const SETS_EVERY_TEXT = "Saving the step sets every connection to this choice.";

/**
 * The choices for every connection that the person touched, by field name, which a drawing
 * gives back.
 *
 * @type {Map<string, string[]>}
 */
let heldChoices = new Map();

/**
 * @param {ParentNode} root
 * @returns {HTMLFormElement|null}
 */
function everyConnectionForm(root) {
    const form = root.querySelector("form[data-setup-every-connection]");
    return form instanceof HTMLFormElement ? form : null;
}

/**
 * Marks a choice for every connection as touched. A switch whose connections differ posts a
 * blank, which keeps each connection's own, so from now on it posts off when it is off, and
 * its note says what the save does.
 *
 * @param {Element} input
 */
function touchChoice(input) {
    const row = input.closest("[data-setup-every-row]");
    if (!(row instanceof HTMLElement)) {
        return;
    }
    row.dataset.setupTouched = "";
    for (const hidden of row.querySelectorAll('input[type="hidden"]')) {
        if (hidden instanceof HTMLInputElement && hidden.value === "") {
            hidden.value = "0";
        }
    }
    const note = row.querySelector("[data-setup-differs]");
    if (note) {
        note.textContent = SETS_EVERY_TEXT;
    }
}

/**
 * The values of the touched choices, by field name.
 *
 * @param {HTMLFormElement} form
 * @returns {Map<string, string[]>}
 */
function touchedChoices(form) {
    /** @type {Map<string, string[]>} */
    const held = new Map();
    for (const row of form.querySelectorAll("[data-setup-every-row][data-setup-touched]")) {
        for (const input of row.querySelectorAll("input[name]")) {
            if (input instanceof HTMLInputElement && !held.has(input.name)) {
                held.set(input.name, []);
            }
        }
    }
    new FormData(form).forEach((value, name) => {
        held.get(name)?.push(String(value));
    });
    return held;
}

/**
 * Takes the drawn choices as what the settings hold, then gives the touched ones back, so they
 * still count as unsaved changes.
 *
 * @param {HTMLFormElement} form
 * @param {Map<string, string[]>} held
 */
function restoreChoices(form, held) {
    const names = [...new Set([...form.elements].map(field => field instanceof HTMLInputElement ? field.name : "").filter(name => name !== ""))];
    form.dispatchEvent(new CustomEvent(SETUP_FIELDS_DRAWN_EVENT, {bubbles: true, detail: {names}}));
    let touched = null;
    for (const field of form.elements) {
        if (!(field instanceof HTMLInputElement) || !held.has(field.name) || field.type === "hidden") {
            continue;
        }
        field.checked = (held.get(field.name) ?? []).includes(field.value);
        touchChoice(field);
        touched = field;
    }
    touched?.dispatchEvent(new Event("change", {bubbles: true}));
    showScanWarning(form);
}

/**
 * Shows under Scan Requests the warning of the checked choice, which names each media server
 * that would miss changes because it does not watch its folders, as a connection's own dialog
 * warns. No choice checked, or one under which no server misses anything, shows none.
 *
 * @param {HTMLFormElement} form
 */
function showScanWarning(form) {
    const warning = form.querySelector("[data-setup-scan-warning]");
    if (!(warning instanceof HTMLElement)) {
        return;
    }
    /** @type {Record<string, string>} */
    let warnings = {};
    try {
        warnings = JSON.parse(warning.dataset.setupScanWarnings ?? "{}") ?? {};
    } catch {
        warnings = {};
    }
    const checked = form.querySelector('input[name="scan_requests"]:checked');
    const text = checked instanceof HTMLInputElement ? warnings[checked.value] ?? "" : "";
    warning.textContent = text;
    warning.hidden = text === "";
}

/**
 * Opens the dialog's form of a found row's type on the row's address, for a sign-in that runs
 * in the dialog, and answers whether it opened.
 *
 * @param {HTMLFormElement} form
 * @param {number} examplePort the port the address example names
 * @returns {boolean}
 */
function openDialogOnRow(form, examplePort) {
    const target = parseAddress(fieldValue(form, "address"));
    if (!target) {
        setStatus(form, `Enter the address as a host and a port, such as 127.0.0.1:${examplePort}.`);
        return false;
    }
    return openConnectionDialogFor(form.dataset.type || "", {...target, ssl: form.dataset.ssl === "1"});
}

/**
 * Keeps what the rows hold across each drawing. An answer that arrives while a row connects is
 * dropped, and the apps are asked for again once none does.
 *
 * @param {HTMLElement} apps
 */
function keepRowsAcrossDrawings(apps) {
    apps.addEventListener("htmx:beforeSwap", event => {
        const detail = /** @type {CustomEvent} */ (event).detail;
        if (event.target !== apps || !detail?.shouldSwap) {
            return;
        }
        if (rowConnects()) {
            detail.shouldSwap = false;
            redrawWaits = true;
            return;
        }
        heldRows = rowStates(apps);
        const every = everyConnectionForm(apps);
        heldChoices = every ? touchedChoices(every) : new Map();
    });
    // A drawing that failed leaves the connected rows up, so their buttons come back.
    const onFailed = () => {
        for (const form of foundRows(apps).filter(row => connectedRows.has(row))) {
            for (const button of form.querySelectorAll('button[type="submit"]')) {
                if (button instanceof HTMLButtonElement) {
                    button.disabled = false;
                }
            }
        }
    };
    for (const name of ["htmx:responseError", "htmx:sendError", "htmx:timeout"]) {
        apps.addEventListener(name, onFailed);
    }
    apps.addEventListener("htmx:afterSwap", event => {
        if (event.target === apps) {
            restoreRows(apps, heldRows);
            heldRows = new Map();
            const every = everyConnectionForm(apps);
            if (every) {
                restoreChoices(every, heldChoices);
            }
            heldChoices = new Map();
        }
    });
}

/**
 * Draws one metadata provider's row again from the server, after the dialog saved a connection of
 * its type. The rest of the step keeps what it holds.
 *
 * @param {string} type
 * @returns {Promise<void>}
 */
async function redrawProvider(type) {
    const id = `setup-provider-${type}`;
    const row = document.getElementById(id);
    if (!row || !window.htmx) {
        return;
    }
    try {
        await Promise.resolve(window.htmx.ajax("GET", window.location.pathname + window.location.search, {target: row, select: `#${id}`, swap: "outerHTML"}));
    } catch {
        // The row stays as it was, which the check below reports.
    }
    const drawn = document.getElementById(id);
    if (!drawn) {
        // The answer was another page, such as the sign-in page.
        window.location.reload();
        return;
    }
    if (drawn === row) {
        toast.error("The connection was saved. Reload the page to show it.");
        return;
    }
    drawn.closest("form[data-setup-form]")?.dispatchEvent(new CustomEvent(SETUP_FIELDS_DRAWN_EVENT, {bubbles: true, detail: {names: [`provider[${type}]`]}}));
    // The dialog gave the focus back to the row's Add button, which the drawing replaced.
    if (document.activeElement === document.body) {
        const control = drawn.querySelector("input:not([type=hidden]), button");
        if (control instanceof HTMLElement) {
            control.focus();
        }
    }
}

/**
 * Starts the step: the dialog's wiring, the found rows' submit, and a refresh after the dialog
 * saves, of the apps or of the metadata provider's row.
 *
 * @returns {void}
 */
export function initSetupConnections() {
    const step = document.querySelector("[data-setup-connections]");
    if (!(step instanceof HTMLElement)) {
        return;
    }
    initConnectionDialog();
    installFillGuard();
    window.addEventListener("pagehide", () => {
        if (heldGrants.size > 0) {
            cancelGrants([...heldGrants]);
            heldGrants.clear();
        }
    });
    const providers = (step.dataset.providerTypes || "").split(" ").filter(type => type !== "");

    step.addEventListener("keydown", event => {
        const field = event.target;
        if (event.key === "Enter" && field instanceof HTMLInputElement && field.form?.matches("[data-setup-found]")) {
            enterField = field;
        }
    });
    step.addEventListener("submit", event => {
        const form = event.target;
        if (form instanceof HTMLFormElement && form.matches("[data-setup-found]")) {
            event.preventDefault();
            const submitter = /** @type {SubmitEvent} */ (event).submitter;
            const signIn = signsIn(form, submitter instanceof HTMLElement ? submitter : null);
            // A Plex row signs in on Plex's page, so Enter in its address does what its button does.
            if (form.dataset.connectWith === "account" && signIn) {
                if (openDialogOnRow(form, 32400)) {
                    startSignInFor(form.dataset.serverId || "");
                }
                return;
            }
            void connectFound(form, signIn);
        }
    });

    const apps = document.getElementById("setup-apps");
    if (apps) {
        keepRowsAcrossDrawings(apps);
        apps.addEventListener("change", event => {
            const input = event.target;
            const form = input instanceof HTMLInputElement ? input.closest("form[data-setup-every-connection]") : null;
            if (input instanceof HTMLInputElement && form instanceof HTMLFormElement) {
                touchChoice(input);
                showScanWarning(form);
            }
        });
    }

    const dialogForm = document.getElementById("connection-form");
    let savedType = "";
    dialogForm?.addEventListener("htmx:beforeRequest", event => {
        const detail = /** @type {CustomEvent} */ (event).detail;
        if (detail?.requestConfig?.path === UPSERT_PATH && dialogForm instanceof HTMLFormElement) {
            savedType = String(new FormData(dialogForm).get("type") || "");
        }
    });
    dialogForm?.addEventListener("htmx:afterRequest", event => {
        const detail = /** @type {CustomEvent} */ (event).detail;
        if (detail?.requestConfig?.path !== UPSERT_PATH || !detail?.successful) {
            return;
        }
        if (providers.includes(savedType)) {
            void redrawProvider(savedType);
            return;
        }
        refreshApps();
    });
}

/**
 * Shows or hides the lines of the apps that are not connected, in every card of the comparison
 * of the apps' settings, and names on the button what the next press does.
 *
 * @param {HTMLElement} button
 * @returns {void}
 */
export function toggleOtherApps(button) {
    const show = button.getAttribute("aria-expanded") !== "true";
    for (const line of button.closest(".setup-match")?.querySelectorAll("[data-setup-match-other]") ?? []) {
        if (line instanceof HTMLElement) {
            line.hidden = !show;
        }
    }
    button.setAttribute("aria-expanded", show ? "true" : "false");
    button.textContent = (show ? button.dataset.labelFewer : button.dataset.labelMore) || "";
}

registerActions({
    "setup.match-other-apps": toggleOtherApps,
    // A type opens that service's form, and none opens the kind picker.
    "setup.add-connection": (element) => {
        const type = element.dataset.type || "";
        if (type === "" || !openConnectionDialogFor(type, null)) {
            openConnectionDialog(null);
        }
    },
    "setup.edit-connection": (element) => {
        openConnectionDialog(element);
    },
    // A found Plex opens the dialog's Plex form on its address and starts the sign-in at once,
    // inside this click, so the browser lets Plex's page open in a new tab.
    "setup.account-sign-in": (element) => {
        const form = element.closest("form[data-setup-found]");
        if (form instanceof HTMLFormElement && openDialogOnRow(form, 32400)) {
            startSignInFor(form.dataset.serverId || "");
        }
    },
    // A found Jellyfin opens the dialog's Jellyfin form on its address and starts Quick Connect,
    // whose code the dialog shows.
    "setup.quick-connect": (element) => {
        const form = element.closest("form[data-setup-found]");
        if (form instanceof HTMLFormElement && openDialogOnRow(form, 8096)) {
            startSignInFor("");
        }
    },
});
