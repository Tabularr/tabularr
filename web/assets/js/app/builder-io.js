/**
 * File-backed import and export for the column, filter, style and tracks preset builders.
 *
 * It exports the copy, the download, the filename builder and the file picker helpers the
 * import view calls, so a preset travels between installations with or without a clipboard.
 * A file or a pasted text past the import limit is refused by its size, as `app/import-limit` says.
 *
 * The download is built from the textarea on screen rather than from a second server call,
 * because the export view has already fetched the canonical payload and a fresh request
 * could ship a file that differs from what the person is looking at.
 */

import {copyText} from "app/clipboard";
import {extractErrorMessage} from "app/core";
import {iconHtml} from "app/icons";
import {importTooLarge, mostBytesOf, textBytes} from "app/import-limit";
import {setInlineStatus} from "app/inline-status";
import {toast} from "app/toast";

/** What takes the import limit in a builder's refusal, which holds a preset or a collection of them. */
const PRESET_FILE = "a preset file";

/** How long Copy to Clipboard reads Copied after a copy. */
const COPIED_MS = 2000;

/** The builders that own an import/export view. @type {readonly string[]} */
const BUILDERS = Object.freeze(["column", "filter", "style", "track"]);

/**
 * @param {string} builder
 * @returns {boolean}
 */
function isBuilder(builder) {
    return BUILDERS.includes(String(builder));
}

/** The request each builder's export view waits for. @type {Map<string, symbol>} */
const pendingExports = new Map();

/** Turns Copy and Download on once the export view holds a file. @param {string} builder */
function refreshExportButtons(builder) {
    const textarea = document.getElementById(builder + "-builder-export-textarea");
    const hasFile = !pendingExports.has(builder) && textarea instanceof HTMLTextAreaElement && textarea.value.trim() !== "";
    ["copy", "download"].forEach((name) => {
        const button = document.getElementById(`${builder}-builder-export-${name}`);
        if (button instanceof HTMLButtonElement) {
            button.disabled = !hasFile;
        }
    });
}

/**
 * Fills the export view with the file a request answers. Copy and Download wait for the file,
 * and stay off when the request fails. A later call takes the view over from an earlier one.
 *
 * @param {"column"|"filter"|"style"} builder
 * @param {() => Promise<*>} request
 * @returns {Promise<void>}
 */
export async function loadBuilderExport(builder, request) {
    const textarea = document.getElementById(builder + "-builder-export-textarea");
    if (!(textarea instanceof HTMLTextAreaElement)) {
        return;
    }
    const run = Symbol(builder);
    pendingExports.set(builder, run);
    textarea.value = "Loading…";
    refreshExportButtons(builder);
    const result = await request().catch(() => ({ok: false}));
    if (pendingExports.get(builder) !== run) {
        return;
    }
    pendingExports.delete(builder);
    textarea.value = result.ok ? JSON.stringify(result.data || result, null, 2) : "";
    // A file that holds where its preset came from says that it gives back what came in.
    const note = document.getElementById(builder + "-builder-export-note");
    if (note) {
        note.hidden = !(result.ok && result.data && typeof result.data === "object" && result.data.source);
    }
    refreshExportButtons(builder);
    if (!result.ok) {
        toast.error(extractErrorMessage(result, "Failed to export preset."));
    }
}

/**
 * Copies the export view's JSON, and Copy to Clipboard reads Copied for two seconds once it
 * is on the clipboard.
 *
 * `copyText()` falls back to the legacy copy outside a secure context, so the confirmation
 * shows on a plain HTTP address too.
 *
 * @param {"column"|"filter"|"style"|"track"} builder
 * @returns {Promise<void>}
 */
export async function copyBuilderExport(builder) {
    if (!isBuilder(builder) || pendingExports.has(builder)) {
        return;
    }
    const textarea = /** @type {HTMLTextAreaElement | null} */ (
        document.getElementById(builder + "-builder-export-textarea")
    );
    const json = textarea ? textarea.value : "";
    if (json.trim() === "" || !await copyText(json)) {
        return;
    }
    const button = document.getElementById(builder + "-builder-export-copy");
    if (!(button instanceof HTMLButtonElement) || button.disabled) {
        return;
    }
    const original = button.innerHTML;
    button.innerHTML = iconHtml("action-apply", "button-icon") + "Copied";
    button.disabled = true;
    setTimeout(() => {
        button.innerHTML = original;
        refreshExportButtons(builder);
    }, COPIED_MS);
}

/**
 * Downloads the export view's JSON as a file.
 *
 * @param {"column"|"filter"|"style"|"track"} builder
 * @returns {void}
 */
export function downloadBuilderExport(builder) {
    if (!isBuilder(builder) || pendingExports.has(builder)) {
        return;
    }
    const textarea = /** @type {HTMLTextAreaElement | null} */ (
        document.getElementById(builder + "-builder-export-textarea")
    );
    const json = textarea ? textarea.value : "";
    if (json.trim() === "") {
        return;
    }

    const url = URL.createObjectURL(new Blob([json], {type: "application/json"}));
    const link = document.createElement("a");
    link.href = url;
    link.download = builderExportFilename(builder, json);
    // Firefox only honors a programmatic click on a link that is in the document.
    document.body.appendChild(link);
    link.click();
    link.remove();
    // Revoking synchronously can beat the download off the mark in some browsers.
    setTimeout(() => URL.revokeObjectURL(url), 0);
}

