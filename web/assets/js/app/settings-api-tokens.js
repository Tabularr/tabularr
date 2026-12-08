/**
 * Manages the API tokens on the Security page: minting, revoking, and showing or copying a
 * token on demand.
 *
 * The page holds masks, never a token, so Show and Copy ask the server for one. The trigger
 * wizard of `app/trigger-wizard` mints and reveals its tokens through the helpers exported
 * here.
 *
 * A token that was created or revoked is drawn again in place from a fresh render of the page,
 * through `app/region-refresh`, so the page keeps its scroll, its other cards, and the open
 * list of revoked tokens. Each card's buttons are wired once, so a card the redraw brought is
 * wired when it arrives and a card it kept is not wired twice.
 */

import {requestJson} from "app/json-request";
import {extractErrorMessage, NOT_REACHED} from "app/core";
import {confirmDialog} from "app/confirm";
import {closeModal, openModal, wireModalBackdropClose} from "app/settings-editor-core";
import {getCombobox} from "app/combobox";
import {iconClasses, iconGlyph} from "app/icons";
import {setInlineStatus} from "app/inline-status";
import {copyTextToClipboard} from "app/clipboard";
import {toast} from "app/toast";
import {refreshRegion} from "app/region-refresh";

/** The section the token cards live in, which a created or revoked token draws again. */
const TOKEN_SECTION_ID = "api-tokens";

/** The buttons already wired, so a redraw that keeps a button never wires it twice. */
const wired = new WeakSet();

/**
 * Runs `wire` on the element unless an earlier call already did.
 *
 * @param {Element} element
 * @param {(element: Element) => void} wire
 */
function wireOnce(element, wire) {
    if (wired.has(element)) {
        return;
    }
    wired.add(element);
    wire(element);
}

// Shared helpers.

/**
 * Builds the create-token request payload from the page form.
 *
 * `pathMappings` carries the caller's own spelling of the paths, and is usually empty,
 * because most callers see the paths the server does. A row with one half filled in is
 * dropped rather than sent, because half a rule translates nothing and the server drops it
 * too.
 *
 * @param {HTMLFormElement} form
 * The Expires choice is read from the hidden input the combobox writes, which is the same
 * field a native select would have posted. An absent one sends "", and the server reads that
 * as the default rather than refusing it, so a form rendered before this field existed still
 * mints a token.
 *
 * @returns {{label: string, scopes: string[], pathMappings: Array<{remote: string, local: string}>, expires: string}}
 */
export function buildCreatePayload(form) {
    const labelInput = /** @type {HTMLInputElement|null} */ (form.querySelector("#api-token-label"));
    const label = labelInput ? labelInput.value.trim() : "";
    const scopes = Array.from(form.querySelectorAll('input[name="scopes"]:checked'))
        .map((el) => /** @type {HTMLInputElement} */ (el).value.trim())
        .filter((v) => v !== "");
    const expiresInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="expires"]'));
    const expires = expiresInput ? expiresInput.value.trim() : "";

    return {label, scopes, pathMappings: readPathMappingRows(form), expires};
}

/**
 * Reads the `{remote, local}` rows out of a mapping editor.
 *
 * The settings page's form and the wizard's own create panel share it, so the two cannot read
 * the same rows differently.
 *
 * A row with one half filled in is dropped rather than sent, because half a rule translates
 * nothing and the server rejects it.
 *
 * @param {ParentNode} root
 * @returns {Array<{remote: string, local: string}>}
 */
export function readPathMappingRows(root) {
    const remotes = Array.from(root.querySelectorAll('input[name="path_map_remote[]"]'));
    const locals = Array.from(root.querySelectorAll('input[name="path_map_local[]"]'));
    const pathMappings = [];
    for (let i = 0; i < remotes.length; i += 1) {
        const remote = /** @type {HTMLInputElement} */ (remotes[i]).value.trim();
        const localEl = locals[i];
        const local = localEl ? /** @type {HTMLInputElement} */ (localEl).value.trim() : "";
        if (remote !== "" && local !== "") {
            pathMappings.push({remote, local});
        }
    }

    return pathMappings;
}

