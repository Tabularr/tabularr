/**
 * The editor helpers the connections, libraries, schedules and api-tokens settings pages
 * share: escaping, `slugify`, the dialog status line, opening and closing a modal, and each
 * dialog's save response. An open modal is a layer on app/escape-layers, and Escape does what
 * a click on its backdrop does. `normalizeConnectionFromServer` carries `expected_media_type`
 * and `media_server`, which the libraries page reads from a connection. `showFolderState`
 * draws a media-server folder check answer on a card, for the path dialog and the connection
 * dialog's Library paths step.
 */

import {extractErrorMessage} from "app/core";
import {registerActions} from "app/actions";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {syncModalFocus} from "app/modal-focus";
import {htmxRequestOrigin} from "app/htmx-origin";
import {setInlineStatus} from "app/inline-status";

export {escapeHtml as esc} from "app/core";

/**
 * Slugifies a value to lowercase, with each run of non-alphanumeric characters replaced by a
 * hyphen and the edges trimmed.
 * @param {*} value
 * @returns {string}
 */
export function slugify(value) {
    return String(value || "")
        .trim()
        .toLowerCase()
        .replace(/[^a-z0-9._-]+/g, "-")
        .replace(/^-+|-+$/g, "");
}

/**
 * Sets or clears a dialog's status line.
 *
 * It is the one authority for the message state the connections, libraries, schedules and
 * tag dialogs share. An empty message empties the line, which then takes no room. "success"
 * is the success tone, "pending" the neutral one, and anything else, "" included, an error.
 *
 * @param {Element|null} el   the dialog's `.inline-status` line, or null
 * @param {string} message
 * @param {string} [state=""]
 */
export function setModalMessageEl(el, message, state) {
    setInlineStatus(el, message, {tone: state === "success" ? "success" : (state === "pending" ? "" : "error")});
}

/** @type {WeakMap<HTMLElement, import("app/escape-layers").EscapeLayer>} */
const escapeLayers = new WeakMap();

/** @type {WeakMap<HTMLElement, () => void>} */
const backdropClosers = new WeakMap();

/**
 * Show a modal through the shared `[hidden]` contract.
 *
 * Removing an inline display value is deliberately part of the boundary. It
 * recovers elements closed by an older HTMX handler with `display:none`, which
 * would otherwise remain invisible after `hidden` is cleared.
 *
 * The modal goes on the Escape stack. Escape runs the modal's backdrop close when
 * one is wired, so a dialog that asks before discarding asks here too, and focus
 * returns to the control that opened it. app/modal-focus keeps Tab inside the modal while it
 * is open and makes the page behind it inert.
 *
 * @param {HTMLElement} modal
 */
export function openModal(modal) {
    modal.style.removeProperty("display");
    modal.hidden = false;
    const focused = focusedOpener();
    const opener = focused && !modal.contains(focused) ? focused : null;
    escapeLayers.set(modal, pushLayer({
        element: modal,
        dismiss: () => (backdropClosers.get(modal) ?? (() => closeModal(modal)))(),
        returnFocus: opener,
    }));
    syncModalFocus();
}

/**
 * Hide a modal through the shared `[hidden]` contract.
 *
 * Inline display state is cleared so visibility always has one authority. The page behind
 * is live again before this returns, so a caller may move the focus there at once.
 *
 * @param {HTMLElement} modal
 */
export function closeModal(modal) {
    modal.style.removeProperty("display");
    modal.hidden = true;
    escapeLayers.get(modal)?.release();
    escapeLayers.delete(modal);
    syncModalFocus();
}

