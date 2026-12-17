/**
 * The Connections settings page: its connection editor, its action menus and the path
 * mapping editor a connection owns.
 *
 * A new connection starts on the kind picker, which hands the chosen service to the form.
 * HTMX handles adding and editing through the modal form's hx-post. Deleting runs from here
 * in `deleteConnection`, because it lives in the card's action menu rather than in the edit
 * dialog and has no form to carry hx-* attributes. Either way the server answers with the
 * rerendered #connection-list partial, and `armConnectionList` puts it back into service.
 *
 * An address with `edit_connection` opens the dialog on that connection, which a dialog that
 * asks for one of its boxes links to.
 */

import {guardField, installFillGuard} from "app/fill-guard";
import {requestJson} from "app/json-request";
import {setCalloutText} from "app/callout";
import {extractErrorMessage, isolate, pathHtml, setParts} from "app/core";
import {countNoun, countText, formatCount} from "app/count-formatter";
import {joinedList} from "app/list-words";
import {closeModal, openModal, setModalMessageEl as setModalMessage, settleModalFormRequest, showFolderState, wireModalBackdropClose} from "app/settings-editor-core";
import {createComboBox, getCombobox} from "app/combobox";
import {iconClasses, iconHtml} from "app/icons";
import {confirmAsk} from "app/confirm";
import {taskKey} from "app/dom";
import {parsePayload} from "app/json-payload";
import {gateCommit, gateFormCommit, refreshCommit} from "app/dialog-commit";
import {csrfHeaders, postForm} from "app/csrf";
import {queuedReadMessage, showQueuedRead, showQueuedReadsOf} from "app/queued-read";
import {toast} from "app/toast";
import {registerActions} from "app/actions";
import {forDisplay} from "app/client-paths";
import {createKindPicker} from "app/kind-picker";
import {applyAutofillType, currentGrant, discardSignIn, initConnectionAutofill, resetAutofill, setKeyFromSignIn, showFinder} from "app/connection-autofill";

const elements = {
    connectionModal: /** @type {HTMLElement} */ (document.getElementById("connection-modal")),
    pathMappingModal: /** @type {HTMLElement} */ (document.getElementById("connection-path-mapping-modal")),
};

/**
 * What the page says about each connection type, from the `connection-dialog-data` block that
 * `partials/settings/connections/dialog-data.php` writes from ConnectionTypeCatalog, so PHP and
 * JS never disagree about a port or a type. It is read on each call, because the block sits
 * after the dialog and this module initializes before the browser has parsed it.
 *
 * @returns {*}
 */
function dialogData() {
    const block = document.getElementById("connection-dialog-data");
    try {
        return block ? JSON.parse(block.textContent || "{}") : {};
    } catch {
        return {};
    }
}

/** The connection id a link opens the dialog on, `ConnectionsController::OPEN_PARAMETER`. */
const EDIT_CONNECTION_PARAM = "edit_connection";

let editingConnection = false;

/** @type {import('app/kind-picker').KindPicker|null} */
let kindPicker = null;

/** Whether the kind picker shows a kind's services rather than the kinds. */
let pickerOnServices = false;

/** The plug badge the header shows while a kind or a service is being chosen. */
let connectionModalIconHtml = "";

/**
 * The name the dialog wrote into Display Name for the chosen service. A second choice
 * replaces it, and never a name the user typed.
 */
let prefilledConnectionName = "";

/** Invalidates an API key response after the dialog changes or closes. */
let connectionApiKeyRevealTicket = 0;

/**
 * Returns the map from a connection type to the port that type usually listens on.
 *
 * The page hands it over from ConnectionTypeCatalog, so PHP and JS cannot disagree about a
 * port.
 *
 * It is read on each call rather than latched at init, because the page writes the global
 * from a `<script>` at the end of `<body>` and this module initializes before that runs. A
 * captured copy stays empty for good, and the only symptom is a port box that never fills
 * in.
 *
 * @returns {Record<string, number>}
 */
function defaultPortsByType() {
    return dialogData().defaultPorts || {};
}

/**
 * The types with a fixed internet base URL, from ConnectionTypeCatalog, each with its label and
 * whether this build carries no key for it.
 *
 * @returns {Record<string, {label: string, needs_own_key: boolean}>}
 */
function fixedUrlTypes() {
    return dialogData().fixedUrlTypes || {};
}

/** The key field's placeholder for a type this build carries a key for. */
const BUILD_KEY_PLACEHOLDER = "Optional, uses this build's key when blank";

/** The dots a key field's placeholder starts with when it holds a key it does not show. */
const SECRET_DOTS = "••••••••";

/** @returns {Record<string, string>} The example address of each type that shows Base URL Path. */
function basePathExamples() {
    return /** @type {Record<string, string>} */ (dialogData().basePathExamples || {});
}

/**
 * Hides and disables the address fields for a type with a fixed base URL, and Base URL Path for
 * a type that never sits under a path, and shows whether the key is optional: the Optional
 * badge, the placeholder and the help line for a type this build carries a key for, and the
 * line asking for a key for one it does not. A disabled field posts nothing and is never
 * required.
 *
 * @param {string} type
 */
function applyAddressVisibility(type) {
    const fixed = fixedUrlTypes()[type];
    const example = basePathExamples()[type] || "";
    document.querySelectorAll("[data-network-field]").forEach(function (field) {
        const hide = Boolean(fixed) || (/** @type {HTMLElement} */ (field).hasAttribute("data-base-path-field") && example === "");
        /** @type {HTMLElement} */ (field).hidden = hide;
        field.querySelectorAll("input").forEach(function (input) {input.disabled = hide;});
    });
    document.querySelectorAll("[data-connection-base-path-example]").forEach(function (element) {
        element.textContent = example;
    });
    document.querySelectorAll("[data-api-key-help]").forEach(function (help) {
        const element = /** @type {HTMLElement} */ (help);
        element.hidden = !fixed || element.dataset.apiKeyHelp !== (fixed.needs_own_key ? "own-key" : "build-key");
    });
    refreshKeyPlaceholder();
}

/** @returns {Record<string, string>} The catalog's choices for new connections. */
function scanRequestDefaults() {
    return /** @type {Record<string, string>} */ (dialogData().scanRequestDefaults || {});
}

/**
 * The port this dialog filled in by itself, as a string.
 *
 * Only a value this code wrote is replaced when the type changes, because a number that was
 * typed belongs to whoever typed it. It is cleared as soon as the field is edited.
 */
let portFilledByUs = "";

/**
 * Whether Save has already reported a failed connection test for what the form holds.
 *
 * The first save runs the test and stops on a failure, and a second click on an unchanged
 * form saves anyway, because a service that is down now is still a connection worth writing.
 */
let testFailureAcknowledgedFor = null;

/**
 * Whether a save of the dialog is under way, from the click until the server answers it. A
 * second click in between sends nothing, because a sign-in's grant serves one save only, and
 * plex.tv refuses a second save once the first used it.
 */
let saveUnderWay = false;

/**
 * Marks a save as under way, or as answered, and disables Save for as long as it is under way.
 *
 * Save carries `aria-busy` while the save is under way, because the dialog's commit gate
 * reads the dialog again after every click and leaves a busy button alone. When the save
 * answers, the gate decides again, so an edit that changes nothing keeps Save disabled.
 *
 * @param {boolean} underWay
 */
function setSaveUnderWay(underWay) {
    saveUnderWay = underWay;
    const saveButton = /** @type {HTMLButtonElement|null} */ (document.getElementById("save-connection-btn"));
    if (!saveButton) {
        return;
    }
    if (underWay) {
        saveButton.setAttribute("aria-busy", "true");
        saveButton.disabled = true;
        return;
    }
    saveButton.removeAttribute("aria-busy");
    saveButton.disabled = false;
    const dialog = saveButton.closest(".modal-content");
    if (dialog instanceof HTMLElement) {
        refreshCommit(dialog);
    }
}

/** The config key of a connection this dialog has just created, or "" for none. */
let justCreatedConnectionKey = "";

/**
 * The media server a save just created, which the dialog's Library paths step is then for.
 *
 * The upsert names it in its `HX-Trigger` header, which htmx fires before the form's
 * `htmx:afterRequest`, so it is in place when the dialog settles the save. Only a new media
 * server is named, so an edit and every other role close the dialog as before.
 */
let pendingLibraryPathsKey = "";

/** The connection a save just wrote, whose row may say its address answers as another server. */
let savedConnectionKey = "";

/** The statuses a run of Clear Connection Data ends in. */
const CLEAR_ENDED = new Set(["completed", "completed_with_errors", "failed", "canceled"]);

/** The media server the Library paths step shows, or "" while the dialog shows its form. */
let libraryPathsStepKey = "";

/** Invalidates a Library paths answer once the step closes or asks again. */
let libraryPathsTicket = 0;

/** The name of the connection the path mappings dialog is open for, for its notes. */
let pathMappingConnectionName = "";

/** Settles once the open path mappings dialog has drawn its stored rules. */
let pathMappingReady = Promise.resolve();

/** @type {Map<string, {key: string, name: string, type: string, mappings: Array<{remote: string, local: string}>, suggestions: Array<{remote: string, local: string}>}>} */
const pathMappingsByConnection = new Map();
/**
 * The local paths offered in the left-hand field, which are every configured library path
 * and each of its ancestors, from /settings/connections/path-mappings/folders.
 *
 * They are refreshed each time the service's folders are fetched, which Detect Mappings and
 * the check after a new connection do.
 * @type {string[]}
 */
let pathMappingLocalPaths = [];

/**
 * The local lists of the rows on screen, which a new answer from the server fills again. A row
 * taken out of the dialog leaves the set the next time it is filled.
 * @type {Set<import("app/combobox").ComboboxApi>}
 */
const localCombos = new Set();

/**
 * The reported folders held back from the rows, because nothing here looks like them.
 *
 * They are offered behind one line rather than dropped, because the match is a guess.
 * @type {string[]}
 */
let pathMappingDeferredRemotes = [];

/**
 * The reported folders this app already reaches under the same name.
 *
 * An app and a service that agree about a path need no rule between them, because
 * `PathMapper` changes nothing with no rules at all. They are counted, so the dialog can say
 * why it is empty.
 * @type {string[]}
 */
let pathMappingIdenticalRemotes = [];

/** @type {Promise<void>|null} */
let pathMappingsRequest = null;

/**
 * Which opening of the mapping dialog is the live one.
 *
 * Opening it starts two requests that outlive the click: the stored rules, then a round trip
 * to the service. Neither is certain to land while the dialog it was asked for is open,
 * because a service that is off makes the second one seconds long, which is time enough to
 * close the dialog and open another connection's. The reply would then be rendered into a
 * dialog describing a different connection, and saving would write one connection's rules
 * into another's config. Each continuation compares its own number against this one and does
 * nothing once it has moved on.
 */
let pathMappingModalGeneration = 0;

/**
 * The question the Delete Connection confirmation asks. The name keeps its own direction, so a
 * right-to-left name or one that ends in digits reads whole between its quotation marks.
 *
 * @param {string} name the connection's name, or "" when it has none
 * @returns {string}
 */
export function deleteConnectionMessage(name) {
    return name !== "" ? `Delete the connection "${isolate(name)}"?` : "Delete this connection?";
}

/**
 * Converts a display name into the stable, readable id config.json uses.
 *
 * @param {*} value
 * @returns {string}
 */
export function connectionIdFromName(value) {
    return String(value || "")
        .trim()
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, "_")
        .replace(/^_+|_+$/g, "");
}

/**
 * Whether the connection being edited has a key on the server. The field itself is empty
 * either way, so this is the only thing that knows.
 */
let editingConnectionHasStoredKey = false;

/**
 * The Details to Keep the edited connection is stored with, or "" for a new connection. A save
 * that turns it from Detailed to Standard deletes the details the connection kept, so it asks
 * first. See {@link confirmDetailsDeletion}.
 */
let storedDetailsKept = "";

/**
 * The address the stored key belongs to, as {@see connectionTarget} spells it.
 *
 * The server releases a stored key only to a request still pointed at this address, so the
 * hint has to know it to say when the key must be typed again.
 */
let editingConnectionStoredTarget = "";

/**
 * The service address the form's fields point at, in the spelling
 * `ConnectionsController::connectionTarget()` compares. Both sides must agree, so a change to
 * one is a change to the other.
 *
 * @param {{address: string, port: string, ssl: boolean, base_url: string}} fields
 * @returns {string}
 */
function connectionTarget(fields) {
    return [
        String(fields.address || "").trim().toLowerCase(),
        String(parseInt(String(fields.port), 10) || 0),
        fields.ssl ? "1" : "0",
        "/" + String(fields.base_url || "").trim().replace(/^\/+|\/+$/g, ""),
    ].join("\0");
}

/**
 * Says in the empty key field whether a key is there without showing it: the signed-in key
 * names the sign-in it came from, a stored key reads as saved, and a type this build carries a
 * key for reads as optional. A key the field cannot keep, after Remove or a new address, leaves
 * it empty.
 */
function refreshKeyPlaceholder() {
    const key = /** @type {HTMLInputElement|null} */ (document.getElementById("connection-api-key"));
    const cleared = /** @type {HTMLInputElement|null} */ (document.getElementById("connection-api-key-cleared"));
    if (!key) {
        return;
    }
    const type = connectionTypeInput().value;
    const fixed = fixedUrlTypes()[type];
    const keeps = editingConnectionHasStoredKey && cleared?.value !== "1"
        && connectionTarget(connectionFormData()) === editingConnectionStoredTarget;
    if (currentGrant() !== "") {
        key.placeholder = SECRET_DOTS + "  From " + serviceLabel(type) + " sign-in";
    } else if (keeps) {
        key.placeholder = SECRET_DOTS + "  Saved";
    } else {
        key.placeholder = fixed && !fixed.needs_own_key ? BUILD_KEY_PLACEHOLDER : "";
    }
}

/**
 * Restate what saving will do to the stored key.
 *
 * Four states. Something typed replaces the stored key. Blank keeps it. Blank after Remove
 * drops it. Blank while the address has been changed cannot keep it, because the server
 * releases a stored key only to the address it was stored for. A connection with no stored
 * key gets no line at all, because there is nothing to keep.
 */
function refreshStoredKeyHint() {
    refreshKeyPlaceholder();
    const hint = document.getElementById("connection-api-key-hint");
    const text = document.getElementById("connection-api-key-hint-text");
    const clearButton = document.getElementById("connection-api-key-clear");
    const input = /** @type {HTMLInputElement|null} */ (document.getElementById("connection-api-key"));
    const cleared = /** @type {HTMLInputElement|null} */ (document.getElementById("connection-api-key-cleared"));
    if (!hint || !text || !clearButton || !input || !cleared) {
        return;
    }

    hint.hidden = !editingConnectionHasStoredKey;
    if (!editingConnectionHasStoredKey) {
        return;
    }

    if (input.value !== "") {
        text.textContent = "The key you type replaces the saved one.";
        clearButton.hidden = true;
        return;
    }
    if (currentGrant() !== "") {
        text.textContent = "The signed-in key replaces the saved one.";
        clearButton.hidden = true;
        return;
    }
    if (cleared.value === "1") {
        text.textContent = "The saved key is removed when you save.";
        clearButton.hidden = true;
        return;
    }
    if (connectionTarget(connectionFormData()) !== editingConnectionStoredTarget) {
        text.textContent = "This now points at a different address, so enter the key for it.";
        clearButton.hidden = true;
        return;
    }
    text.textContent = "A key is saved. Leave this blank to keep it.";
    clearButton.hidden = false;
}