/**
 * Builds a filename from the preset type and the preset's name, such as
 * `style-preset-language-flags.json`.
 *
 * The type comes from the payload, which every export carries as `preset_type`, so a file
 * saved from one builder is named for the kind of preset it holds.
 *
 * @param {string} builder
 * @param {string} json
 * @returns {string}
 */
export function builderExportFilename(builder, json) {
    let name = "";
    let type = String(builder);
    try {
        const payload = JSON.parse(json);
        if (payload && typeof payload === "object") {
            name = String(payload.name || "");
            type = String(payload.preset_type || builder) || String(builder);
        }
    } catch {
        // Not JSON, such as an error string or a half-written paste, so fall back to the
        // name the builder is showing.
    }
    if (name.trim() === "") {
        const nameInput = document.getElementById(builder + "-builder-name");
        name = nameInput instanceof HTMLInputElement ? nameInput.value : "";
    }

    const slug = slugify(name);
    const prefix = slugify(type) || String(builder);
    return slug === "" ? prefix + "-preset.json" : prefix + "-preset-" + slug + ".json";
}

/**
 * Reduces a name to lowercase ASCII separated by hyphens.
 *
 * The result is safe on every filesystem the download lands on and still readable.
 *
 * @param {string} value
 * @returns {string}
 */
function slugify(value) {
    // NFKD splits an accented letter into a base and a combining mark, and the marks are
    // dropped here. Left to the [^a-z0-9] pass below, each one would become a hyphen and
    // "Épisodes" would read as "e-pisodes". \p{M} stands in for a literal combining-mark
    // range, because a raw range of invisible characters in source is what a cp1252 round
    // trip mangles.
    return String(value || "")
        .normalize("NFKD")
        .replace(/\p{M}/gu, "")
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, "-")
        .replace(/^-+|-+$/g, "")
        .slice(0, 60)
        .replace(/-+$/, "");
}

/**
 * Why the text in a builder's import box is too large to send, or "" when it is not. Review… and
 * Import call it before they read or send the text, against the limit the file picker carries.
 *
 * @param {"column"|"filter"|"style"|"track"} builder
 * @param {string} text
 * @returns {string}
 */
export function builderImportTooLarge(builder, text) {
    return importTooLarge(textBytes(text), mostBytesOf(importFileInput(builder)), "The text in the box", PRESET_FILE);
}

/**
 * Opens the file picker for a builder's import view.
 *
 * The `change` handler is bound on first use, because the modals are static markup on every
 * page and binding at module load would wire three listeners on a page with no builder.
 *
 * @param {"column"|"filter"|"style"|"track"} builder
 * @returns {void}
 */
export function chooseBuilderImportFile(builder) {
    const picker = importFileInput(builder);
    if (!picker) {
        return;
    }
    if (picker.dataset.ioBound !== "1") {
        picker.dataset.ioBound = "1";
        picker.addEventListener("change", () => {
            const file = picker.files && picker.files[0];
            if (!file) {
                return;
            }
            const status = document.getElementById(builder + "-builder-import-status");
            const refused = importTooLarge(file.size, mostBytesOf(picker), file.name, PRESET_FILE);
            if (refused !== "") {
                setImportFileName(builder, "");
                setInlineStatus(status, refused, {tone: "error"});
                picker.value = "";
                return;
            }
            setInlineStatus(status, "");
            void file.text().then((text) => {
                const textarea = /** @type {HTMLTextAreaElement | null} */ (
                    document.getElementById(builder + "-builder-import-textarea")
                );
                if (textarea) {
                    textarea.value = text;
                }
                setImportFileName(builder, "Loaded " + file.name + ".");
            }, () => {
                setImportFileName(builder, "Could not read " + file.name + ".");
            }).finally(() => {
                // Let the same file be picked again after editing it on disk.
                picker.value = "";
            });
        });
    }
    picker.click();
}

/**
 * Clears the loaded-file note and the picker's selection.
 *
 * The import view calls it on every open, so a file from an earlier import never appears to
 * describe an empty box.
 *
 * @param {"column"|"filter"|"style"|"track"} builder
 * @returns {void}
 */
export function resetBuilderImportFile(builder) {
    const picker = importFileInput(builder);
    if (picker) {
        picker.value = "";
    }
    setImportFileName(builder, "");
}

/**
 * @param {string} builder
 * @returns {HTMLInputElement | null}
 */
function importFileInput(builder) {
    if (!isBuilder(builder)) {
        return null;
    }
    const picker = document.getElementById(builder + "-builder-import-file");
    return picker instanceof HTMLInputElement ? picker : null;
}

/**
 * @param {string} builder
 * @param {string} text
 * @returns {void}
 */
function setImportFileName(builder, text) {
    const label = document.getElementById(builder + "-builder-import-file-name");
    if (label) {
        label.textContent = text;
    }
}
