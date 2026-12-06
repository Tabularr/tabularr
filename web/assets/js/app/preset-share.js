/**
 * Share… in a builder's preset menu: the preset goes to presets.tabularr.com's form, carried in the
 * address after `#share=`, which a browser never sends. The app runs the website's checks on it first, and
 * nothing leaves until the person signs in there and presses Send.
 *
 * The website's `presets.js` reads that part as the base64url of `{v, file, description, category, license,
 * words}`, and only up to {@link MOST_FRAGMENT} characters.
 */
import {registerActions} from "app/actions";
import {calloutHtml} from "app/callout";
import {postForm} from "app/column-builder";
import {getCombobox, initComboboxAuto} from "app/combobox";
import {escapeHtml, extractErrorMessage, isolate} from "app/core";
import {focusedOpener, pushLayer} from "app/escape-layers";
import {iconHtml} from "app/icons";
import {setInlineStatus} from "app/inline-status";
import {exportReady} from "app/settings-title-tags-sets";
import {requestJson} from "app/json-request";
import {modalCloseHtml, modalHelpHtml, modalTitleHtml} from "app/modal-chrome";
import {ONLINE_PRESET_HOST} from "app/online-preset-link";
import {styleExportFields} from "app/style-builder";
import {toast} from "app/toast";

/**
 * @typedef {"column"|"filter"|"style"} Builder
 * @typedef {{passes: boolean, said: string, categories: string[], description: string, category: string, words?: string, license: string}} ShareCheck
 */

/** The website's form, which reads what comes after the `#`. */
export const SHARE_FORM = `https://${ONLINE_PRESET_HOST}/submit`;

/** The longest part after the `#` the website's form reads, `#share=` included. */
const MOST_FRAGMENT = 90_000;

/** The licenses the website takes, by its own value. */
const LICENSES = [["CC0-1.0", "CC0 1.0"], ["CC-BY-4.0", "CC BY 4.0"]];

/**
 * The longest description the website takes, which is as long as a preset's description holds in
 * Tabularr, so Share refuses only a description longer than any a preset was given.
 */
const DESCRIPTION_LENGTH = 400;

/** @type {{close: () => void, go: () => void}|null} */
let open = null;

/** Cancel, and the close button. */
export function closePresetShare() {
    open?.close();
}

/** Continue on presets.tabularr.com. */
export function continuePresetShare() {
    open?.go();
}

registerActions({
    "preset-share.close": closePresetShare,
    "preset-share.go": continuePresetShare,
    "preset-share.tag-set": () => void openTagSetShare(),
});

/**
 * Share… in Export Tag Set: the set it wrote of what is picked goes to the website's form.
 *
 * @returns {Promise<void>}
 */
export async function openTagSetShare() {
    const output = document.getElementById("ttag-set-export-json");
    const named = document.getElementById("ttag-set-export-name");
    if (!exportReady()) {
        return;
    }
    const file = output instanceof HTMLTextAreaElement ? output.value.trim() : "";
    await checkAndShow("tag_set", named instanceof HTMLInputElement ? named.value.trim() : "", file);
}

/**
 * The address of the website's form with the preset and what the person said of it after `#share=`.
 *
 * @param {{file: string, name: string, kind: string, description: string, category: string, license: string, words?: string}} said
 * @returns {string}
 */
export function shareAddress(said) {
    const data = JSON.stringify({v: 1, file: said.file, description: said.description, category: said.category, license: said.license, words: said.words ?? ""});
    return `${SHARE_FORM}#share=${base64Url(data)}`;
}

/**
 * The text's UTF-8 bytes in base64url, which an address carries as it is.
 * @param {string} text
 * @returns {string}
 */
function base64Url(text) {
    const bytes = new TextEncoder().encode(text);
    let binary = "";
    // A chunk at a time, because one call with every byte as an argument overflows the stack.
    for (let at = 0; at < bytes.length; at += 0x8000) {
        binary += String.fromCharCode(...bytes.subarray(at, at + 0x8000));
    }
    return btoa(binary).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
}

/**
 * The file Export writes of the preset a builder holds. A column preset and a filter are saved first.
 *
 * @param {Builder} type
 * @returns {Promise<{ok: boolean, data?: *}>|null}
 */
function exportRequest(type) {
    if (type === "style") {
        return postForm("/ui/media/style-presets/export", styleExportFields());
    }
    const field = document.getElementById(type + "-builder-preset-id");
    const presetId = field instanceof HTMLInputElement ? field.value.trim() : "";
    return presetId === "" ? null : postForm(`/ui/media/${type}-presets/export`, {preset_id: presetId});
}

/**
 * Share…: checks the preset the builder holds and opens the dialog that takes it to the website.
 *
 * @param {Builder} type
 * @returns {Promise<void>}
 */
export async function openPresetShare(type) {
    const request = exportRequest(type);
    if (request === null) {
        toast.warning("Save the preset before you share it.");
        return;
    }
    const exported = await request.catch(() => ({ok: false}));
    if (!exported.ok || !exported.data) {
        toast.error(extractErrorMessage(exported, "The preset could not be read for sharing."));
        return;
    }
    await checkAndShow(type, String(exported.data.name ?? ""), JSON.stringify(exported.data, null, 2));
}

/**
 * Runs the website's checks on a file on this server, and shows the dialog.
 *
 * @param {string} kind
 * @param {string} name
 * @param {string} file
 * @returns {Promise<void>}
 */