function hideApiKey() {
    const input = /** @type {HTMLInputElement} */ (document.getElementById("connection-api-key"));
    const button = /** @type {HTMLButtonElement} */ (document.getElementById("connection-api-key-reveal"));
    if (!input || !button) {
        return;
    }
    input.type = "password";
    button.setAttribute("aria-pressed", "false");
    button.dataset.tooltip = "Show API key";
    button.setAttribute("aria-label", "Show API key");
    const icon = button.querySelector("i");
    if (icon) {
        icon.className = iconClasses("reveal-hidden");
    }
}

/**
 * Reveal the typed key immediately, or fetch the one stored for an existing connection.
 *
 * @param {HTMLButtonElement} button
 */
async function toggleApiKeyVisibility(button) {
    const input = /** @type {HTMLInputElement} */ (document.getElementById("connection-api-key"));
    if (input.type !== "password") {
        connectionApiKeyRevealTicket++;
        hideApiKey();
        return;
    }

    if (input.value === "" && (editingConnectionHasStoredKey || currentGrant() !== "")) {
        const id = /** @type {HTMLInputElement} */ (document.getElementById("connection-edit-index")).value;
        const ticket = ++connectionApiKeyRevealTicket;
        button.disabled = true;
        setModalMessage(document.getElementById("connection-modal-message"), "", "");
        // A key a sign-in granted is revealed by its grant, for the address the form shows.
        const request = currentGrant() !== "" ? connectionFormData() : {id: id};
        const response = await requestJson("/settings/connections/reveal-key", {json: request});
        try {
            const data = response.data;
            if (ticket !== connectionApiKeyRevealTicket || elements.connectionModal.hidden) {
                return;
            }
            if (!response.ok || !data?.ok) {
                setModalMessage(document.getElementById("connection-modal-message"), extractErrorMessage(data, "The API key could not be loaded."), "error");
                return;
            }
            input.value = String(data.api_key || "");
        } catch {
            if (ticket === connectionApiKeyRevealTicket) {
                setModalMessage(document.getElementById("connection-modal-message"), "Network error loading the API key.", "error");
            }
            return;
        } finally {
            if (ticket === connectionApiKeyRevealTicket) {
                button.disabled = false;
            }
        }
    }

    input.type = "text";
    button.setAttribute("aria-pressed", "true");
    button.dataset.tooltip = "Hide API key";
    button.setAttribute("aria-label", "Hide API key");
    const icon = button.querySelector("i");
    if (icon) {
        icon.className = iconClasses("hide-hidden");
    }
}

/**
 * Fills an empty port with the chosen type's default, preserving a typed value.
 * @param {string} type
 */
function applyTypeDefaults(type) {
    const port = /** @type {HTMLInputElement|null} */ (document.getElementById("connection-port"));
    if (!port) {
        return;
    }

    const suggested = defaultPortsByType()[type];

    if (!suggested) {
        return;
    }
    // Empty, or still holding the previous type's suggestion, and never a typed value.
    if (port.value === "" || port.value === portFilledByUs) {
        port.value = String(suggested);
        portFilledByUs = port.value;
    }
}

/**
 * Hides the API key row for a type whose service has no keys. A disabled field posts
 * nothing, so neither the save nor the test sends a key.
 * @param {string} type
 */
function applyApiKeyVisibility(type) {
    const keyless = /** @type {string[]} */ (dialogData().keylessTypes || []).includes(type);
    const row = document.getElementById("connection-api-key-row");
    if (row) {row.hidden = keyless;}
    const field = /** @type {HTMLInputElement|null} */ (document.getElementById("connection-api-key"));
    if (field) {field.disabled = keyless;}
}

/**
 * The folder watching warnings by Scan Requests choice and then by status. They name the media
 * managers that are connected, so they sit beside the list of connections, which every save draws
 * again, rather than in the dialog's own data.
 *
 * @returns {Record<string, Record<string, string>>}
 */
function folderWatchWarnings() {
    const blocks = document.querySelectorAll("script[data-connection-scan-example]");
    const block = blocks[blocks.length - 1];
    try {
        return block ? (JSON.parse(block.textContent || "{}").warnings || {}) : {};
    } catch {
        return {};
    }
}

/** Shows a warning when the connection leaves unmonitored folders without scan requests. */
function refreshFolderWatchWarning() {
    const select = document.getElementById("connection-scan-requests");
    const warning = document.getElementById("connection-folder-watch-warning");
    if (!select || !warning) {return;}
    const warnings = folderWatchWarnings();
    const field = /** @type {HTMLInputElement|null} */ (select.querySelector('input[name="scan_requests"]'));
    const choice = getCombobox("connection-scan-requests")?.getValue() || "off";
    const text = field && !field.disabled
        ? (warnings[choice] || {})[select.dataset.watchesFolders || "unknown"] || "" : "";
    warning.textContent = text;
    warning.hidden = !text;
}

/**
 * @param {string} type
 * @returns {boolean} whether the type is a media server's
 */
function isMediaServerType(type) {
    return /** @type {string[]} */ (dialogData().mediaServerTypes || []).includes(type);
}

/**
 * Offers scan requests for supported connections, with the help of the type's role.
 * @param {string} type
 * @param {boolean} [applyDefault] uses the type's initial choice for a new connection.
 */
function applyScanRequestsVisibility(type, applyDefault) {
    const defaults = scanRequestDefaults();
    const supported = Object.prototype.hasOwnProperty.call(defaults, type);
    const isMediaServer = isMediaServerType(type);
    const scanRequests = document.getElementById("connection-scan-requests");
    const scanRow = document.getElementById("connection-scan-requests-row");
    if (scanRow) {scanRow.hidden = !supported;}
    if (scanRequests) {
        getCombobox("connection-scan-requests")?.setDisabled(!supported);
        const scanField = /** @type {HTMLInputElement|null} */ (scanRequests.querySelector('input[name="scan_requests"]'));
        if (scanField) {scanField.disabled = !supported;}
        if (applyDefault || !supported) {getCombobox("connection-scan-requests")?.setValue(defaults[type] || "off", true);}
        if (!isMediaServer) {scanRequests.dataset.watchesFolders = "unknown";}
    }
    // Both help texts are rendered by the dialog, so the wording keeps one owner in PHP.
    document.querySelectorAll("[data-scan-requests-help]").forEach(help => {
        /** @type {HTMLElement} */ (help).hidden = /** @type {HTMLElement} */ (help).dataset.scanRequestsHelp !== (isMediaServer ? "media_server" : "media_manager");
    });
    refreshFolderWatchWarning();
}

/**
 * Offers Details to Keep for the types its row names, set to the connection's choice. Any other
 * type leaves the field disabled, so the form posts nothing for it.
 * @param {string} type
 * @param {string} [choice] the connection's stored choice, or nothing for the default
 */
function applyDetailsKept(type, choice) {
    const row = document.getElementById("connection-details-kept-row");
    if (!row) {return;}
    const supported = (row.dataset.detailsTypes || "").split(" ").includes(type);
    row.hidden = !supported;
    // Each provider keeps different lists, so the row shows the description of the chosen one.
    row.querySelectorAll("[data-details-help]").forEach(help => {
        /** @type {HTMLElement} */ (help).hidden = /** @type {HTMLElement} */ (help).dataset.detailsHelp !== type;
    });
    const combo = getCombobox("connection-details-kept");
    combo?.setDisabled(!supported);
    const field = /** @type {HTMLInputElement|null} */ (row.querySelector('input[name="details_kept"]'));
    if (field) {field.disabled = !supported;}
    combo?.setValue(choice || "standard", true);
}

/**
 * Offers Allow Setting Folder Times for the types its row names, set to the connection's choice,
 * which is on unless it was turned off. Any other type leaves the field disabled, so the form posts
 * nothing for it.
 * @param {string} type
 * @param {string} [stored] the connection's stored choice, "0" or "1", or nothing for on
 */
function applyFolderTimes(type, stored) {
    const row = document.getElementById("connection-folder-times-row");
    if (!row) {return;}
    const supported = (row.dataset.folderTimesTypes || "").split(" ").includes(type);
    row.hidden = !supported;
    row.querySelectorAll('input[name="folder_times"]').forEach(input => {
        /** @type {HTMLInputElement} */ (input).disabled = !supported;
    });
    const toggle = /** @type {HTMLInputElement|null} */ (document.getElementById("connection-folder-times"));
    if (toggle) {toggle.checked = stored !== "0";}
}

/**
 * A row's stored follows, which `data-conn-follows` carries as a JSON object.
 * @param {string|undefined} json
 * @returns {Record<string, string>}
 */
function parseFollows(json) {
    try {
        const parsed = JSON.parse(json || "{}");
        return parsed !== null && typeof parsed === "object" ? parsed : {};
    } catch {
        return {};
    }
}

/** The value a follows choice posts for a kind the connection follows no connection of, `Connection::FOLLOWS_NONE`. */
const FOLLOWS_NONE = "-";

/**
 * The connections on the page of the given types, from the rows the dialog opens from, so a
 * connection added a moment ago is offered too.
 * @param {string[]} types
 * @returns {{value: string, label: string}[]}
 */
function connectionsOfTypes(types) {
    /** @type {Map<string, string>} */
    const found = new Map();
    document.querySelectorAll("[data-conn-id][data-conn-type]:not([data-missing-name])").forEach(element => {
        const ds = /** @type {HTMLElement} */ (element).dataset;
        if (types.includes(ds.connType || "") && ds.connId) {found.set(ds.connId, ds.connName || ds.connId);}
    });
    return [...found].map(([value, label]) => ({value, label}));
}

/**
 * Offers a row for each kind of media manager the type follows, with its connections, set to the
 * connection's choice. A kind the connection leaves to the service's settings shows As Set in, and
 * every other row is hidden and disabled, so the form posts nothing for it.
 * @param {string} type
 * @param {Record<string, string>} follows the connection's choices by kind, a blank for none
 */
function applyFollows(type, follows) {
    const kinds = /** @type {Record<string, {kind: string, types: string[], label: string}[]>} */ (dialogData().follows || {})[type] || [];
    const label = kindPicker?.choiceFor(type)?.label || type;
    document.querySelectorAll("[data-follows-kind]").forEach(element => {
        const row = /** @type {HTMLElement} */ (element);
        const spec = kinds.find(entry => entry.kind === row.dataset.followsKind);
        row.hidden = spec === undefined;
        const combo = getCombobox("connection-follows-" + (row.dataset.followsKind || ""));
        if (!combo) {return;}
        const options = spec === undefined ? [] : [
            {value: "", label: "As Set in " + label},
            ...connectionsOfTypes(spec.types),
            {value: FOLLOWS_NONE, label: "None"},
        ];
        const stored = spec !== undefined && Object.prototype.hasOwnProperty.call(follows, spec.kind) ? follows[spec.kind] : null;
        const value = stored === null ? "" : (stored === "" ? FOLLOWS_NONE : stored);
        combo.setOptions(options, options.some(option => option.value === value) ? value : "");
        combo.setDisabled(spec === undefined);
        const field = /** @type {HTMLInputElement|null} */ (row.querySelector('input[name^="follows_"]'));
        if (field) {field.disabled = spec === undefined;}
    });
}

/**
 * Fills each follows choice still left to the service's settings with the connection those
 * settings name, from a passing test. A choice the person made stays.
 * @param {Record<string, string>|undefined} followed the connection keys by kind
 */
function fillFollowsFromTest(followed) {
    if (!followed) {return;}
    Object.entries(followed).forEach(([kind, key]) => {
        const combo = getCombobox("connection-follows-" + kind);
        const row = /** @type {HTMLElement|null} */ (document.querySelector('[data-follows-kind="' + CSS.escape(kind) + '"]'));
        if (!combo || !row || row.hidden || combo.getValue() !== "") {return;}
        if (combo.getOptions().some(option => option.value === key)) {combo.setValue(key);}
    });
}

/**
 * Offers what the app may change in a service of this type, checked as the connection has it. A box
 * the type does not offer is disabled, so the form posts nothing for it.
 * @param {string} type
 * @param {string} allowed the changes the connection permits, divided by spaces
 */
function applyChanges(type, allowed) {
    const offered = /** @type {Record<string, string[]>} */ (dialogData().changes || {})[type] || [];
    const permitted = allowed.split(" ");
    const row = document.getElementById("connection-changes-row");
    if (row) {row.hidden = offered.length === 0;}
    document.querySelectorAll("[data-connection-change]").forEach(element => {
        const label = /** @type {HTMLElement} */ (element);
        const change = label.dataset.connectionChange || "";
        label.hidden = !offered.includes(change);
        label.querySelectorAll("input").forEach(input => {
            input.disabled = !offered.includes(change);
            if (input.type === "checkbox") {input.checked = permitted.includes(change);}
        });
    });
}

/**
 * @param {HTMLElement|null} cardEl the .connection-row-name element, or null for a new
 *   connection
 */
function openConnectionModal(cardEl) {
    const isEdit = cardEl !== null;
    const ds = cardEl ? cardEl.dataset : {};

    editingConnection = isEdit;
    connectionApiKeyRevealTicket++;
    resetAutofill();
    testFailureAcknowledgedFor = null;
    justCreatedConnectionKey = "";
    portFilledByUs = "";

    /** @type {HTMLInputElement} */ (document.getElementById("connection-edit-index")).value = isEdit ? (ds.connId || "") : "";
    /** @type {HTMLInputElement} */ (document.getElementById("connection-id")).value = ds.connId || "";
    /** @type {HTMLInputElement} */ (document.getElementById("connection-missing-key")).value = "";
    /** @type {HTMLInputElement} */ (document.getElementById("connection-name")).value = ds.connName || "";

    // Blank for a new connection until the kind picker hands over a service, since the
    // type decides the port and the key row beside it.
    const type = ds.connType || "";
    connectionTypeInput().value = type;
    prefilledConnectionName = "";
    clearConnectionNameRefusal();

    /** @type {HTMLInputElement} */ (document.getElementById("connection-address")).value = ds.connAddress || "";
    /** @type {HTMLInputElement} */ (document.getElementById("connection-port")).value = ds.connPort || "";
    /** @type {HTMLInputElement} */ (document.getElementById("connection-base-url")).value = ds.connBaseUrl || "";
    /** @type {HTMLInputElement} */ (document.getElementById("connection-web-url")).value = ds.connWebUrl || "";
    // The field opens blank on an edit too. The card carries only whether a key exists, so
    // there is nothing to prefill, and blank on save means the server keeps what it has. It
    // opens read-only, so a password manager fills nothing into it before a person focuses it.
    guardField(/** @type {HTMLInputElement|null} */ (document.getElementById("connection-api-key")));
    editingConnectionHasStoredKey = isEdit && ds.connHasApiKey === "1";
    setKeyFromSignIn(isEdit && ds.connKeyFromSignIn === "1");
    editingConnectionStoredTarget = connectionTarget({
        address: ds.connAddress || "",
        port: ds.connPort || "",
        ssl: ds.connSsl === "1",
        base_url: ds.connBaseUrl || "",
    });
    /** @type {HTMLInputElement} */ (document.getElementById("connection-api-key-cleared")).value = "0";
    hideApiKey();
    /** @type {HTMLInputElement} */ (document.getElementById("connection-ssl")).checked = ds.connSsl === "1";
    /** @type {HTMLInputElement} */ (document.getElementById("connection-enabled")).checked = ds.connEnabled !== "0";
    const scanRequests = document.getElementById("connection-scan-requests");
    if (scanRequests) {
        getCombobox("connection-scan-requests")?.setValue(ds.connScanRequests || scanRequestDefaults()[type] || "off", true);
        scanRequests.dataset.watchesFolders = ds.connWatchesFolders || "unknown";
    }
    applyTypeDefaults(type);
    applyApiKeyVisibility(type);
    applyScanRequestsVisibility(type);
    applyDetailsKept(type, ds.connDetailsKept || "");
    applyFolderTimes(type, ds.connFolderTimes || "");
    storedDetailsKept = ds.connDetailsKept || "";
    applyChanges(type, isEdit ? ds.connAllowedChanges || "" : (dialogData().startingChanges || []).join(" "));
    applyFollows(type, parseFollows(ds.connFollows));
    applyAddressVisibility(type);
    // After the fields it reads are all in place, because it compares the form's address
    // against the one the stored key belongs to.
    refreshStoredKeyHint();

    const urlStatus = document.getElementById("connection-web-url-status");
    if (urlStatus) {
        urlStatus.innerHTML = "";
    }

    setModalMessage(document.getElementById("connection-modal-message"), "", "");
    showConnectionFormStep();
    openModal(elements.connectionModal);
    if (isEdit) {
        kindPicker?.close();
        const choice = kindPicker?.choiceFor(type) || null;
        showConnectionHeader("Edit Connection", choice ? [choice.label, choice.kindLabel] : "", choice?.tile || null);
        showNameHelp(type);
        applyAutofillType(type);
        setConnectionDialogStep("form");
    } else {
        kindPicker?.open();
    }
    // Last, because the gate compares the form's values in order, and the service's sign-in
    // moves the API Key row above the address for a service that signs in first, such as Plex.
    gateFormCommit(/** @type {HTMLFormElement|null} */ (document.getElementById("connection-form")), isEdit);
}