/**
 * Appends one blank path-mapping row to a mapping editor.
 *
 * It is built here rather than rendered on the server, because the list starts empty: a new
 * token has no mapping, so the view has nothing to loop over and every row that exists was
 * asked for.
 *
 * @param {string} containerId  the rows container, from the settings form or from the wizard
 * @param {string} [remoteValue]  the caller's path a stored rule opens with
 * @param {string} [localValue]  our path a stored rule opens with
 * @param {boolean} [focus]  whether the new row takes the focus, as a row asked for does
 */
export function addPathMappingRow(containerId, remoteValue = "", localValue = "", focus = true) {
    const rows = document.getElementById(containerId);
    if (!rows) {
        return;
    }
    const row = document.createElement("div");
    row.className = "path-mapping-row";

    const remote = document.createElement("input");
    remote.type = "text";
    remote.className = "control";
    remote.name = "path_map_remote[]";
    remote.value = remoteValue;
    remote.setAttribute("aria-label", "The calling app's path");

    const arrow = document.createElement("span");
    arrow.className = "path-mapping-arrow";
    arrow.setAttribute("aria-hidden", "true");
    const arrowIcon = document.createElement("i");
    arrowIcon.className = "fa-solid fa-right-long";
    arrow.appendChild(arrowIcon);

    const local = document.createElement("input");
    local.type = "text";
    local.className = "control";
    local.name = "path_map_local[]";
    local.value = localValue;
    local.setAttribute("aria-label", "Tabularr's path");

    const remove = document.createElement("button");
    remove.type = "button";
    remove.className = "btn btn--ghost path-mapping-remove";
    remove.setAttribute("aria-label", "Remove mapping");
    const removeIcon = document.createElement("i");
    removeIcon.className = iconClasses("remove-item");
    removeIcon.setAttribute("aria-hidden", "true");
    remove.appendChild(removeIcon);
    remove.addEventListener("click", function () {
        row.remove();
    });

    row.append(remote, arrow, local, remove);
    rows.appendChild(row);
    if (focus) {
        remote.focus();
    }
}

// Page: create token (modal).

/**
 * The Expires choice the dialog opens on, matching `ApiTokenExpiry::DEFAULT`.
 *
 * It is the fallback the server applies to an absent or unreadable choice too, so a
 * disagreement here mints a token with a different life than the dialog showed rather than
 * failing.
 */
const DEFAULT_TOKEN_EXPIRY = "never";

/** @returns {HTMLElement|null} */
function createTokenModal() {
    return document.getElementById("api-token-create-modal");
}

/**
 * Puts the create dialog back to its opening state.
 *
 * Not `form.reset()`. That returns a field to its `value` attribute, and a combobox's
 * visible input has none: the widget writes its text in JavaScript. The reset emptied the
 * text while the widget went on believing it was showing its value, so the dialog reopened
 * with the Expires field blank and `setValue()` could not repair it, because it returns
 * early when the value it is handed is the value it already holds.
 *
 * Naming the fields is also what clears the mapping rows, which `form.reset()` never could:
 * they are nodes this module appended rather than values, so without this they survived every
 * reopen and stacked up.
 *
 * @param {HTMLFormElement} form
 */
function resetCreateForm(form) {
    const label = /** @type {HTMLInputElement|null} */ (form.querySelector("#api-token-label"));
    if (label) {
        label.value = "";
    }

    // Every scope is granted by default, which is what the markup ships checked.
    form.querySelectorAll('input[name="scopes"]').forEach(function (el) {
        /** @type {HTMLInputElement} */ (el).checked = true;
    });

    const expiry = getCombobox("api-token-expires");
    if (expiry) {
        expiry.setValue(DEFAULT_TOKEN_EXPIRY, true);
    }

    const mappingRows = document.getElementById("api-token-path-mappings");
    if (mappingRows) {
        mappingRows.replaceChildren();
    }
}

function openCreateTokenModal() {
    const modal = createTokenModal();
    if (!modal) {
        return;
    }
    const form = /** @type {HTMLFormElement|null} */ (document.getElementById("api-token-create-form"));
    if (form) {
        resetCreateForm(form);
    }
    setStatus(document.getElementById("api-token-create-status"), "", false);
    openModal(modal);
    const input = document.getElementById("api-token-label");
    if (input instanceof HTMLInputElement) {
        input.focus();
    }
}