/**
 * Settle a settings dialog from its own form's `htmx:afterRequest`.
 *
 * The single authority for what a modal form does with its save response, named
 * directly by the `hx-on--after-request` attribute on the library, path,
 * connection and schedule forms. Each of those carried its own inline copy of
 * this logic, and the copies were the defect, because htmx events bubble, so every
 * hx-* element nested inside a form reports its request through the form's
 * handler as well. The path dialog's live existence probe fires on each
 * keystroke, and its 200 reads there as a successful save, so the dialog closes
 * itself while the user was still typing the path.
 *
 * Hence the `formId` guard: only the form's own request settles the dialog.
 * A descendant's request is left to whatever it targeted. The origin itself
 * comes from app/htmx-origin, the one authority on who issued a request.
 *
 * @param {Event} event      the htmx:afterRequest event as delivered to the form
 * @param {string} formId    id of the form that owns this dialog
 * @param {string} modalId   id of the .modal-backdrop to close on success
 * @param {string} messageId id of the dialog status line that reports errors
 * @param {boolean} [keepOpen] leaves the dialog open on success, for a dialog that goes on
 *          to a second step after its save
 * @returns {boolean} true when this form's own submission succeeded, which is the hook
 *          for the extra work a caller needs on save (connections refresh their
 *          edit index from it).
 */
export function settleModalFormRequest(event, formId, modalId, messageId, keepOpen = false) {
    const detail = /** @type {{successful?: boolean, xhr?: {responseText?: string, status?: number}}} */ (
        /** @type {CustomEvent} */ (event).detail
    ) || {};
    const origin = htmxRequestOrigin(event);
    // getAttribute, not `.id`: a form exposes its named controls as properties of
    // itself, so the library form's `<input name="id">` is `form.id`. The DOM property
    // answers with an element and the comparison then never matches.
    if (origin === null || origin.getAttribute("id") !== formId) {
        return false;
    }

    const messageEl = document.getElementById(messageId);
    const xhr = detail.xhr;
    const status = typeof xhr?.status === "number" ? xhr.status : 0;
    const succeeded = detail.successful === true || (status >= 200 && status < 300);
    if (succeeded) {
        const modal = document.getElementById(modalId);
        if (modal instanceof HTMLElement && !keepOpen) {
            closeModal(modal);
        }
        setModalMessageEl(messageEl, "", "");
        return true;
    }

    // A failure with no JSON body, which a fatal error or a proxy error page produces,
    // otherwise leaves the dialog silent and the save looks as though it never happened.
    let text = "Save failed";
    /** @type {unknown} */
    let body = null;
    try {
        body = JSON.parse(String(detail.xhr?.responseText ?? ""));
        text = extractErrorMessage(body, text);
    } catch {
        // The error body is not JSON, so the generic message stands.
    }

    // A refusal that the line beside a field already says names that field, and a field whose
    // line says it carries `data-field-says-refusal`, so the problem is said once: this line stays
    // empty, the field takes the focus, and `field-refused` tells it, so its own line checks the
    // value again. A field without the marker leaves the refusal to this line.
    const field = body !== null && typeof body === "object" ? String(/** @type {{field?: unknown}} */ (body).field ?? "") : "";
    const control = field === "" ? null : origin.querySelector(`[name="${CSS.escape(field)}"][data-field-says-refusal]`);
    if (control instanceof HTMLElement) {
        setModalMessageEl(messageEl, "", "");
        control.focus();
        control.dispatchEvent(new CustomEvent("field-refused"));
        return false;
    }

    setModalMessageEl(messageEl, text, "error");
    return false;
}

/**
 * Wire a modal to close when its backdrop (the modal element itself) is clicked,
 * and on Escape while it is the top layer. Uses mousedown/mouseup tracking so
 * drag-to-select inside the modal content doesn't accidentally close it.
 * @param {HTMLElement} modal
 * @param {() => void} onClose
 */
export function wireModalBackdropClose(modal, onClose) {
    backdropClosers.set(modal, onClose);
    /** @type {EventTarget | null} */
    let mouseDownTarget = null;
    modal.addEventListener("mousedown", function (e) {
        mouseDownTarget = e.target;
    });
    modal.addEventListener("mouseup", function (e) {
        if (e.target === modal && mouseDownTarget === modal) {
            onClose();
        }
        mouseDownTarget = null;
    });
}