/** @returns {HTMLInputElement} the hidden input the form posts the type in */
function connectionTypeInput() {
    return /** @type {HTMLInputElement} */ (document.getElementById("connection-type"));
}

/**
 * Writes the dialog's title, the line under it and the mark beside it.
 *
 * @param {string} title
 * @param {string|Array<string>} subtitle the service and its kind as the parts of the line, or "" to hide the line
 * @param {HTMLElement|null} tile the chosen service's tile, whose logo the mark copies, or
 *   null for the plug
 */
function showConnectionHeader(title, subtitle, tile) {
    /** @type {HTMLElement} */ (document.getElementById("connection-modal-title")).textContent = title;
    const line = document.getElementById("connection-modal-subtitle");
    if (line) {
        setParts(line, Array.isArray(subtitle) ? subtitle : [subtitle]);
        line.hidden = (Array.isArray(subtitle) ? subtitle.join("") : subtitle) === "";
    }
    const mark = document.getElementById("connection-modal-mark");
    const logo = tile?.querySelector(".kind-picker-logo") || null;
    if (!mark) {
        return;
    }
    if (logo) {
        const copy = /** @type {HTMLElement} */ (logo.cloneNode(true));
        copy.classList.add("kind-picker-logo--head");
        mark.replaceChildren(copy);
    } else {
        mark.innerHTML = connectionModalIconHtml;
    }
}

/**
 * @param {string} type
 * @returns {string} the service's name, such as Plex, or "" for a type the picker does not list
 */
function serviceLabel(type) {
    return kindPicker?.choiceFor(type)?.label || "";
}

/**
 * Writes the service's name into every place the dialog names it, and shows the help line
 * under Display Name that fits the dialog.
 *
 * @param {string} type
 */
function showNameHelp(type) {
    const label = serviceLabel(type);
    document.querySelectorAll("[data-connection-type-label]").forEach(element => {
        element.textContent = label;
    });
    document.querySelectorAll("[data-connection-name-help]").forEach(element => {
        /** @type {HTMLElement} */ (element).hidden = /** @type {HTMLElement} */ (element).dataset.connectionNameHelp !== (editingConnection ? "edit" : "new");
    });
}

/**
 * Follows the kind picker's pages: the plug and "Add Connection" on the kinds, and the
 * kind's own title on its services.
 *
 * @param {import('app/kind-picker').KindPickerPage} page
 */
function followKindPickerPage(page) {
    if (page.page === "done") {
        return;
    }
    pickerOnServices = page.page === "services";
    showFinder(page.page === "kinds" && !editingConnection);
    applyAutofillType("");
    showConnectionHeader(page.page === "kinds" ? "Add Connection" : page.title, "", null);
    setModalMessage(document.getElementById("connection-modal-message"), "", "");
    setConnectionDialogStep("picker");
}

/**
 * Opens the form on the service the kind picker chose. Display Name starts as the
 * service's name unless the user typed one, and is selected so typing replaces it.
 *
 * @param {import('app/kind-picker').KindPickerChoice} choice
 */
function openFormForService(choice) {
    const type = choice.service;
    connectionTypeInput().value = type;
    const name = /** @type {HTMLInputElement} */ (document.getElementById("connection-name"));
    if (name.value.trim() === "" || name.value === prefilledConnectionName) {
        name.value = choice.label;
        prefilledConnectionName = choice.label;
    }
    /** @type {HTMLInputElement} */ (document.getElementById("connection-id")).value = connectionIdFromName(name.value);
    clearConnectionNameRefusal();
    applyTypeDefaults(type);
    applyApiKeyVisibility(type);
    applyScanRequestsVisibility(type, true);
    applyDetailsKept(type);
    applyFolderTimes(type);
    storedDetailsKept = "";
    // A new connection starts with the permissions setup's Choices for Every Connection saved on.
    applyChanges(type, (dialogData().startingChanges || []).join(" "));
    applyFollows(type, {});
    applyAddressVisibility(type);
    showConnectionHeader("Add " + choice.label, choice.kindLabel, choice.tile);
    showNameHelp(type);
    showFinder(false);
    applyAutofillType(type);
    setModalMessage(document.getElementById("connection-modal-message"), "", "");
    setConnectionDialogStep("form");
    name.focus();
    name.select();
}

/**
 * Marks Display Name with the server's refusal and puts the cursor back in it. The footer
 * says nothing was saved, and typing in the field clears all three.
 *
 * @param {string} message
 */
function showConnectionNameRefusal(message) {
    const name = /** @type {HTMLInputElement} */ (document.getElementById("connection-name"));
    name.classList.add("is-invalid");
    name.setAttribute("aria-invalid", "true");
    setModalMessage(document.getElementById("connection-name-error"), message, "error");
    setModalMessage(document.getElementById("connection-modal-message"), "Nothing was saved.", "error");
    name.focus();
    name.select();
}

/** Takes the refusal off Display Name, leaving the footer to its caller. */
function clearConnectionNameRefusal() {
    const name = document.getElementById("connection-name");
    name?.classList.remove("is-invalid");
    name?.removeAttribute("aria-invalid");
    setModalMessage(document.getElementById("connection-name-error"), "", "");
}

/**
 * @param {HTMLElement} card
 * @returns {string}
 */
function connectionKeyForCard(card) {
    return card.dataset.connectionId || card.querySelector(".connection-row-name")?.getAttribute("data-conn-id") || "";
}

function refreshPathMappingSummaries() {
    document.querySelectorAll(".connection-row").forEach(function (cardElement) {
        const card = /** @type {HTMLElement} */ (cardElement);
        const summary = card.querySelector("[data-path-mapping-summary]");
        if (!summary) {
            return;
        }
        const entry = pathMappingsByConnection.get(connectionKeyForCard(card));
        const count = entry?.mappings.length || 0;
        summary.textContent = count === 0
            ? "None"
            : countText(count, "rule", "rules");
    });
}

/**
 * @param {boolean} [force]
 * @returns {Promise<void>}
 */
function loadPathMappings(force) {
    if (pathMappingsRequest && !force) {
        return pathMappingsRequest;
    }

    pathMappingsRequest = requestJson("/settings/connections/path-mappings", {headers: {"Accept": "application/json"}})
        .then(function (response) {
            return Promise.resolve(response.data).then(function (data) {
                if (!response.ok || !data?.ok) {
                    throw new Error(extractErrorMessage(data, "Unable to load path mappings."));
                }
                pathMappingsByConnection.clear();
                (Array.isArray(data.connections) ? data.connections : []).forEach(/** @param {*} connection */ function (connection) {
                    pathMappingsByConnection.set(String(connection.key || ""), {
                        key: String(connection.key || ""),
                        name: String(connection.name || ""),
                        type: String(connection.type || ""),
                        mappings: Array.isArray(connection.mappings) ? connection.mappings : [],
                        suggestions: Array.isArray(connection.suggestions) ? connection.suggestions : [],
                    });
                });
                refreshPathMappingSummaries();
            });
        })
        .catch(function () {
            document.querySelectorAll("[data-path-mapping-summary]").forEach(function (summary) {
                summary.textContent = "Path mappings: Unavailable";
            });
        })
        .finally(function () {
            pathMappingsRequest = null;
        });

    return pathMappingsRequest;
}

/**
 * Returns the canonical spelling of a mapping prefix, mirroring PathMapper::normalizePrefix()
 * in the browser.
 *
 * Both sides normalize. The server's copy enforces it, so nothing reaches config.json without
 * it whatever posted it, and this one makes the field on screen show the value that will be
 * stored rather than reading as though two spellings of one path were two rules. Keep the
 * two in step: trim, turn a backslash into a forward slash, collapse a repeated separator
 * and drop a trailing one, and leave a leading `//` alone, because that is a UNC root rather
 * than a doubled separator.
 *
 * @param {string} prefix
 * @returns {string}
 */
function normalizePathPrefix(prefix) {
    let normalized = String(prefix || "").trim().replace(/\\/g, "/");
    if (normalized === "") {
        return "";
    }
    const leadingUnc = normalized.startsWith("//");
    const body = (leadingUnc ? normalized.slice(2) : normalized).replace(/\/{2,}/g, "/");
    normalized = (leadingUnc ? "//" : "") + body;
    const trimmed = normalized.replace(/\/+$/, "");
    return trimmed === "" ? normalized : trimmed;
}

/**
 * Builds one mapping row, with the local path first and the reported one second.
 *
 * The editable half leads. Storage is still `{remote, local}` and the arrow between them is
 * not a direction, because the row order is about which half is typed. What a reader knows
 * on arriving here is local, such as a library path added minutes ago, and the remote half
 * is either handed over by the service, read-only below, or copied from its own screen.
 * Putting the known value where reading starts matches the order the pairing is made in.
 *
 * @param {{remote?: string, local?: string}} [mapping]
 * @param {boolean} [locked]  true when the remote half was discovered rather than typed
 */
function addPathMappingRow(mapping, locked) {
    const rows = document.getElementById("connection-path-mapping-rows");
    if (!rows) {
        return;
    }

    const row = document.createElement("div");
    row.className = "path-mapping-row";
    row.dataset.mappingPersisted = mapping?.remote && mapping?.local ? "1" : "0";
    row.dataset.mappingDiscovered = locked ? "1" : "0";

    const remote = document.createElement("input");
    remote.type = "text";
    remote.className = "control";
    remote.name = "remote[]";
    remote.setAttribute("aria-label", "Remote path");
    remote.value = String(mapping?.remote || "");
    if (locked) {
        // Readable and copyable rather than editable. The service supplied this string, so
        // retyping it only creates a way to get it wrong, and an unwanted row is removed
        // rather than corrected.
        remote.readOnly = true;
        remote.classList.add("path-mapping-input--discovered");
        remote.dataset.tooltip = "Reported by this connection";
    }

    // The arrow has two heads, because the rule says the two names are the same folder.
    // Which way it is read depends on the question, which is a remote path to translate or a
    // local path to ask a remote catalog about, so one head would state half of it.
    const arrow = document.createElement("i");
    arrow.className = "fa-solid fa-arrow-right-arrow-left path-mapping-arrow";
    arrow.setAttribute("aria-hidden", "true");

    // The local half takes any path and offers the library folders and their parents in
    // Tabularr's own list. Its hidden input posts `local[]`.
    const local = document.createElement("div");
    local.className = "path-mapping-local";
    const localCombo = createComboBox({
        container: local,
        options: localPathOptions(),
        selectedValue: String(mapping?.local || ""),
        allowFreeText: true,
        name: "local[]",
        ariaLabel: "Local path",
        // The folders come from what the service reports, so a list that has none yet says so.
        emptyMessageHtml: "Tabularr has no folder to suggest yet, so type the folder it uses.",
    });
    localCombos.add(localCombo);

    const remove = document.createElement("button");
    remove.type = "button";
    remove.className = "btn btn--icon btn--ghost path-mapping-remove";
    remove.dataset.tooltip = "Remove mapping";
    remove.setAttribute("aria-label", "Remove mapping");
    remove.innerHTML = iconHtml("delete-item");

    // The DOM order is the reading order. The two field lists still post in row order, so
    // they stay paired by index whichever side is rendered first.
    row.append(local, arrow, remote, remove);
    rows.appendChild(row);
    local.addEventListener("input", function () {
        syncPathMappingRemoveState(row);
    });
    localCombo.subscribe(function (value) {
        const normalized = normalizePathPrefix(value);
        if (normalized !== value) {
            localCombo.setValue(normalized, true);
        }
        syncPathMappingRemoveState(row);
    });
    remote.addEventListener("input", function () {
        syncPathMappingRemoveState(row);
    });
    remote.addEventListener("blur", function () {
        const normalized = normalizePathPrefix(remote.value);
        if (normalized !== remote.value) {
            remote.value = normalized;
        }
    });
    syncPathMappingRemoveState(row);
}

/**
 * Drops `segments` trailing segments from a normalized path, keeping whatever root it has.
 *
 * The root is not counted as a segment. A drive-rooted path has none, a POSIX path has `/`,
 * and a UNC path has `//`, which is a root rather than a doubled separator. Splitting without
 * accounting for that is off by one for every POSIX path and by two for every UNC one.
 *
 * It returns "" when the whole path would be consumed, which the caller reads as no mount
 * being left to state a rule with.
 *
 * @param {string} normalizedPath  already through normalizePathPrefix()
 * @param {number} segments
 * @returns {string}
 */
function trimPathTail(normalizedPath, segments) {
    const root = normalizedPath.startsWith("//") ? "//" : (normalizedPath.startsWith("/") ? "/" : "");
    const parts = normalizedPath.slice(root.length).split("/").filter(Boolean);
    if (segments >= parts.length) {
        return "";
    }
    return root + parts.slice(0, parts.length - segments).join("/");
}

/**
 * Returns the rule most likely meant for a folder the service reported, by matching from the
 * right.
 *
 * A remote path and a local one that share their tail are the signal: the two machines
 * disagree about the mount rather than about the folders under it. The longest shared tail
 * wins.
 *
 * Both halves are trimmed by the same depth, which is what makes the rule correct.
 * `PathMapper` replaces a prefix, so a rule pairing the full reported folder with the trimmed
 * local mount translates a file under it to a path that names nothing, matches no file and
 * raises no error. Trimming the shared tail off both sides states the pairing the tail
 * proves, and one such rule then covers every library beneath that mount rather than this
 * one folder.
 *
 * It returns null when nothing shares a tail, which is the answer for a folder this app has
 * never been pointed at.
 *
 * @param {string} remotePath
 * @param {string[]} localPaths
 * @returns {{remote: string, local: string}|null}
 */