function closeCreateTokenModal() {
    const modal = createTokenModal();
    if (modal) {
        closeModal(modal);
    }
}

/**
 * @param {HTMLFormElement} form
 * @param {HTMLElement|null} statusEl
 */
async function submitCreate(form, statusEl) {
    const payload = buildCreatePayload(form);
    if (payload.label === "") {
        setStatus(statusEl, "A name is required.", true);
        return;
    }
    setStatus(statusEl, "Creating…", false);

    const result = await createToken(payload.label, payload.scopes, payload.pathMappings, payload.expires);
    if (!result.ok) {
        setStatus(statusEl, result.error, true);
        return;
    }
    closeCreateTokenModal();
    if (await redrawTokens()) {
        document.getElementById("api-token-" + result.id)?.scrollIntoView({block: "nearest"});
    }
}

/**
 * Draws the token cards again from a fresh render of the page, in place, and wires the
 * buttons of every card it brought. The list of revoked tokens stays open when it was open.
 *
 * @returns {Promise<boolean>} whether the cards were drawn again
 */
async function redrawTokens() {
    const showingRevoked = document.getElementById("api-token-show-revoked")?.getAttribute("aria-expanded") === "true";
    if (!(await refreshRegion(TOKEN_SECTION_ID))) {
        toast.error("The token changed, but its card could not be drawn again. Reload the page to see it.");
        return false;
    }
    wireTokenCards();
    if (showingRevoked) {
        showRevoked(true);
    }
    return true;
}

/**
 * Posts a new token. The page form and the wizard share it.
 * @param {string} label
 * @param {string[]} [scopes]  omitted, the server grants every scope
 * @param {Array<{remote: string, local: string}>} [pathMappings]  the caller's own spelling
 *   of the paths
 * @param {string} [expires]  one of the ApiTokenExpiry values; omitted, the token never expires
 * @returns {Promise<{ok: boolean, id: string, token: string, label: string, error: string}>}
 */
export async function createToken(label, scopes, pathMappings, expires) {
    /** @type {Record<string, unknown>} */
    const body = {label: label};
    if (typeof expires === "string" && expires !== "") {
        body.expires = expires;
    }
    if (Array.isArray(scopes) && scopes.length > 0) {
        body.scopes = scopes;
    }
    if (Array.isArray(pathMappings) && pathMappings.length > 0) {
        body.path_mappings = pathMappings;
    }
    const resp = await requestJson("/ui/settings/api-tokens", {json: body});
    const json = resp.data;
    if (!resp.ok || !json || !json?.ok) {
        const message = extractErrorMessage(json, "Failed to create token.");
        return {ok: false, id: "", token: "", label: label, error: String(message)};
    }
    const model = json.data && json.data.model ? json.data.model : null;
    return {
        ok: true,
        id: String(model && model.id ? model.id : ""),
        token: String(json.data && json.data.token ? json.data.token : ""),
        label: label,
        error: "",
    };
}

/**
 * Ask the server for one token's plaintext.
 *
 * The page renders masks, so this is the only way to a real token after the mint response.
 * Nothing caches the answer: a caller that needs the token twice asks twice, and the value
 * lives no longer than the handler that used it.
 *
 * @param {string} id the token's row id
 * @returns {Promise<string>} the token, or "" when it could not be read
 */
export async function revealToken(id) {
    if (String(id).trim() === "") {
        return "";
    }
    const resp = await requestJson("/ui/settings/api-tokens/" + encodeURIComponent(id) + "/reveal", {form: {}});
    const json = resp.data;
    if (!resp.ok || !json || !json?.ok) {
        toast.error(resp.message || NOT_REACHED);
        return "";
    }
    return String(json.data && json.data.token ? json.data.token : "");
}

/**
 * @param {HTMLElement|null} el
 * @param {string} text
 * @param {boolean} isError
 */
function setStatus(el, text, isError) {
    setInlineStatus(el, text, {tone: isError ? "error" : ""});
}

// Page: show/hide the tokens that no longer authenticate.

/**
 * Shows or hides the revoked and expired token rows, which are hidden by default.
 *
 * @param {boolean} show
 */