async function checkAndShow(kind, name, file) {
    const result = await requestJson("/ui/media/presets/share", {form: {type: kind, file}, headers: {"HX-Request": "true"}});
    const check = /** @type {ShareCheck|undefined} */ (result.data?.data);
    if (!result.ok || !check) {
        toast.error(result.message || "The preset could not be checked.");
        return;
    }
    showShareDialog(kind, name, file, check);
}

/**
 * @param {string} type a builder's kind, or `tag_set`
 * @param {string} name
 * @param {string} file
 * @param {ShareCheck} check
 */
function showShareDialog(type, name, file, check) {
    open?.close();
    const opener = focusedOpener();
    const backdrop = document.createElement("div");
    backdrop.className = "modal-backdrop";
    const categories = JSON.stringify({options: check.categories.map((category) => ({value: category, label: category})), value: check.categories.includes(check.category) ? check.category : (check.categories[0] ?? "")});
    const licensesHtml = LICENSES.map(([value, label]) => `<input type="radio" class="segmented-control__input" id="preset-share-license-${value}" name="preset-share-license" value="${value}"${value === check.license ? " checked" : ""}>`
        + `<label class="segmented-control__item" for="preset-share-license-${value}">${escapeHtml(label)}</label>`).join("");
    backdrop.innerHTML = `<div class="modal-content modal-size--md" role="dialog" aria-modal="true" aria-labelledby="preset-share-title">
        <div class="modal-header"><div class="modal-header__main">${modalTitleHtml(`Share ${isolate(name)}`, {icon: "share-preset", id: "preset-share-title"})}</div>
            <div class="modal-header__actions">${modalHelpHtml("preset-share")}${modalCloseHtml({action: "preset-share.close"})}</div></div>
        <div class="modal-body">
            <p class="modal-description">It goes to ${escapeHtml(ONLINE_PRESET_HOST)}, where you sign in with GitHub and send it. A person looks it over before anyone else sees it.</p>
            <div class="field"><label for="preset-share-description">Description</label>
                <textarea id="preset-share-description" class="control preset-share-description" rows="3" maxlength="${DESCRIPTION_LENGTH}">${escapeHtml(check.description)}</textarea>
                <small class="field-help">Plain text in English, up to ${DESCRIPTION_LENGTH} characters. It says what the ${type === "tag_set" ? "set" : "preset"} does.</small></div>
            <div class="preset-share-row">
                <div class="field"><label for="preset-share-category-input">Category</label><div id="preset-share-category" data-combo="${escapeHtml(categories)}"></div></div>
                <div class="field"><label id="preset-share-license-label">License</label><div class="segmented-control segmented-control--fill" role="radiogroup" aria-labelledby="preset-share-license-label">${licensesHtml}</div></div>
            </div>
            ${calloutHtml(check.said, {tone: check.passes ? "success" : "danger", icon: check.passes ? "status-success" : "error-alert", small: true})}
            <p class="preset-review-aside preset-share-note">${iconHtml("stays-private")}<span>Continue opens the website’s form in a new tab with the preset in the address after a #, which a browser never sends. Nothing leaves until you press Send there.</span></p>
            <p id="preset-share-status" role="status"></p>
        </div>
        <div class="modal-footer">
            <div class="modal-footer__actions">
                <button type="button" class="btn btn--ghost" data-action="preset-share.close">Cancel</button>
                <button type="button" class="btn btn--primary" id="preset-share-go" data-action="preset-share.go"${check.passes ? "" : " disabled"}>${iconHtml("website", "button-icon")}Continue on the Website</button>
            </div>
        </div>
    </div>`;
    document.body.appendChild(backdrop);
    initComboboxAuto();
    const close = () => {
        if (open?.close !== close) {
            return;
        }
        open = null;
        layer.release();
        backdrop.remove();
        opener?.focus();
    };
    const go = () => {
        const description = /** @type {HTMLTextAreaElement} */ (backdrop.querySelector("#preset-share-description")).value.trim();
        const license = /** @type {HTMLInputElement|null} */ (backdrop.querySelector('input[name="preset-share-license"]:checked'))?.value ?? "CC0-1.0";
        const category = String(getCombobox("preset-share-category")?.getValue() ?? "");
        const status = backdrop.querySelector("#preset-share-status");
        if (description === "") {
            setInlineStatus(status, `Say what the ${type === "tag_set" ? "set" : "preset"} does.`, {tone: "error"});
            return;
        }
        // A description the preset came with can be longer than the box lets a person type.
        if ([...description].length > DESCRIPTION_LENGTH) {
            setInlineStatus(status, "The description is too long.", {tone: "error"});
            return;
        }
        const address = shareAddress({file, name, kind: type, description, category, license, words: check.words ?? ""});
        if (address.length - SHARE_FORM.length > MOST_FRAGMENT) {
            setInlineStatus(status, "The preset is too large to carry in an address. Copy it from Export and paste it into the website’s form.", {tone: "error"});
            return;
        }
        window.open(address, "_blank", "noopener,noreferrer");
        close();
    };
    open = {close, go};
    const layer = pushLayer({element: backdrop, dismiss: close, returnFocus: opener});
    /** @type {HTMLElement|null} */ (backdrop.querySelector("#preset-share-description"))?.focus();
}