function suggestMountPairForRemote(remotePath, localPaths) {
    const remoteNormalized = normalizePathPrefix(remotePath);
    const remoteParts = remoteNormalized.split("/").filter(Boolean);
    let best = null;
    let bestDepth = 0;

    localPaths.forEach(function (candidate) {
        const localNormalized = normalizePathPrefix(candidate);
        const localParts = localNormalized.split("/").filter(Boolean);
        let depth = 0;
        while (depth < remoteParts.length
            && depth < localParts.length
            && remoteParts[remoteParts.length - 1 - depth].toLowerCase()
                === localParts[localParts.length - 1 - depth].toLowerCase()) {
            depth++;
        }
        // A one-segment tail such as "Movies" is a coincidence, and two is where a shared
        // tail starts to mean something. A full match of the local path counts at any depth,
        // because that is the folder, which is the ordinary container case of one short path
        // here against a longer one there.
        if (depth <= bestDepth || (depth < 2 && depth !== localParts.length)) {
            return;
        }

        const localMount = trimPathTail(localNormalized, depth);
        const remoteMount = trimPathTail(remoteNormalized, depth);
        bestDepth = depth;
        // Consuming the whole of either side leaves no prefix to state a rule with, which a
        // local path that is itself the shared tail does. Pairing the two in full states the
        // same equivalence at one folder's scope, which is still a correct rule.
        best = (localMount === "" || remoteMount === "")
            ? {remote: remoteNormalized, local: localNormalized}
            : {remote: remoteMount, local: localMount};
    });

    return best;
}

/**
 * Tags the row just appended as one discovery put there.
 *
 * The dialog also opens with a blank row so there is somewhere to type, and without a mark
 * telling the two apart the count of rows still missing a local path includes that blank
 * one.
 *
 * @param {HTMLElement} rows  the row container
 */
function markSeededRow(rows) {
    const row = rows.lastElementChild;
    if (row instanceof HTMLElement) {
        row.dataset.mappingSeeded = "1";
    }
}

/** @param {HTMLElement} row */
function syncPathMappingRemoveState(row) {
    const remove = /** @type {HTMLButtonElement|null} */ (row.querySelector(".path-mapping-remove"));
    if (!remove) {
        return;
    }
    const hasValue = Array.from(row.querySelectorAll("input")).some(function (input) {
        return /** @type {HTMLInputElement} */ (input).value.trim() !== "";
    });
    remove.disabled = row.dataset.mappingPersisted !== "1" && !hasValue;
}

/**
 * Says whether an existing rule already translates this folder.
 *
 * A rule at the mount covers every folder beneath it, so a service reporting forty folders
 * under one root needs one rule rather than forty. Seeding a row per reported folder would
 * fill the dialog with rows whose work the first few already did.
 *
 * @param {string} remote
 * @param {string[]} configuredRemotes  already normalized
 * @returns {boolean}
 */
function isCoveredByExistingRule(remote, configuredRemotes) {
    const candidate = normalizePathPrefix(remote);
    return configuredRemotes.some(function (rule) {
        return rule !== "" && (candidate === rule || candidate.startsWith(rule + "/"));
    });
}

/**
 * Sorts the folders a service reports against the stored rules and this app's local paths.
 *
 * A folder a rule already covers lands nowhere. One that looks like a local path under
 * another name becomes a suggested row, one both sides name alike needs nothing, and one
 * that looks like nothing here is deferred. The dialog renders the result, and the check
 * after a connection is created reads it to decide whether the dialog opens at all.
 *
 * @param {Array<{remote?: string, local?: string}>} mappings
 * @param {string[]} reportedRemotes
 * @param {string[]} localPaths
 * @returns {{seeded: Array<{pair: {remote: string, local: string}, locked: boolean}>, identical: string[], deferred: string[]}}
 */
function classifyReportedFolders(mappings, reportedRemotes, localPaths) {
    /** @type {{seeded: Array<{pair: {remote: string, local: string}, locked: boolean}>, identical: string[], deferred: string[]}} */
    const sorted = {seeded: [], identical: [], deferred: []};

    // It grows as rows are seeded, because a rule suggested at the mount covers the folders
    // still to come and a service reporting forty folders under one root needs one row.
    const coveredRemotes = mappings.map(function (mapping) {
        return normalizePathPrefix(String(mapping?.remote || ""));
    });

    reportedRemotes.forEach(function (remote) {
        // A rule already handles it, whether its own, a broader one above it, or one just
        // seeded.
        if (isCoveredByExistingRule(remote, coveredRemotes)) {
            return;
        }
        const pair = suggestMountPairForRemote(remote, localPaths);
        if (pair === null) {
            // Nothing here looks like it, so it is a folder this app has never been pointed
            // at. It is kept out of the way rather than dropped, because someone adding a
            // first library has no local path to match against yet and still has to reach
            // every folder the service reports.
            sorted.deferred.push(remote);
            return;
        }
        if (pair.remote === pair.local) {
            // Both sides already call this folder by the same name, and a rule stating that
            // translates nothing, because it is what the mapper does with no rules at all, so
            // seeding one fills the dialog with rows that do no work.
            sorted.identical.push(remote);
            coveredRemotes.push(pair.remote);
            return;
        }
        // Locked only while the remote half is what the service handed over, word for word. A
        // trimmed mount is this app's inference from a shared tail, and an inference that
        // cannot be corrected is worse than one that can.
        sorted.seeded.push({pair: pair, locked: pair.remote === normalizePathPrefix(remote)});
        coveredRemotes.push(pair.remote);
    });

    return sorted;
}

/**
 * @param {Array<{remote?: string, local?: string}>} mappings
 * @param {string[]} [discoveredRemotes]  folders the service reported
 */
function renderPathMappingRows(mappings, discoveredRemotes) {
    const rows = document.getElementById("connection-path-mapping-rows");
    if (!rows) {
        return;
    }
    rows.replaceChildren();
    pathMappingDeferredRemotes = [];
    pathMappingIdenticalRemotes = [];

    const configured = Array.isArray(mappings) ? mappings.slice() : [];
    const seeded = Array.isArray(discoveredRemotes) ? discoveredRemotes : [];

    configured.forEach(function (mapping) {
        addPathMappingRow(mapping, seeded.some(function (remote) {
            return normalizePathPrefix(remote) === normalizePathPrefix(String(mapping?.remote || ""));
        }));
    });

    const sorted = classifyReportedFolders(configured, seeded, pathMappingLocalPaths);
    pathMappingDeferredRemotes = sorted.deferred;
    pathMappingIdenticalRemotes = sorted.identical;
    sorted.seeded.forEach(function (row) {
        addPathMappingRow(row.pair, row.locked);
        markSeededRow(rows);
    });

    if (rows.children.length === 0 && pathMappingDeferredRemotes.length === 0) {
        addPathMappingRow();
    }

    renderDeferredFolders();
}

/**
 * Renders the reported folders that were not turned into rows, behind one line.
 *
 * They are usually the majority and usually beside the point, as a Radarr reporting forty
 * language folders to a library that indexes three shows, and that judgment is a guess from a
 * name match, so it can always be overruled.
 */
function renderDeferredFolders() {
    const host = document.getElementById("path-mapping-deferred");
    if (!host) {
        return;
    }
    host.replaceChildren();
    if (pathMappingDeferredRemotes.length === 0) {
        host.hidden = true;
        return;
    }

    const text = document.createElement("span");
    text.textContent = countText(pathMappingDeferredRemotes.length, "more folder is reported that does not match any library path here.", "more folders are reported that do not match any library path here.");

    const button = document.createElement("button");
    button.type = "button";
    button.className = "btn btn--ghost btn--sm";
    button.textContent = "Add Them as Rows";
    button.addEventListener("click", function () {
        const rows = document.getElementById("connection-path-mapping-rows");
        pathMappingDeferredRemotes.forEach(function (remote) {
            addPathMappingRow({remote: remote, local: ""}, true);
            if (rows) {
                markSeededRow(rows);
            }
        });
        pathMappingDeferredRemotes = [];
        renderDeferredFolders();
    });

    host.append(text, button);
    host.hidden = false;
}

/**
 * Returns the rules as the fields state them, in row order.
 *
 * Discovery lands after the dialog is open and editable, so rerendering from the stored rules
 * alone discards whatever was typed while the service was being asked. Reading the rows back
 * first makes the rerender additive.
 *
 * @returns {Array<{remote: string, local: string}>}
 */
function collectPathMappingRows() {
    return Array.from(document.querySelectorAll("#connection-path-mapping-rows .path-mapping-row"))
        .map(function (row) {
            return {
                remote: /** @type {HTMLInputElement|null} */ (row.querySelector('input[name="remote[]"]'))?.value.trim() || "",
                local: /** @type {HTMLInputElement|null} */ (row.querySelector('input[name="local[]"]'))?.value.trim() || "",
            };
        })
        .filter(function (mapping) {
            return mapping.remote !== "" || mapping.local !== "";
        });
}

/**
 * The complete rules in a list of mappings, as one string. A row missing either side is
 * not a rule yet, so it does not count as a change.
 *
 * @param {Array<{remote?: string, local?: string}>} mappings
 * @returns {string}
 */
function completeMappingsKey(mappings) {
    return JSON.stringify(mappings
        .map(function (mapping) {
            return [String(mapping?.remote || "").trim(), String(mapping?.local || "").trim()];
        })
        .filter(function (pair) {
            return pair[0] !== "" && pair[1] !== "";
        }));
}

/**
 * @param {HTMLElement} card
 * @param {{remoteFolders: string[], note: string}} [prefetched]  folders already asked for,
 *        so the dialog does not ask the service a second time
 */
function openPathMappingModal(card, prefetched) {
    const generation = ++pathMappingModalGeneration;
    const key = connectionKeyForCard(card);
    const name = card.querySelector(".connection-row-name")?.textContent?.trim() || key;
    const title = document.getElementById("connection-path-mapping-title");
    if (title) {
        title.textContent = "Path Mappings - " + name;
    }
    // The generic wording has to work before a connection is named, and once one is, naming
    // the service removes the question.
    document.querySelectorAll("[data-path-mapping-service]").forEach(function (el) {
        el.textContent = name;
    });
    const remoteHeading = document.querySelector("[data-path-mapping-remote-heading]");
    if (remoteHeading) {
        remoteHeading.textContent = "Path " + name + " reports";
    }
    pathMappingConnectionName = name;
    setModalMessage(document.getElementById("connection-path-mapping-message"), "", "");
    hidePathMappingReport();
    const discoveryNote = document.getElementById("path-mapping-discovery-note");
    if (discoveryNote) {
        discoveryNote.replaceChildren();
        discoveryNote.hidden = true;
    }
    renderPathMappingRows(pathMappingsByConnection.get(key)?.mappings || []);
    const keyInput = /** @type {HTMLInputElement|null} */ (document.getElementById("path-mapping-connection-key"));
    if (keyInput) {
        keyInput.value = key;
    }
    openModal(elements.pathMappingModal);
    // Save waits for a rule the stored list lacks. A suggestion or a folder the service
    // reports that seeds a complete row counts, because saving would store it.
    const saveMappings = document.getElementById("save-connection-path-mapping");
    const mappingDialog = elements.pathMappingModal.querySelector(".modal-content");
    if (saveMappings instanceof HTMLButtonElement && mappingDialog instanceof HTMLElement) {
        gateCommit(mappingDialog, function () {
            return [saveMappings];
        }, function () {
            return completeMappingsKey(collectPathMappingRows())
                !== completeMappingsKey(pathMappingsByConnection.get(key)?.mappings || []);
        });
    }

    const loaded = pathMappingsByConnection.has(key);
    const ready = loaded ? Promise.resolve() : loadPathMappings();

    pathMappingReady = ready.then(function () {
        if (generation !== pathMappingModalGeneration) {
            return;
        }
        const entry = pathMappingsByConnection.get(key);
        if (!entry) {
            setModalMessage(document.getElementById("connection-path-mapping-message"), "Path mappings are unavailable for this connection.", "error");
            return;
        }
        // Rows drawn before the stored rules arrived are blank, so they are drawn again,
        // unless something was typed into them in the meantime.
        if (!loaded && collectPathMappingRows().length === 0) {
            renderPathMappingRows(entry.mappings || []);
        }
        renderPathMappingSuggestion(entry);
        // Opened by the check after a create, which already asked the service and found
        // folders to pair, so the suggestions are the reason the dialog is open.
        if (prefetched) {
            void detectPathMappings(key, prefetched);
        }
    });
}

/**
 * Asks the service which folders it reports and fills in rows for those that need pairing.
 *
 * It runs on the Detect Mappings button rather than on every open, because a filled-in row
 * looks exactly like a stored one and a dialog that fills itself reads as already set up.
 * Suggested rows are marked and the note says they are not saved. Discovery is a round trip
 * to the service, so the dialog stays usable while it runs, and a service that is off adds
 * a note and changes no row.
 *
 * @param {string} key
 * @param {{remoteFolders: string[], note: string}} [prefetched]
 * @returns {Promise<void>}
 */
function detectPathMappings(key, prefetched) {
    const generation = pathMappingModalGeneration;
    const button = /** @type {HTMLButtonElement|null} */ (document.getElementById("detect-connection-path-mappings"));
    if (button) {
        button.disabled = true;
    }
    // It waits for the stored rules, because a folder a stored rule covers needs no row, and
    // classifying against rows not drawn yet suggests the rule a second time.
    return pathMappingReady
        .then(function () {
            return prefetched || loadRemoteFolders(key);
        })
        .then(function (discovery) {
            if (generation !== pathMappingModalGeneration) {
                return;
            }
            // Rerendered from the fields rather than from the stored rules, because everything
            // stored is in them, and so is anything typed while the service was answering.
            renderPathMappingRows(collectPathMappingRows(), discovery.remoteFolders);
            renderDiscoveryNote(discovery, pathMappingConnectionName);
        })
        .finally(function () {
            if (button) {
                button.disabled = false;
            }
        });
}

/** Said when the folders request did not complete, rather than when it returned nothing. */
const REMOTE_FOLDERS_UNAVAILABLE = "Could not ask this connection which folders it reports.";

/**
 * Asks what folders this service reports, and what local paths they could be paired with.
 *
 * @param {string} key
 * @returns {Promise<{remoteFolders: string[], note: string}>}
 */
function loadRemoteFolders(key) {
    return requestJson("/settings/connections/path-mappings/folders?connection=" + encodeURIComponent(key), {headers: {"Accept": "application/json", ...csrfHeaders()}})
        .then(function (response) {
            return response.ok ? response.data : {ok: false, error: response.message};
        })
        .then(function (data) {
            if (!data || !data.ok) {
                // An empty note renders as nothing, which makes a failed request look like a
                // service that reports no folders, and the two ask for different things.
                return {remoteFolders: [], note: extractErrorMessage(data, REMOTE_FOLDERS_UNAVAILABLE)};
            }
            pathMappingLocalPaths = Array.isArray(data.local_paths) ? data.local_paths.map(String) : [];
            fillLocalPathOptions(pathMappingLocalPaths);
            return {
                remoteFolders: Array.isArray(data.remote_folders) ? data.remote_folders.map(String) : [],
                note: String(data.remote_note || ""),
            };
        })
        .catch(function () {
            return {remoteFolders: [], note: REMOTE_FOLDERS_UNAVAILABLE};
        });
}