function showRevoked(show) {
    const btn = document.getElementById("api-token-show-revoked");
    if (!btn) {
        return;
    }
    btn.setAttribute("aria-expanded", show ? "true" : "false");

    const label = btn.querySelector(".api-token-revoked-toggle-label");
    const icon = btn.querySelector(".api-token-revoked-toggle-icon");
    if (label) {
        label.textContent = show ? "Hide Revoked and Expired Tokens" : "Show Revoked and Expired Tokens";
    }
    if (icon) {
        icon.className = "fa-solid api-token-revoked-toggle-icon "
            + (show ? iconGlyph("hide-hidden") : iconGlyph("reveal-hidden"));
    }

    document.querySelectorAll(".api-token-row--hidden").forEach(function (row) {
        /** @type {HTMLElement} */ (row).hidden = !show;
    });
}

/** Wires the button that toggles the revoked and expired token rows. */
function wireRevokedToggle() {
    const btn = document.getElementById("api-token-show-revoked");
    if (!btn) {
        return;
    }
    wireOnce(btn, () => btn.addEventListener("click", function () {
        showRevoked(btn.getAttribute("aria-expanded") !== "true");
    }));
}

// Page: revoke.

/**
 * @param {string} id
 * @param {string} label
 */
async function revokeToken(id, label) {
    const ok = await confirmDialog({
        title: "Revoke API Token",
        message: label ? 'Revoke "' + label + '" API token? Any app using it stops working immediately.' : "Revoke this token?",
        variant: "danger",
        okLabel: "Revoke",
        detail: "This cannot be undone. You'll need to create a new token to restore access.",
    });
    if (!ok) {
        return;
    }
    const card = document.getElementById("api-token-" + id);
    const neighbors = activeRevokeButtons();
    const at = neighbors.findIndex((btn) => card !== null && card.contains(btn));
    const resp = await requestJson("/ui/settings/api-tokens/" + encodeURIComponent(id) + "/revoke", {json: {}});
    const json = resp.data;
    if (resp.ok && json && json?.ok) {
        await redrawTokens();
        // The revoked card left the active list, so focus goes to its nearest neighbor there.
        const remaining = activeRevokeButtons();
        const next = remaining.find((btn) => neighbors.indexOf(btn) > at)
            ?? remaining.findLast((btn) => neighbors.indexOf(btn) >= 0 && neighbors.indexOf(btn) < at)
            ?? document.getElementById("api-token-create-open");
        if (next instanceof HTMLElement) {
            next.focus();
        }
        return;
    }
    // A destructive action was confirmed, and doing nothing without a word reads as
    // success while the token keeps working, so the failure is reported.
    const message = extractErrorMessage(json, "Failed to revoke token.");
    toast.error(String(message));
}

/**
 * Flip a token reveal box between its masked and full value. The box holds a
 * `.api-token-code` (with `data-mask`, and `data-secret` only where the browser composed
 * the value itself) and a `.js-token-reveal` eye button; used by both the token cards and
 * the trigger wizard's header value.
 * @param {HTMLElement} box    The `.api-token-reveal` container.
 * @param {boolean}     reveal Whether to show the full token.
 * @param {string}      [revealedValue] The value to show, for a box that holds no secret.
 */
export function setTokenRevealed(box, reveal, revealedValue) {
    const code = box.querySelector(".api-token-code");
    if (!(code instanceof HTMLElement)) {
        return;
    }
    // `data-secret` is the wizard's, where the value is composed in the browser from a
    // token it already fetched. A token card has no secret in the DOM and passes the
    // fetched value in instead.
    const full = revealedValue !== undefined ? revealedValue : (code.dataset.secret || "");
    code.textContent = reveal ? full : (code.dataset.mask || full);
    setRevealButtonState(box, reveal);
}

/**
 * Put the eye button in its shown or hidden state.
 *
 * Separate from the text, because a card's text arrives from the server a moment later and
 * the button cannot wait for it. A button that still reads "Show token" after it was
 * pressed reads as not having worked, and the next press asks for the token again instead
 * of hiding it.
 *
 * @param {HTMLElement} box
 * @param {boolean}     reveal
 */