/**
 * Each media-server folder state's card text, hover text, dot and text tone. A folder the
 * server's libraries hold reads green, one they do not reads muted, and a server that did not
 * answer reads amber, so the four answers differ in color as well as in their words.
 */
const FOLDER_STATES = {
    "holds": {text: "Found", title: "A library on this server holds this folder.", dot: "", tone: "success"},
    "holds part": {text: "Partly found", title: "A library folder on this server sits inside this folder.", dot: "", tone: "success"},
    "holds none": {text: "Not found", title: "No library on this server holds any part of this folder.", dot: "state-dot--muted", tone: ""},
    "unknown": {text: "Not reachable", title: "The server did not answer.", dot: "state-dot--warning", tone: "warning"},
};

/**
 * Writes a folder check answer into a card's meta element, or empties and hides it for a
 * state the check does not name. The hover text explains the answer, and for `unknown` it is
 * the reason the server gave.
 *
 * @param {HTMLElement} meta the card's `.choice-card__meta`
 * @param {string} state `holds`, `holds part`, `holds none`, `unknown`, or "" to clear it
 * @param {string} [reason] why the server could not be asked
 * @returns {boolean} whether the element now shows an answer
 */
export function showFolderState(meta, state, reason = "") {
    const known = Object.prototype.hasOwnProperty.call(FOLDER_STATES, state);
    const entry = known ? FOLDER_STATES[/** @type {keyof typeof FOLDER_STATES} */ (state)] : null;
    meta.dataset.folderState = entry ? state : "";
    meta.classList.add("choice-card__meta--status");
    meta.classList.toggle("choice-card__meta--success", entry?.tone === "success");
    meta.classList.toggle("choice-card__meta--warning", entry?.tone === "warning");
    delete meta.dataset.tooltip;
    meta.hidden = entry === null;
    if (entry === null) {
        meta.textContent = "";
        return false;
    }
    const dot = document.createElement("span");
    dot.className = ("state-dot " + entry.dot).trim();
    dot.setAttribute("aria-hidden", "true");
    meta.replaceChildren(dot, document.createTextNode(entry.text));
    meta.dataset.tooltip = state === "unknown" && reason !== "" ? reason : entry.title;
    return true;
}

/**
 * Normalize a raw server connection object into the canonical client shape. A page carries
 * no stored key, so the shape has none. The edit dialog asks the reveal route for one.
 * @param {*} c
 * @returns {{id: string, name: string, type: string, enabled: boolean, address: string, ssl: boolean, base_url: string, web_url: string, expected_media_type: string|null, media_server: boolean}}
 */
export function normalizeConnectionFromServer(c) {
    const type = String(c?.type || "sonarr");
    return {
        id: String(c?.id || ""),
        name: String(c?.name || c?.id || ""),
        type: type,
        enabled: Boolean(c?.enabled),
        address: String(c?.address || ""),
        ssl: Boolean(c?.ssl),
        base_url: String(c?.base_url || ""),
        web_url: String(c?.web_url || ""),
        expected_media_type: c?.expected_media_type || null,
        media_server: c?.media_server === true,
    };
}

// The settings dialogs that save through a form of their own: the library, the path and the
// schedule. Each names this action instead of an `hx-on`, and carries the three element ids
// the settle needs as `data-*` attributes. The connection dialog names its own action in
// app/settings-connections, because a new media server's save goes on to a second step.
//
// `data-refresh-on-save` is the hook for the extra work a caller needs on its own save.
registerActions({
    "settings.settle-modal-form": (element, event) => {
        const saved = settleModalFormRequest(
            event,
            String(element.dataset.formId || ""),
            String(element.dataset.modalId || ""),
            String(element.dataset.messageId || ""),
        );
        const refresh = String(element.dataset.refreshOnSave || "");
        if (saved && refresh !== "") {
            window.htmx.trigger(refresh, "refresh");
        }
    },
});