/**
 * The local paths each row's list offers, as combobox options.
 *
 * @returns {import("app/combobox").ComboboxOption[]}
 */
function localPathOptions() {
    return pathMappingLocalPaths.map((path) => ({value: path, label: path}));
}

/**
 * Gives every row's local list the paths the server named, keeping what each row holds.
 *
 * @param {string[]} paths
 */
function fillLocalPathOptions(paths) {
    for (const combo of Array.from(localCombos)) {
        if (!combo.getElement().isConnected) {
            localCombos.delete(combo);
            continue;
        }
        // The value goes with the list, because a typed path is in no list and would give way to the first.
        combo.setOptions(paths.map((path) => ({value: path, label: path})), String(combo.getValue()));
    }
}

/**
 * @param {{remoteFolders: string[], note: string}} discovery
 * @param {string} name
 */
function renderDiscoveryNote(discovery, name) {
    const note = document.getElementById("path-mapping-discovery-note");
    if (!note) {
        return;
    }
    if (discovery.remoteFolders.length > 0) {
        // The rows still missing their local half, rather than every row discovery touched. A
        // configured rule whose remote is itself a reported folder renders locked and filled
        // in, and counting it as work to do puts a count under a dialog where nothing needs
        // doing and makes the healthy wording unreachable.
        const seededRowElements = Array.from(document.querySelectorAll('.path-mapping-row[data-mapping-seeded="1"]'));
        const seededRows = seededRowElements.filter(function (row) {
            return (/** @type {HTMLInputElement|null} */ (row.querySelector('input[name="local[]"]'))?.value.trim() || "") === "";
        }).length;
        // A suggested rule is filled in on both sides and looks exactly like a stored one, so
        // the note has to say that it is not stored. Crediting it as a rule that already
        // covers the folders left a connection unmapped behind a dialog that read as done.
        const suggestedRules = seededRowElements.length - seededRows;
        const total = discovery.remoteFolders.length;
        const folders = countText(total, "folder", "folders");
        const identical = pathMappingIdenticalRemotes.length;
        if (seededRows > 0) {
            note.textContent = name + " reports " + folders + "; " + countText(seededRows, "needs", "need") + " a local path below.";
        } else if (suggestedRules > 0) {
            note.replaceChildren(document.createTextNode(name + " reports " + folders + ". "));
            const unsaved = document.createElement("strong");
            unsaved.textContent = suggestedRules === 1
                ? "The suggested rule below is not saved yet."
                : "The " + formatCount(suggestedRules) + " suggested rules below are not saved yet.";
            note.appendChild(unsaved);
        } else if (identical === total) {
            // There is nothing to configure. Crediting the rules over an empty dialog would
            // credit rules that do not exist, because this app and this service name these
            // folders identically.
            note.replaceChildren(
                document.createTextNode(name + " reports " + folders
                    + ", and Tabularr already reads " + (total === 1 ? "it" : "them")
                    + " under the same " + countNoun(total, "name", "names") + ". "),
            );
            const conclusion = document.createElement("strong");
            conclusion.textContent = "No mapping is needed.";
            note.appendChild(conclusion);
        } else if (identical > 0) {
            // Part of the answer, because the rest are named on the line below, which counts
            // itself, and claiming all of them here would contradict it.
            note.textContent = name + " reports " + folders + "; Tabularr already reads "
                + formatCount(identical) + " of " + (total === 1 ? "it" : "them") + " under the same names.";
        } else if (pathMappingDeferredRemotes.length === total) {
            // Nothing reported lines up with a library path here, and no rule covers any of
            // it, so crediting the rules would describe rules that do nothing.
            note.textContent = name + " reports " + folders
                + ", and none of " + (total === 1 ? "it" : "them") + " matches a library path here.";
        } else {
            // The healthy state of a configured connection, where one rule at the mount
            // covers every folder beneath it and there is nothing left to pair.
            note.textContent = name + " reports " + folders
                + ", and your rules below already cover " + (total === 1 ? "it" : "them") + ".";
        }
        note.hidden = false;
        return;
    }
    // No folders and no error is a service with none configured. With an error, say which,
    // because adding rows by hand is a different instruction from having nothing to map.
    note.textContent = discovery.note !== ""
        ? discovery.note + " Add mappings by hand below, or reopen this once it is reachable."
        : "";
    note.hidden = note.textContent === "";
}

/** @param {{name: string, mappings: Array<*>, suggestions: Array<*>}} entry */
function renderPathMappingSuggestion(entry) {
    const box = document.getElementById("path-mapping-suggestion");
    const text = document.getElementById("path-mapping-suggestion-text");
    if (!box || !text) {
        return;
    }
    const suggestions = Array.isArray(entry.suggestions) ? entry.suggestions : [];
    if (suggestions.length === 0 || (entry.mappings || []).length > 0) {
        box.hidden = true;
        return;
    }
    setCalloutText(text, "Another connection to the same server has " + countText(suggestions.length, "mapping.", "mappings."));
    box.hidden = false;
}

function hidePathMappingReport() {
    const report = document.getElementById("path-mapping-report");
    if (report) {
        report.replaceChildren();
        report.hidden = true;
    }
}

/**
 * Renders what the saved rules reach, against the index first and against the disk wherever
 * the index had nothing to say.
 *
 * It reports the stored rules, which is why the button saves nothing and reads nothing from
 * the fields: a count against an unsaved edit answers a question about a configuration that
 * does not exist yet.
 *
 * There are three verdicts rather than two. Counting files alone gives every folder one of
 * two answers, so a service whose folders are all translated correctly and none of them
 * indexed here reads as a broken setup. `on_disk`, which ConnectionPathMappingReport
 * supplies, is the middle answer, and the numbers below are its three groups. Nothing is
 * described as a total of zero, because an omitted clause says none of them without dressing
 * it up as a measurement.
 *
 * @param {*} data
 */
function renderPathMappingReport(data) {
    const report = document.getElementById("path-mapping-report");
    if (!report) {
        return;
    }
    report.replaceChildren();

    const rules = Array.isArray(data.rules) ? data.rules : [];
    const roots = Array.isArray(data.roots) ? data.roots : [];

    if (rules.length === 0 && roots.length === 0) {
        report.appendChild(reportLine("No mappings are configured and no folders are reported, so there is nothing to test.", ""));
        report.hidden = false;
        return;
    }

    rules.forEach(function (rule) {
        const verdict = ruleVerdict(rule, data.roots_available === true);
        report.appendChild(reportLine(verdict.text, verdict.tone));
    });

    if (roots.length > 0) {
        appendRootSummary(report, roots, Number(data.total_matched || 0));
    }

    if (!data.roots_available && data.roots_error) {
        report.appendChild(reportLine(data.roots_error + " Only the local paths could be checked.", ""));
    }

    report.hidden = false;
}

/**
 * Returns one rule's line and its tone.
 *
 * Only the last case is a fault. A rule reaching a real folder with nothing indexed under it
 * is the ordinary state of a mount whose libraries are elsewhere, and calling that a warning
 * teaches the reader to ignore the warnings that matter.
 *
 * @param {*} rule
 * @param {boolean} rootsAvailable
 * @returns {{text: string, tone: string}}
 */
function ruleVerdict(rule, rootsAvailable) {
    const files = Number(rule.files || 0);
    // Local first, matching the row order, and the arrow has two heads because the pairing is
    // an equivalence and the code translates in whichever direction it is asking about.
    let line = rule.local + " ↔ " + rule.remote + ". ";
    let tone;

    if (files > 0) {
        line += formatFileCount(files);
        tone = "ok";
    } else if (rule.on_disk) {
        line += "No indexed files, but that folder exists on this machine";
        tone = "";
    } else {
        line += "This machine has no folder there";
        // The reachability sentence, when there is one. A drive invisible to this process is
        // a different repair from a missing folder, and on a service install it is the
        // likely one.
        if (rule.unreachable) {
            line += ". " + rule.unreachable;
        }
        tone = "warn";
    }

    if (rootsAvailable && !rule.matches_a_reported_folder) {
        line += ". No folder this connection reports starts with the right-hand path";
        tone = "warn";
    }

    return {text: line, tone: tone};
}

/**
 * The reported folders, grouped by how far each one got.
 *
 * @param {HTMLElement} report
 * @param {Array<*>} roots
 * @param {number} totalMatched
 */
function appendRootSummary(report, roots, totalMatched) {
    const indexed = roots.filter(function (root) {
        return Number(root.files || 0) > 0;
    });
    const onDiskOnly = roots.filter(function (root) {
        return Number(root.files || 0) === 0 && root.on_disk;
    });
    const missing = roots.filter(function (root) {
        return Number(root.files || 0) === 0 && !root.on_disk;
    });

    // The case this report exists for, said plainly rather than as a score.
    if (indexed.length === 0 && missing.length === 0) {
        report.appendChild(reportLine(
            "Your rules reach all " + countText(roots.length, "reported folder", "reported folders") + " on this machine. "
            + "Nothing under " + (roots.length === 1 ? "it" : "them") + " is in a library here yet.",
            "ok",
        ));
        return;
    }

    const parts = [];
    if (indexed.length > 0) {
        parts.push(formatCount(indexed.length) + " with indexed files (" + formatFileCount(totalMatched) + ")");
    }
    if (onDiskOnly.length > 0) {
        parts.push(formatCount(onDiskOnly.length) + " your rules reach on disk but nothing here indexes");
    }
    if (missing.length > 0) {
        parts.push(formatCount(missing.length) + " this machine does not have");
    }

    report.appendChild(reportLine(
        countText(roots.length, "folder", "folders") + " reported: " + parts.join(", ") + ".",
        indexed.length + onDiskOnly.length > 0 ? "ok" : "warn",
    ));

    if (missing.length > 0) {
        // Not automatically a fault: a Plex server with thirty-five language sections
        // against an app that indexes two honestly reports thirty-three it holds nothing
        // for. Name them and let the reader judge. Every path gets its own line, because a
        // run of paths joined into one sentence cannot be scanned.
        report.appendChild(reportLine(
            "Not on this machine, which is expected for folders you never intend to index:",
            "",
        ));
        report.appendChild(reportPathList(missing.map(function (root) {
            return String(root.remote);
        })));
    }
}

/**
 * One path per line, in a list that scrolls past a dozen.
 *
 * @param {string[]} paths
 * @returns {HTMLElement}
 */
function reportPathList(paths) {
    const list = document.createElement("ul");
    list.className = "path-mapping-report-paths";
    paths.forEach(function (path) {
        const item = document.createElement("li");
        const code = document.createElement("code");
        code.innerHTML = pathHtml(path);
        item.appendChild(code);
        list.appendChild(item);
    });
    return list;
}

/**
 * @param {number} files
 * @returns {string}
 */
function formatFileCount(files) {
    return countText(files, "file", "files");
}

/**
 * @param {string} text
 * @param {string} tone
 * @returns {HTMLElement}
 */
function reportLine(text, tone) {
    const line = document.createElement("p");
    line.className = "path-mapping-report-line" + (tone !== "" ? " path-mapping-report-line--" + tone : "");
    line.textContent = text;
    return line;
}

/**
 * Put a freshly rendered #connection-list back into service.
 *
 * Two routes replace that markup: HTMX swaps it after an add/edit save, and a
 * menu-driven delete swaps it by hand (it owns its own request so the confirm
 * dialog can report a refusal). Whichever did the swap, the same two steps
 * have to follow it, so they live here rather than in each caller.
 *
 * @param {HTMLElement} listEl
 */
function armConnectionList(listEl) {
    initConnectionActionMenus(listEl);
    void loadPathMappings(true).then(offerPathMappingsForNewConnection);
}

/**
 * After a connection is created, opens its path mappings only when they look needed.
 *
 * Path mappings are the step everyone forgets, and the failure is silent and delayed: Sonarr
 * reports `/data/tv`, this app has never heard of `/data/tv`, and the symptom is a library
 * that never lines up with its manager, days later and nowhere near this dialog. Most
 * services see the same paths, though, and a dialog that opens for everyone reads as a
 * required step. So the app asks the service for its folders first and opens the dialog only
 * when one of them needs pairing, or when none of them lines up with a library path here.
 * A service that cannot be asked opens nothing, because the dialog could not help yet, and a
 * fixed internet API is not asked at all.
 */
function offerPathMappingsForNewConnection() {
    const key = justCreatedConnectionKey;
    justCreatedConnectionKey = "";
    if (key === "") {
        return;
    }

    const card = /** @type {HTMLElement|null} */ (
        document.querySelector('.connection-row[data-connection-id="' + CSS.escape(key) + '"]')
    );
    const entry = pathMappingsByConnection.get(key);
    if (!card || !entry) {
        return;
    }
    // A fixed internet API reports no folders, so there is nothing to ask it.
    const type = /** @type {HTMLElement|null} */ (card.querySelector(".connection-row-name"))?.dataset.connType || "";
    if (fixedUrlTypes()[type]) {
        return;
    }

    void loadRemoteFolders(key).then(function (discovery) {
        if (pathMappingsLookNeeded(entry.mappings || [], discovery.remoteFolders, pathMappingLocalPaths)) {
            openPathMappingModal(card, discovery);
        }
    });
}

/**
 * Whether the folders a service reports call for path mappings.
 *
 * A folder that looks like a local path under another name needs a rule. So does a service
 * none of whose folders lines up with anything here, because that is what a whole library
 * seen through a container mount looks like. A service that reports nothing, or an app with
 * no library path yet, has nothing to pair.
 *
 * @param {Array<{remote?: string, local?: string}>} mappings
 * @param {string[]} reportedRemotes
 * @param {string[]} localPaths
 * @returns {boolean}
 */
function pathMappingsLookNeeded(mappings, reportedRemotes, localPaths) {
    if (reportedRemotes.length === 0 || localPaths.length === 0) {
        return false;
    }
    const sorted = classifyReportedFolders(mappings, reportedRemotes, localPaths);
    return sorted.seeded.length > 0
        || (sorted.identical.length === 0 && sorted.deferred.length === reportedRemotes.length);
}

// --- Library paths step ---

/**
 * Shows or hides the controls of one step of the connection dialog. Back shows on a kind's
 * services and on the form of a new connection, and Cancel only while choosing.
 *
 * @param {"picker"|"form"|"paths"} step
 */
function setConnectionDialogStep(step) {
    const picker = step === "picker";
    const form = step === "form";
    const paths = step === "paths";
    /** @type {Array<[string, boolean]>} */
    const visibility = [
        ["connection-form", form],
        ["test-connection-btn", form],
        ["save-connection-btn", form],
        ["connection-cancel", picker],
        ["connection-back", (picker && pickerOnServices) || (form && !editingConnection)],
        ["connection-library-paths-step", paths],
        ["connection-library-paths-skip", paths],
        ["connection-library-paths-add", paths],
    ];
    visibility.forEach(function ([id, shown]) {
        const element = document.getElementById(id);
        if (element) {
            element.hidden = !shown;
        }
    });
}

/** Puts the dialog back on its form and drops any Library paths answer still on its way. */
function showConnectionFormStep() {
    libraryPathsStepKey = "";
    libraryPathsTicket++;
    setConnectionDialogStep("form");
    const host = document.getElementById("connection-library-paths");
    if (host) {
        host.textContent = "";
    }
    setLibraryPathsStatus("");
}