function setRevealButtonState(box, reveal) {
    const btn = box.querySelector(".js-token-reveal");
    if (!(btn instanceof HTMLElement)) {
        return;
    }
    btn.setAttribute("aria-pressed", reveal ? "true" : "false");
    btn.dataset.tooltip = reveal ? "Hide token" : "Show token";
    btn.setAttribute("aria-label", reveal ? "Hide token" : "Show token");
    const icon = btn.querySelector("i");
    if (icon) {
        icon.className = reveal ? iconClasses("hide-hidden") : iconClasses("reveal-hidden");
    }
}

/**
 * Wire every eye button to toggle its token reveal box.
 *
 * A box that names a token id holds no token, so showing it fetches one. Hiding it needs no
 * fetch, because the mask is in the DOM and the shown value is discarded.
 *
 * The button flips at the click and the text follows when the token lands, so each box
 * claims a ticket first and a response holds it or is dropped. Without that, a second press
 * while the first request is out reads a button that still says "Show", asks again, and the
 * two answers race to decide what the box is showing.
 */
export function wireTokenReveals() {
    document.querySelectorAll(".js-token-reveal").forEach((btn) => wireOnce(btn, () => {
        btn.addEventListener("click", function () {
            const box = btn.closest(".api-token-reveal");
            if (!(box instanceof HTMLElement)) {
                return;
            }
            const reveal = btn.getAttribute("aria-pressed") !== "true";
            const tokenId = box.dataset.tokenId || "";
            const ticket = String(Number(box.dataset.revealTicket || "0") + 1);
            box.dataset.revealTicket = ticket;

            if (!reveal || tokenId === "") {
                setTokenRevealed(box, reveal);
                return;
            }

            setRevealButtonState(box, true);
            void revealToken(tokenId).then(function (token) {
                if (box.dataset.revealTicket !== ticket) {
                    return;
                }
                setTokenRevealed(box, token !== "", token);
            });
        });
    }));
}

/** @returns {HTMLElement[]} the Revoke buttons of the active cards, in page order */
function activeRevokeButtons() {
    return /** @type {HTMLElement[]} */ (Array.from(document.querySelectorAll(".js-api-token-revoke")));
}

/** Wires the buttons of every token card that has not been wired yet. */
function wireTokenCards() {
    document.querySelectorAll(".js-api-token-revoke").forEach((btn) => wireOnce(btn, () => {
        btn.addEventListener("click", function () {
            const el = /** @type {HTMLElement} */ (btn);
            void revokeToken(el.dataset.tokenId || "", el.dataset.tokenLabel || "");
        });
    }));

    // Copy fetches the token it is about to put on the clipboard, for the same reason
    // Show does: the card holds a mask and an id, and nothing else.
    document.querySelectorAll(".js-token-copy").forEach((btn) => wireOnce(btn, () => {
        if (!(btn instanceof HTMLButtonElement)) {
            return;
        }
        btn.addEventListener("click", function () {
            const box = btn.closest(".api-token-reveal");
            const tokenId = box instanceof HTMLElement ? (box.dataset.tokenId || "") : "";
            void revealToken(tokenId).then(function (token) {
                copyTextToClipboard(btn, token);
            });
        });
    }));

    wireRevokedToggle();
    wireTokenReveals();
}

/**
 * @param {string} id
 * @param {string} event
 * @param {() => void} handler
 */
function on(id, event, handler) {
    document.getElementById(id)?.addEventListener(event, handler);
}

// Page init.

/** Registered for data-page="api-tokens". */
export function initApiTokensPage() {
    const form = /** @type {HTMLFormElement|null} */ (document.getElementById("api-token-create-form"));
    if (form) {
        const statusEl = document.getElementById("api-token-create-status");
        form.addEventListener("submit", function (e) {
            e.preventDefault();
            void submitCreate(form, statusEl);
        });
    }

    const createModal = createTokenModal();
    if (createModal) {
        on("api-token-create-open", "click", openCreateTokenModal);
        on("api-token-add-mapping", "click", () => addPathMappingRow("api-token-path-mappings"));
        on("api-token-create-close", "click", closeCreateTokenModal);
        wireModalBackdropClose(createModal, closeCreateTokenModal);
    }

    wireTokenCards();
}