/** @param {string} text the waiting, failure or explanation line under the cards, or "" to hide it */
function setLibraryPathsStatus(text) {
    const status = document.getElementById("connection-library-paths-status");
    if (!status) {
        return;
    }
    status.textContent = text;
    status.hidden = text === "";
}

/** Add is offered once the paths are listed and at least one is checked. */
function syncLibraryPathsAdd() {
    const add = /** @type {HTMLButtonElement|null} */ (document.getElementById("connection-library-paths-add"));
    if (add) {
        add.disabled = document.querySelector('#connection-library-paths input[name="paths[]"]:checked') === null;
    }
}

/**
 * Turns the dialog to its library paths step for the media server `key`, which a save has
 * just created. The form still holds the server's type and its Scan Requests choice, which
 * the question and its help read.
 *
 * @param {string} key
 */
function openLibraryPathsStep(key) {
    showConnectionFormStep();
    libraryPathsStepKey = key;
    setConnectionDialogStep("paths");
    const title = document.getElementById("connection-modal-title");
    if (title) {
        title.textContent = "Which of your libraries does " + (serviceLabel(connectionTypeInput().value) || "this server") + " also have?";
    }
    const scans = (getCombobox("connection-scan-requests")?.getValue() || "off") !== "off";
    document.querySelectorAll("[data-library-paths-scans]").forEach(function (element) {
        /** @type {HTMLElement} */ (element).hidden = !scans;
    });
    setModalMessage(document.getElementById("connection-modal-message"), "", "");
    syncLibraryPathsAdd();
    void loadLibraryPaths(key);
}

/**
 * Asks the server which library paths the media server `key` holds, and draws one card per
 * path with the answer, checking the paths it holds or holds part of.
 *
 * An answer applies only while the step still shows `key` and no later request was made. A
 * list with no path closes the dialog, because there is nothing to add the server to.
 *
 * @param {string} key
 * @returns {Promise<void>}
 */
async function loadLibraryPaths(key) {
    const ticket = ++libraryPathsTicket;
    const host = document.getElementById("connection-library-paths");
    if (!host) {
        return;
    }
    host.textContent = "";
    syncLibraryPathsAdd();
    const server = serviceLabel(connectionTypeInput().value) || "This server";
    setLibraryPathsStatus("Looking for each folder in " + server + "'s libraries");

    /** @type {{ok?: boolean, error?: string, paths?: unknown}|null} */
    let json = null;
    json = (await requestJson("/settings/connections/library-paths", {form: {id: key}})).data;
    if (ticket !== libraryPathsTicket || libraryPathsStepKey !== key) {
        return;
    }
    if (!json || json.ok !== true || !Array.isArray(json.paths)) {
        setLibraryPathsStatus(extractErrorMessage(json, "The folders could not be compared with " + server + "'s libraries."));
        return;
    }

    const paths = /** @type {Array<{path?: string, state?: string, reason?: string, library?: string}>} */ (json.paths);
    if (paths.length === 0) {
        closeModal(elements.connectionModal);
        return;
    }
    paths.forEach(function (entry) {
        host.appendChild(libraryPathChoice(entry));
    });
    setLibraryPathsStatus(libraryPathsSummary(paths, server));
    syncLibraryPathsAdd();
}

/**
 * The line under the folders when the answer checked none of them, or "" when it checked some.
 * The usual reason a server has none of them is that it sees them under another path, which a
 * path mapping fixes, so the line says that.
 *
 * @param {Array<{state?: string}>} paths
 * @param {string} server the server's name
 * @returns {string}
 */
function libraryPathsSummary(paths, server) {
    if (paths.every(function (entry) { return entry.state === "unknown"; })) {
        return server + " did not answer, so no folder is checked.";
    }
    if (paths.every(function (entry) { return entry.state === "holds none"; })) {
        return server + " has none of these folders, usually because it sees them under another path, such as /data/movies inside Docker. Map that path with Manage Path Mappings in the connection's menu.";
    }
    return "";
}

/**
 * Builds the choice card of one library path, the card the path dialog uses for a server.
 *
 * @param {{path?: string, state?: string, reason?: string, library?: string}} entry
 * @returns {HTMLLabelElement}
 */
function libraryPathChoice(entry) {
    const path = String(entry.path || "");
    const state = String(entry.state || "");
    const library = String(entry.library || "");

    const input = document.createElement("input");
    input.type = "checkbox";
    input.name = "paths[]";
    input.value = path;
    input.checked = state === "holds" || state === "holds part";
    input.addEventListener("change", syncLibraryPathsAdd);

    const label = document.createElement("label");
    label.className = "choice-card" + (library !== "" ? " choice-card--with-desc" : "");
    label.appendChild(input);

    const body = document.createElement("span");
    body.className = "choice-card__body";
    const title = document.createElement("span");
    title.className = "choice-card__title";
    title.innerHTML = pathHtml(forDisplay(path));
    body.appendChild(title);

    const meta = document.createElement("span");
    meta.className = "choice-card__meta";
    if (showFolderState(meta, state, String(entry.reason || ""))) {
        body.appendChild(meta);
    }
    if (library !== "") {
        const desc = document.createElement("span");
        desc.className = "choice-card__desc";
        desc.textContent = library;
        body.appendChild(desc);
    }

    label.appendChild(body);
    return label;
}

/**
 * Adds the media server to every checked path in one save, swaps in the list the server
 * returns, and closes the dialog. A refusal keeps the step open with the server's sentence.
 *
 * @returns {Promise<void>}
 */
async function addLibraryPaths() {
    let queued = "";
    const key = libraryPathsStepKey;
    const add = /** @type {HTMLButtonElement|null} */ (document.getElementById("connection-library-paths-add"));
    const message = document.getElementById("connection-modal-message");
    const checked = Array.from(document.querySelectorAll('#connection-library-paths input[name="paths[]"]:checked'))
        .map(function (box) { return /** @type {HTMLInputElement} */ (box).value; });
    if (key === "" || checked.length === 0) {
        return;
    }

    const fields = new URLSearchParams();
    fields.set("id", key);
    checked.forEach(function (path) { fields.append("paths[]", path); });
    if (add) {
        add.disabled = true;
    }
    setModalMessage(message, "", "");

    let body = "";
    let ok = false;
    try {
        const resp = await postForm("/settings/connections/library-paths/add", fields);
        body = await resp.text();
        ok = resp.ok;
        queued = queuedReadMessage(resp);
    } catch {
        ok = false;
    }
    if (libraryPathsStepKey !== key) {
        return;
    }
    if (!ok) {
        let text = "The server could not be added to the library paths.";
        try {
            text = extractErrorMessage(JSON.parse(body), text);
        } catch {
            // The error body is not JSON, so the generic message stands.
        }
        setModalMessage(message, text, "error");
        syncLibraryPathsAdd();
        return;
    }

    const listEl = document.getElementById("connection-list");
    if (listEl) {
        listEl.innerHTML = body;
        armConnectionList(listEl);
    }
    closeModal(elements.connectionModal);
    showQueuedRead(queued);
}

registerActions({
    // The connection form's own settle. A new media server's save keeps the dialog open and
    // turns it to the Library paths step, and every other save closes it as the shared
    // settle does.
    "connections.settle-form": (element, event) => {
        const stepKey = pendingLibraryPathsKey;
        pendingLibraryPathsKey = "";
        const saved = settleModalFormRequest(
            event,
            String(element.dataset.formId || ""),
            String(element.dataset.modalId || ""),
            String(element.dataset.messageId || ""),
            stepKey !== "",
        );
        if (!saved) {
            refuseConnectionName(event);
            return;
        }
        const idField = document.getElementById("connection-id");
        savedConnectionKey = idField instanceof HTMLInputElement ? idField.value : "";
        const refresh = String(element.dataset.refreshOnSave || "");
        if (refresh !== "" && window.htmx) {
            window.htmx.trigger(refresh, "refresh");
        }
        if (stepKey !== "") {
            openLibraryPathsStep(stepKey);
        }
    },
});

/**
 * Marks Display Name when the server refused the save over the name. The answer names the
 * field, because a taken name decides the connection's permanent ID.
 *
 * @param {Event} event the form's `htmx:afterRequest`
 */
function refuseConnectionName(event) {
    const xhr = /** @type {CustomEvent} */ (event).detail?.xhr;
    let answer;
    try {
        answer = JSON.parse(String(xhr?.responseText ?? ""));
    } catch {
        return;
    }
    if (answer?.field === "name") {
        showConnectionNameRefusal(extractErrorMessage(answer, "Choose another name."));
    }
}

/**
 * Confirm and delete a connection, then swap in the list the server returns.
 *
 * Task-backed rather than a bare fetch so a refusal reports the server's own
 * sentence inside the dialog. That matters more here than for most deletes:
 * `ConnectionsController::deleteConnection` rejects a connection still assigned to a
 * library path, whether as its Servarr manager or in a path's Media Servers list, and the
 * message names which of the two, which is where to go and undo it.
 *
 * The server counts what the delete takes, and a count that fails asks nothing.
 *
 * @param {string} configKey  the connection's config.json id, which is the value the
 *        edit form posts as `_prev_id`. Never a render position.
 * @param {string} name
 * @returns {Promise<void>}
 */
async function deleteConnection(configKey, name) {
    if (configKey === "") {
        return;
    }

    const data = await connectionData(configKey);
    if (!data) {
        return;
    }

    let swapHtml = "";

    const res = await confirmAsk({
        title: "Delete Connection",
        variant: "danger",
        okLabel: "Delete",
        okVariant: "danger",
        message: deleteConnectionMessage(name),
        detail: String(data.stays_after_deletion),
        listLabel: "What is deleted:",
        list: data.deleted.map(String),
        task: {
            submit: async function () {
                const resp = await postForm("/settings/connections/delete", {_prev_id: configKey});
                // Success answers with the re-rendered list partial (HTML);
                // failure with a JSON {ok:false,error} body and a 4xx.
                const body = await resp.text().catch(function () {
                    return "";
                });
                if (!resp.ok) {
                    let message = "Delete failed.";
                    try {
                        message = extractErrorMessage(JSON.parse(body), message);
                    } catch {
                        // The error body is not JSON, so the generic message stands.
                    }
                    return {ok: false, error: message};
                }
                swapHtml = body;
                return {ok: true};
            },
        },
    });

    if (!res.confirmed) {
        return;
    }

    const listEl = document.getElementById("connection-list");
    if (!listEl) {
        return;
    }
    listEl.innerHTML = swapHtml;
    armConnectionList(/** @type {HTMLElement} */ (listEl));
}

/**
 * What the server says deleting the connection and clearing its data take. A count that fails
 * says why and answers null, so nothing is asked.
 *
 * @param {string} configKey
 * @returns {Promise<any>}
 */
async function connectionData(configKey) {
    const counted = await requestJson("/settings/connections/data?id=" + encodeURIComponent(configKey));
    if (!counted.ok || !counted.data?.ok) {
        toast.error(extractErrorMessage(counted.data, "The connection's data could not be counted."));
        return null;
    }

    return counted.data;
}

/** Reads the connection list again and arms it. */
async function reloadConnectionList() {
    const listEl = document.getElementById("connection-list");
    if (!listEl) {
        return;
    }
    let resp;
    try {
        resp = await fetch("/settings/connections/list", {credentials: "same-origin"});
    } catch {
        return;
    }
    if (!resp.ok) {
        return;
    }
    listEl.innerHTML = await resp.text();
    armConnectionList(listEl);
}

/**
 * Posts one connection's id and answers as a confirm task does.
 *
 * @param {string} url
 * @param {string} configKey
 * @param {string} failed what to say when the server gives no reason
 * @param {Record<string, string>} [more] further form fields
 */
async function postConnection(url, configKey, failed, more = {}) {
    const resp = await requestJson(url, {form: {...more, id: configKey}});

    return resp.ok && resp.data?.ok
        ? {ok: true, message: String(resp.data.message || "")}
        : {ok: false, error: extractErrorMessage(resp.data, failed)};
}

/**
 * Confirms and clears what a connection stored. A task clears it, and the row shows how far it is.
 *
 * @param {string} configKey
 * @param {string} name
 * @returns {Promise<void>}
 */
async function clearConnectionData(configKey, name) {
    const data = configKey === "" ? null : await connectionData(configKey);
    if (!data) {
        return;
    }
    if (data.cleared.length === 0 && !data.missing) {
        toast.info((name || "This connection") + " holds no data.");
        return;
    }

    let message = "";
    const res = await confirmAsk({
        title: "Clear Data",
        variant: "danger",
        okLabel: "Clear Data",
        okVariant: "danger",
        message: name !== "" ? 'Clear the data "' + name + '" supplied?' : "Clear the data this connection supplied?",
        detail: data.cleared.length === 0 ? "It holds no data anymore." : String(data.stays_after_clear),
        listLabel: "What is deleted:",
        list: data.cleared.map(String),
        task: {
            submit: async function () {
                const cleared = await postConnection("/settings/connections/clear-data", configKey, "The data was not cleared.");
                message = cleared.message || "";
                return cleared;
            },
        },
    });
    if (!res.confirmed) {
        return;
    }
    if (message !== "") {
        toast.success(message);
    }
    await reloadConnectionList();
}

/**
 * Offers Clear Data for a connection that answers as another server than its data came from.
 * It may open by itself after a save, so it focuses Decide Later. Closing it leaves the row saying so.
 *
 * @param {HTMLElement} card
 * @returns {Promise<void>}
 */
async function offerClearForChangedServer(card) {
    const configKey = connectionKeyForCard(card);
    const nameElement = /** @type {HTMLElement|null} */ (card.querySelector(".connection-row-name"));
    const name = nameElement?.dataset.connName || "This connection";
    const data = await connectionData(configKey);
    if (!data) {
        return;
    }

    const res = await confirmAsk({
        title: "Another " + data.service + " Server Answers",
        variant: "danger",
        okLabel: "Clear Data",
        okVariant: "danger",
        cancelLabel: "Decide Later",
        initialFocus: "cancel",
        altOk: {label: "Keep Data", runsTask: true},
        message: name + " now reaches a different " + data.service + " server.",
        detail: data.details === ""
            ? "Tabularr holds no titles from the earlier server."
            : "Tabularr still holds what the earlier server supplied for " + data.details
                + ". Clear it when this server holds another library. Keep it when you reinstalled the server you had."
                + " Until you choose, nothing syncs from this server and nothing changes on it.",
        task: {
            submit: async function (_requestId, state) {
                return state.choice === "alt"
                    ? postConnection("/settings/connections/keep-data", configKey, "The choice was not saved.")
                    : postConnection("/settings/connections/clear-data", configKey, "The data was not cleared.");
            },
        },
    });
    if (res.choice !== "cancel") {
        await reloadConnectionList();
    }
}

/**
 * Offers to forget what the app keeps about a server the connection reached before the one it
 * answers as now, one server at a time. Nothing on any server changes.
 *
 * @param {string} configKey
 * @param {string} name
 * @returns {Promise<void>}
 */
async function forgetEarlierServer(configKey, name) {
    const read = await requestJson("/settings/connections/earlier-servers?id=" + encodeURIComponent(configKey));
    const data = read.data;
    if (!read.ok || !data?.ok) {
        toast.error(extractErrorMessage(data, "The earlier servers could not be read."));
        return;
    }
    if (data.servers.length === 0) {
        toast.info(name + " keeps nothing about another server.");
        return;
    }
    for (const server of data.servers) {
        const parts = [];
        if (server.locks > 0) {
            parts.push(countText(server.locks, "locked field", "locked fields"));
        }
        if (server.order_changes > 0) {
            parts.push(countText(server.order_changes, "episode order", "episode orders"));
        }
        if (server.saves > 0) {
            parts.push(countText(server.saves, "watch history save", "watch history saves"));
        }
        if (server.write_log) {
            parts.push("a record of watch history writes");
        }
        if (server.cursor) {
            parts.push("a Get Recent Changes from Managers and Servers cursor");
        }
        const res = await confirmAsk({
            title: "Forget Earlier Server",
            variant: "danger",
            okLabel: "Forget",
            okVariant: "danger",
            initialFocus: "cancel",
            message: "This forgets what Tabularr keeps about server " + server.server_id + ", which " + name
                + " reached before: " + joinedList(parts) + ". Nothing on any server changes.",
            detail: "Forget a server that will not come back, such as a Plex installed anew. Undo of what was done there is then gone for good.",
            list: data.lines.map(String),
            task: {
                submit: async function () {
                    return postConnection("/settings/connections/forget-server", configKey, "The earlier server was not forgotten.", {server: server.server_id});
                },
            },
        });
        if (!res.confirmed) {
            return;
        }
        toast.success("Forgot what " + name + " kept about server " + server.server_id + ".");
    }
}

/** Reads the list again when the task that clears a connection's data ends. */
function watchClearTask() {
    window.addEventListener("task-progress-event", function (event) {
        const payload = parsePayload(/** @type {CustomEvent} */ (event).detail);
        if (String(payload?.task_key || "") === taskKey("clearConnectionData") && CLEAR_ENDED.has(String(payload?.status || ""))) {
            void reloadConnectionList();
        }
    });
    // A clear that ended while live updates were down sent its end to nobody.
    document.body.addEventListener("live-updates-opened", () => void reloadConnectionList());
}

/**
 * Asks a connection to rescan its whole library, after a confirm, because the rescan reads
 * every file it holds.
 *
 * @param {string} configKey
 * @param {string} name
 * @param {string} noun the library's plural noun, which the row's `data-conn-rescan-noun` carries
 * @returns {Promise<void>}
 */
async function rescanConnection(configKey, name, noun) {
    if (configKey === "") {
        return;
    }

    let message = "";
    const res = await confirmAsk({
        title: "Rescan All " + noun,
        okLabel: "Rescan",
        message: "Ask " + (name || "this connection") + " to rescan all " + noun + "?",
        detail: [
            {text: "It reads every file it holds, which can take a long time on a large library. Tabularr does not wait for it to finish."},
        ],
        task: {
            submit: async function () {
                const resp = await requestJson("/settings/connections/rescan", {form: {id: configKey}});
                const body = resp.data;
                if (!resp.ok || !body?.ok) {
                    return {ok: false, error: extractErrorMessage(body, "The rescan was not sent.")};
                }
                message = body.message || "";
                return {ok: true};
            },
        },
    });

    if (res.confirmed && message !== "") {
        toast.success(message);
    }
}

/** @param {HTMLElement} root */
function initConnectionActionMenus(root) {
    root.querySelectorAll(".connection-actions-combo:not(.combo-initialized)").forEach(function (element) {
        const container = /** @type {HTMLElement} */ (element);
        container.classList.add("combo-initialized");
        let config;
        try {
            config = JSON.parse(container.getAttribute("data-connection-actions") || "{}");
        } catch {
            return;
        }
        // The menu is an icon, so its field is named after the connection it acts on.
        const nameOnCard = container.closest(".connection-row")?.querySelector(".connection-row-name, [data-missing-name]");
        const connectionName = (nameOnCard instanceof HTMLElement ? nameOnCard.dataset.connName || nameOnCard.textContent || "" : "").trim();

        createComboBox({
            container: container,
            options: config.options || [],
            selectedValue: "",
            icon: config.icon || iconClasses("more-actions"),
            placeholder: "",
            ariaLabel: connectionName === "" ? "Actions" : "Actions for " + connectionName,
            closeOnSelect: true,
            checkmark: false,
            className: "combobox--icon-menu combobox--icon-menu-quiet combobox--sm",
            registryId: container.id || undefined,
            onChange: function (value) {
                const card = /** @type {HTMLElement|null} */ (container.closest(".connection-row"));
                const nameElement = card ? /** @type {HTMLElement|null} */ (card.querySelector(".connection-row-name, [data-missing-name]")) : null;
                if (value === "add-again" && card && nameElement) {
                    addConnectionAgain(connectionKeyForCard(card), nameElement.dataset);
                } else if (value === "edit" && nameElement) {
                    openConnectionModal(nameElement);
                } else if (value === "path-mappings" && card) {
                    openPathMappingModal(card);
                } else if (value === "rescan" && card) {
                    void rescanConnection(
                        connectionKeyForCard(card),
                        nameElement?.dataset.connName || nameElement?.textContent?.trim() || "",
                        nameElement?.dataset.connRescanNoun || "titles",
                    );
                } else if (value === "clear-data" && card) {
                    void clearConnectionData(
                        connectionKeyForCard(card),
                        nameElement?.dataset.connName || nameElement?.textContent?.trim() || "",
                    );
                } else if (value === "forget-server" && card) {
                    void forgetEarlierServer(
                        connectionKeyForCard(card),
                        nameElement?.dataset.connName || nameElement?.textContent?.trim() || "",
                    );
                } else if (value === "delete" && card) {
                    // Read the key off the card, not the menu: a delete keyed on a
                    // render position would delete the wrong connection the moment
                    // the list re-sorts. It is not awaited, because the reset below runs now,
                    // while the dialog is still open.
                    void deleteConnection(
                        connectionKeyForCard(card),
                        nameElement?.dataset.connName || nameElement?.textContent?.trim() || "",
                    );
                }
                if (container.id) {
                    getCombobox(container.id)?.setValue("", true);
                }
            },
        });
    });
}

/**
 * The connection details as the test endpoint wants them.
 *
 * `_prev_id` rides along so the server can read the stored key when `api_key` is blank,
 * which is what an unchanged connection posts. `api_key_cleared` says the blank is
 * deliberate, so Test reports what saving would produce.
 *
 * @returns {{type: string, name: string, address: string, port: string, ssl: boolean, base_url: string, api_key: string, api_key_cleared: string, api_key_grant: string, _prev_id: string}}
 */
function connectionFormData() {
    const apiKey = /** @type {HTMLInputElement} */ (document.getElementById("connection-api-key"));
    return {
        type: connectionTypeInput().value,
        // The answer of a connection that did not answer names it, as the monitor's does.
        name: /** @type {HTMLInputElement} */ (document.getElementById("connection-name")).value,
        address: /** @type {HTMLInputElement} */ (document.getElementById("connection-address")).value,
        port: /** @type {HTMLInputElement} */ (document.getElementById("connection-port")).value,
        ssl: /** @type {HTMLInputElement} */ (document.getElementById("connection-ssl")).checked,
        base_url: /** @type {HTMLInputElement} */ (document.getElementById("connection-base-url")).value,
        api_key: apiKey.disabled ? "" : apiKey.value,
        api_key_cleared: /** @type {HTMLInputElement} */ (document.getElementById("connection-api-key-cleared")).value,
        api_key_grant: apiKey.disabled ? "" : currentGrant(),
        _prev_id: /** @type {HTMLInputElement} */ (document.getElementById("connection-edit-index")).value,
    };
}

/**
 * Writes an address, a port and Use SSL that a found service or a sign-in supplied. The port is
 * then the user's, as one typed would be, so a later type change keeps it.
 *
 * @param {{address: string, port: number, ssl: boolean}} target
 */
function fillConnectionTarget(target) {
    /** @type {HTMLInputElement} */ (document.getElementById("connection-address")).value = target.address;
    /** @type {HTMLInputElement} */ (document.getElementById("connection-port")).value = String(target.port);
    /** @type {HTMLInputElement} */ (document.getElementById("connection-ssl")).checked = target.ssl;
    portFilledByUs = "";
    refreshStoredKeyHint();
}

/**
 * A stable string for "these connection details", so a failure acknowledged for one set
 * of details is not silently carried over to a different set.
 * @returns {string}
 */
function connectionFingerprint() {
    const data = connectionFormData();
    return [data.type, data.address, data.port, data.ssl ? "1" : "0", data.base_url, data.api_key, data.api_key_grant].join("\u0000");
}

/**
 * Ask the server whether these details reach a working service.
 * @returns {Promise<{ok: boolean, message: string}>}
 */
async function runConnectionTest() {
    let body;
    try {
        body = connectionFormData();
    } catch {
        return {ok: false, message: "Network error testing connection."};
    }
    const response = await requestJson("/settings/connections/test", {json: body});
    const data = response.data;
    if (!response.ok) {
        return {ok: false, message: response.message};
    }
    try {
        const scanRequests = document.getElementById("connection-scan-requests");
        if (scanRequests) {scanRequests.dataset.watchesFolders = data.watches_folders || "unknown";}
        refreshFolderWatchWarning();
        if (data?.ok) {fillFollowsFromTest(data.follows);}
        return {ok: Boolean(data?.ok), message: String(data?.ok ? data.message : extractErrorMessage(data, "Connection test failed."))};
    } catch {
        return {ok: false, message: "Network error testing connection."};
    }
}

/**
 * Test before the first save, and let a second click through.
 *
 * A connection that answers nothing is nearly always a typo in the address, port or API
 * key. Saving it in silence surfaces the mistake later as a library that never synced, with
 * nothing pointing back here, so testing on save catches it where it was made.
 *
 * But a failing test is not always a wrong connection: the service may simply be off
 * right now, or be a container that has not started yet, and refusing to store a
 * perfectly correct address until it answers would be worse than the problem. So the
 * refusal is once. The message says the next click will save anyway, and the
 * acknowledgment is tied to the details it was given for, so editing any of them runs the
 * test again, because a different connection is being claimed.
 *
 * Implemented on `htmx:confirm`, which HTMX fires before the request and hands an
 * `issueRequest()` to resume with, which is the hook the disable-authentication guard uses
 * on the Security settings page.
 *
 * @param {HTMLFormElement} form
 */
/** @returns {boolean} whether the save turns an edited connection's Details to Keep from Detailed to Standard */
function savingTurnsDetailedOff() {
    const field = /** @type {HTMLInputElement|null} */ (document.querySelector('#connection-details-kept-row input[name="details_kept"]'));
    return editingConnection && storedDetailsKept === "detailed" && field !== null && !field.disabled && field.value === "standard";
}

/**
 * Asks before a save that turns an edited connection's Details to Keep from Detailed to Standard,
 * saying how many rows of details it deletes. Any other save goes on without asking, and so does
 * one whose connection keeps no rows yet.
 * @returns {Promise<boolean>} whether the save goes on
 */
async function confirmDetailsDeletion() {
    if (!savingTurnsDetailedOff()) {
        return true;
    }
    const id = /** @type {HTMLInputElement} */ (document.getElementById("connection-edit-index")).value;
    const response = await requestJson("/settings/connections/details-rows?id=" + encodeURIComponent(id), {headers: {"Accept": "application/json"}});
    const data = response.data;
    if (!response.ok || !data?.ok) {
        setModalMessage(document.getElementById("connection-modal-message"), extractErrorMessage(data, "The details could not be counted, so nothing was saved."), "error");
        return false;
    }
    if (Number(data.rows || 0) === 0) {
        return true;
    }
    const answer = await confirmAsk({
        title: "Keep Standard Details",
        variant: "warning",
        okLabel: "Save and Delete Details",
        okVariant: "danger",
        message: String(data.message || ""),
    });
    return answer.confirmed;
}

function wireTestOnSave(form) {
    form.addEventListener("htmx:confirm", function (event) {
        const evt = /** @type {any} */ (event);
        // The Web URL field posts its own probe from inside this form; only the save is
        // being gated. (The global hx-confirm handler bails the same way.)
        if (evt.detail?.path !== "/settings/connections/upsert") {
            return;
        }

        // A click while a save is under way, by Enter or by a button the page has not disabled
        // yet, sends nothing.
        if (saveUnderWay) {
            evt.preventDefault();
            return;
        }
        setSaveUnderWay(true);

        const fingerprint = connectionFingerprint();
        if (testFailureAcknowledgedFor === fingerprint && !savingTurnsDetailedOff()) {
            return; // already told once, so this click is the override
        }
        evt.preventDefault();

        const message = document.getElementById("connection-modal-message");

        void confirmDetailsDeletion().then(function (goOn) {
            if (!goOn) {
                setSaveUnderWay(false);
                return null;
            }
            // Already told once, so this click is the override.
            if (testFailureAcknowledgedFor === fingerprint) {
                evt.detail.issueRequest(true);
                return null;
            }
            setModalMessage(message, "Testing connection…", "pending");
            return runConnectionTest();
        }).then(function (result) {
            if (result === null) {
                return;
            }
            if (result.ok) {
                setModalMessage(message, "", "");
                evt.detail.issueRequest(true);
                return;
            }
            setSaveUnderWay(false);
            testFailureAcknowledgedFor = fingerprint;
            setModalMessage(
                message,
                result.message + " Nothing was saved. Save again to store it anyway, which helps when that program is not running yet.",
                "error",
            );
        });
    });
}

/**
 * Wires the add and edit connection dialog: its kind picker, its form, its sign-ins and its
 * buttons. The Connections page and the setup's Connections step both call it, and each opens
 * the dialog through {@link openConnectionDialog}.
 */
export function initConnectionDialog() {
    installFillGuard();
    const nameInput = /** @type {HTMLInputElement} */ (document.getElementById("connection-name"));
    const idInput = /** @type {HTMLInputElement} */ (document.getElementById("connection-id"));
    nameInput.addEventListener("input", function () {
        if (!editingConnection) {
            idInput.value = connectionIdFromName(nameInput.value);
        }
        if (nameInput.classList.contains("is-invalid")) {
            clearConnectionNameRefusal();
            setModalMessage(document.getElementById("connection-modal-message"), "", "");
        }
    });

    connectionModalIconHtml = document.getElementById("connection-modal-mark")?.innerHTML || "";
    const pickerRoot = document.getElementById("connection-kind-picker");
    kindPicker = pickerRoot ? createKindPicker(pickerRoot, {onChoose: openFormForService, onPage: followKindPickerPage}) : null;
    initConnectionAutofill({
        chooseService: type => kindPicker?.select(type) || false,
        fillTarget: fillConnectionTarget,
        formData: () => ({
            ...connectionFormData(),
            web_url: /** @type {HTMLInputElement} */ (document.getElementById("connection-web-url")).value,
        }),
        serviceLabel,
        grantChanged: refreshStoredKeyHint,
        serviceLogo: type => {
            const logo = kindPicker?.choiceFor(type)?.tile.querySelector(".kind-picker-logo") || null;
            return logo ? /** @type {HTMLElement} */ (logo.cloneNode(true)) : null;
        },
    });
    document.getElementById("connection-back")?.addEventListener("click", function () {
        kindPicker?.back();
    });
    document.getElementById("connection-cancel")?.addEventListener("click", function () {
        discardSignIn();
        closeModal(elements.connectionModal);
    });

    // The scan requests combobox commits through a hidden input that fires a bubbling `change`.
    document.getElementById("connection-scan-requests")?.addEventListener("change", refreshFolderWatchWarning);

    const portInput = /** @type {HTMLInputElement} */ (document.getElementById("connection-port"));
    portInput.addEventListener("input", function () {
        // From here the number is the user's, and a later type change must not take it.
        portFilledByUs = "";
    });

    const connectionForm = /** @type {HTMLFormElement} */ (document.getElementById("connection-form"));
    wireTestOnSave(connectionForm);
    connectionForm.addEventListener("htmx:beforeRequest", function (event) {
        const evt = /** @type {any} */ (event);
        if (evt.detail?.requestConfig?.path !== "/settings/connections/upsert") {
            return;
        }
        // Captured here rather than after the response: by then the dialog has been reset
        // and `editingConnection` says nothing about the request that just finished.
        justCreatedConnectionKey = editingConnection
            ? ""
            : /** @type {HTMLInputElement} */ (document.getElementById("connection-id")).value.trim();
    });
    connectionForm.addEventListener("htmx:afterRequest", function (event) {
        const evt = /** @type {any} */ (event);
        if (evt.detail?.requestConfig?.path !== "/settings/connections/upsert") {
            return;
        }
        // The save answered, so Save takes a click again, which a save that failed needs.
        setSaveUnderWay(false);
        if (!evt.detail?.successful) {
            justCreatedConnectionKey = "";
        }
    });
    // A save htmx halts on a field it finds invalid sends nothing and gets no answer.
    connectionForm.addEventListener("htmx:validation:halted", function () {
        setSaveUnderWay(false);
    });
    showQueuedReadsOf(connectionForm);
    connectionForm.addEventListener("connection-library-paths", function (event) {
        pendingLibraryPathsKey = String(/** @type {CustomEvent} */ (event).detail?.id || "");
    });
    document.getElementById("connection-library-paths-skip")?.addEventListener("click", function () {
        closeModal(elements.connectionModal);
    });
    document.getElementById("connection-library-paths-add")?.addEventListener("click", function () {
        void addLibraryPaths();
    });

    /** @type {HTMLElement} */ (document.getElementById("close-connection-modal")).addEventListener("click", function () {
        discardSignIn();
        closeModal(elements.connectionModal);
    });

    /** @type {HTMLButtonElement} */ (document.getElementById("connection-api-key-reveal")).addEventListener("click", function () {
        void toggleApiKeyVisibility(this);
    });

    /** @type {HTMLButtonElement} */ (document.getElementById("connection-api-key-clear")).addEventListener("click", function () {
        /** @type {HTMLInputElement} */ (document.getElementById("connection-api-key")).value = "";
        /** @type {HTMLInputElement} */ (document.getElementById("connection-api-key-cleared")).value = "1";
        refreshStoredKeyHint();
    });

    /** @type {HTMLInputElement} */ (document.getElementById("connection-api-key")).addEventListener("input", function () {
        // Typing overrides a pending Remove, so the flag goes back down and the line stops
        // promising a removal that the typed key would override anyway.
        /** @type {HTMLInputElement} */ (document.getElementById("connection-api-key-cleared")).value = "0";
        refreshStoredKeyHint();
    });

    // The address fields decide whether the stored key can still be kept, so the line
    // under the key field follows them. One listener on the form rather than four, because
    // the checkbox reports `change` and the text boxes `input`.
    ["input", "change"].forEach(function (eventName) {
        /** @type {HTMLFormElement} */ (document.getElementById("connection-form")).addEventListener(eventName, function (event) {
            const target = /** @type {HTMLElement|null} */ (event.target);
            if (target && ["connection-address", "connection-port", "connection-ssl", "connection-base-url"].includes(target.id)) {
                refreshStoredKeyHint();
            }
        });
    });

    /** @type {HTMLElement} */ (document.getElementById("test-connection-btn")).addEventListener("click", function () {
        const message = document.getElementById("connection-modal-message");
        const button = /** @type {HTMLButtonElement} */ (document.getElementById("test-connection-btn"));
        button.disabled = true;
        setModalMessage(message, "", "");

        void runConnectionTest().then(function (result) {
            button.disabled = false;
            setModalMessage(message, result.message, result.ok ? "success" : "error");
            // A test the user ran and read counts as having been told. Without this, a
            // deliberate "I know it is down, save it anyway" still cost a second click on
            // Save to get past a failure already on screen.
            testFailureAcknowledgedFor = result.ok ? null : connectionFingerprint();
        });
    });

    wireModalBackdropClose(elements.connectionModal, function () {
        discardSignIn();
        closeModal(elements.connectionModal);
    });
}

/**
 * Opens the connection dialog: on the kind picker for a new connection, or on the form of the
 * connection whose `data-conn-*` an element carries.
 *
 * @param {HTMLElement|null} element
 */
export function openConnectionDialog(element) {
    openConnectionModal(element);
}

/**
 * Opens the dialog on a new connection's form for one service, with its address filled in
 * when one is given, as the finder does for a service it found.
 *
 * @param {string} type
 * @param {{address: string, port: number, ssl: boolean}|null} target
 * @returns {boolean} whether the dialog offers the service
 */
export function openConnectionDialogFor(type, target) {
    openConnectionModal(null);
    if (!kindPicker?.select(type)) {
        return false;
    }
    if (target) {
        fillConnectionTarget(target);
    }
    return true;
}

/**
 * Opens the dialog to add a connection config.json lost, with what the app still knows of it. The
 * key is not among that, so it is entered again. The save gives the connection its data back.
 *
 * @param {string} missingKey
 * @param {DOMStringMap} ds the `data-conn-*` of its row
 */
function addConnectionAgain(missingKey, ds) {
    if (!openConnectionDialogFor(ds.connType || "", {address: ds.connAddress || "", port: Number(ds.connPort || 0), ssl: ds.connSsl === "1"})) {
        return;
    }
    /** @type {HTMLInputElement} */ (document.getElementById("connection-missing-key")).value = missingKey;
    /** @type {HTMLInputElement} */ (document.getElementById("connection-name")).value = ds.connName || "";
    /** @type {HTMLInputElement} */ (document.getElementById("connection-id")).value = missingKey === ds.connId ? missingKey : connectionIdFromName(ds.connName || "");
    /** @type {HTMLInputElement} */ (document.getElementById("connection-base-url")).value = ds.connBaseUrl || "";
    /** @type {HTMLInputElement} */ (document.getElementById("connection-web-url")).value = ds.connWebUrl || "";
    /** @type {HTMLInputElement} */ (document.getElementById("connection-enabled")).checked = ds.connEnabled !== "0";
    refreshStoredKeyHint();
}

/**
 * Opens the dialog on the connection the address names. The query is dropped from the address
 * first, so a reload shows the page as it is. A connection that is gone, and one whose data is
 * being cleared, opens nothing.
 */
function openConnectionFromAddress() {
    const url = new URL(window.location.href);
    const wanted = url.searchParams.get(EDIT_CONNECTION_PARAM);
    if (wanted === null) {
        return;
    }
    url.searchParams.delete(EDIT_CONNECTION_PARAM);
    history.replaceState(history.state, "", url.pathname + url.search + url.hash);
    const names = /** @type {NodeListOf<HTMLElement>} */ (document.querySelectorAll("#connection-list .connection-row-name"));
    const name = [...names].find(candidate => candidate.dataset.connId === wanted);
    if (name && !name.closest(".connection-row")?.querySelector("[data-connection-clearing]")) {
        openConnectionModal(name);
    }
}

export function initConnectionsPage() {
    initConnectionDialog();

    const connectionList = /** @type {HTMLElement} */ (document.getElementById("connection-list"));
    connectionList.addEventListener("click", function (event) {
        const target = /** @type {HTMLElement} */ (event.target);
        const mappingsButton = target.closest("[data-manage-path-mappings]");
        if (mappingsButton) {
            const mappingsCard = /** @type {HTMLElement|null} */ (mappingsButton.closest(".connection-row"));
            if (mappingsCard) {
                openPathMappingModal(mappingsCard);
            }
            return;
        }

        const changedCard = target.closest("[data-connection-server-changed]")?.closest(".connection-row");
        if (changedCard instanceof HTMLElement) {
            void offerClearForChangedServer(changedCard);
            return;
        }

        const nameElement = target.closest(".connection-row-name");
        if (nameElement) {
            // A row whose data is being cleared takes no edit.
            if (nameElement.closest(".connection-row")?.querySelector("[data-connection-clearing]")) {
                return;
            }
            openConnectionModal(/** @type {HTMLElement} */ (nameElement));
            return;
        }

        // The row's Edit icon button opens the same dialog the name does.
        const editButton = target.closest("[data-connection-edit]");
        if (editButton) {
            const editCard = /** @type {HTMLElement|null} */ (editButton.closest(".connection-row"));
            const editName = editCard ? /** @type {HTMLElement|null} */ (editCard.querySelector(".connection-row-name")) : null;
            if (editName) {
                openConnectionModal(editName);
            }
        }
    });

    initConnectionActionMenus(connectionList);
    watchClearTask();
    void loadPathMappings();

    /** @param {*} event */
    function refreshConnectionList(event) {
        const target = /** @type {CustomEvent} */ (event).detail?.target || event.target;
        if (target !== connectionList) {
            return;
        }
        armConnectionList(connectionList);
        const savedKey = savedConnectionKey;
        savedConnectionKey = "";
        const changed = savedKey === "" ? null
            : connectionList.querySelector('.connection-row[data-conn-server-changed][data-connection-id="' + CSS.escape(savedKey) + '"]');
        if (changed instanceof HTMLElement) {
            void offerClearForChangedServer(changed);
        }
    }
    // afterSettle only: it always follows afterSwap for the same swap, and
    // listening to both fires refreshConnectionList twice per swap, which is two
    // identical forced /settings/connections/path-mappings fetches every time
    // the list re-rendered (force bypasses the in-flight dedupe by design).
    document.body.addEventListener("htmx:afterSettle", refreshConnectionList);

    /** @type {HTMLElement} */ (document.getElementById("add-connection-btn")).addEventListener("click", function () {
        openConnectionModal(null);
    });
    /** @type {HTMLElement} */ (document.getElementById("add-connection-path-mapping")).addEventListener("click", function () {
        addPathMappingRow();
    });
    /** @type {HTMLElement} */ (document.getElementById("connection-path-mapping-rows")).addEventListener("click", function (event) {
        const remove = /** @type {HTMLElement} */ (event.target).closest(".path-mapping-remove");
        if (!remove) {
            return;
        }
        const row = remove.closest(".path-mapping-row");
        const rows = document.querySelectorAll("#connection-path-mapping-rows .path-mapping-row");
        if (rows.length === 1) {
            row?.querySelectorAll("input").forEach(function (input) {
                /** @type {HTMLInputElement} */ (input).value = "";
            });
            if (row instanceof HTMLElement) {
                row.dataset.mappingPersisted = "0";
                syncPathMappingRemoveState(row);
            }
        } else {
            row?.remove();
        }
    });

    /** @type {HTMLFormElement} */ (document.getElementById("connection-path-mapping-form")).addEventListener("submit", function (event) {
        event.preventDefault();
        const form = /** @type {HTMLFormElement} */ (event.currentTarget);
        const button = /** @type {HTMLButtonElement} */ (document.getElementById("save-connection-path-mapping"));
        const message = document.getElementById("connection-path-mapping-message");
        button.disabled = true;
        setModalMessage(message, "", "");

        requestJson("/settings/connections/path-mappings/save", {form: new FormData(form)})
            .then(function (response) {
                return Promise.resolve(response.data).then(function (data) {
                    if (!response.ok || !data?.ok) {
                        throw new Error(extractErrorMessage(data, "Failed to save path mappings."));
                    }
                    return data;
                });
            })
            .then(function (data) {
                button.disabled = false;
                const key = /** @type {HTMLInputElement} */ (document.getElementById("path-mapping-connection-key")).value;
                const entry = pathMappingsByConnection.get(key);
                if (entry) {
                    // The response carries what was STORED, not what was posted: the
                    // server canonicalises each prefix and drops duplicates, so echoing
                    // the request would leave this cache disagreeing with config.json.
                    entry.mappings = Array.isArray(data.mappings) ? data.mappings : [];
                    entry.suggestions = [];
                    pathMappingsByConnection.set(key, entry);
                }
                refreshPathMappingSummaries();
                closeModal(elements.pathMappingModal);
                // The Library paths step under this dialog compared the folders through the
                // rules that were just replaced, so it asks again.
                if (key !== "" && key === libraryPathsStepKey) {
                    void loadLibraryPaths(key);
                }
            })
            .catch(function (error) {
                button.disabled = false;
                setModalMessage(message, error instanceof Error ? error.message : "Failed to save path mappings.", "error");
            });
    });

    document.getElementById("path-mapping-apply-suggestion")?.addEventListener("click", function () {
        const key = /** @type {HTMLInputElement} */ (document.getElementById("path-mapping-connection-key")).value;
        const entry = pathMappingsByConnection.get(key);
        if (!entry) {
            return;
        }
        // Filled into the fields, NOT saved: a suggestion from a sibling connection is a
        // starting point the user still has to look at and agree with. Two services on
        // one host can legitimately see different container paths.
        renderPathMappingRows(entry.suggestions);
        const box = document.getElementById("path-mapping-suggestion");
        if (box) {
            box.hidden = true;
        }
    });

    document.getElementById("test-connection-path-mappings")?.addEventListener("click", function () {
        const button = /** @type {HTMLButtonElement} */ (document.getElementById("test-connection-path-mappings"));
        const key = /** @type {HTMLInputElement} */ (document.getElementById("path-mapping-connection-key")).value;
        const message = document.getElementById("connection-path-mapping-message");
        if (key === "") {
            return;
        }
        button.disabled = true;
        setModalMessage(message, "", "");
        hidePathMappingReport();

        // The report can outlive the dialog that asked for it (it walks every rule against
        // the index, and probes the disk for the ones the index cannot answer). Rendering
        // it into whatever dialog is open by then would attribute one connection's
        // evidence to another.
        const generation = pathMappingModalGeneration;

        requestJson("/settings/connections/path-mappings/report?connection=" + encodeURIComponent(key), {headers: {"Accept": "application/json"}})
            .then(function (response) {
                return Promise.resolve(response.data).then(function (data) {
                    if (!response.ok || !data?.ok) {
                        throw new Error(extractErrorMessage(data, "Could not test these mappings."));
                    }
                    return data;
                });
            })
            .then(function (data) {
                if (generation !== pathMappingModalGeneration) {
                    return;
                }
                button.disabled = false;
                renderPathMappingReport(data);
            })
            .catch(function (error) {
                if (generation !== pathMappingModalGeneration) {
                    return;
                }
                button.disabled = false;
                setModalMessage(message, error instanceof Error ? error.message : "Could not test these mappings.", "error");
            });
    });

    document.getElementById("detect-connection-path-mappings")?.addEventListener("click", function () {
        const keyInput = /** @type {HTMLInputElement|null} */ (document.getElementById("path-mapping-connection-key"));
        if (keyInput && keyInput.value !== "") {
            void detectPathMappings(keyInput.value);
        }
    });

    document.getElementById("close-connection-path-mapping-modal")?.addEventListener("click", function () {
        closeModal(elements.pathMappingModal);
    });

    wireModalBackdropClose(elements.pathMappingModal, function () {
        closeModal(elements.pathMappingModal);
    });

    openConnectionFromAddress();
}
