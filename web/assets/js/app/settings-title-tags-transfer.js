/**
 * The Export and Import dialogs of the Title Tags page.
 *
 * Export shows the file it hands over, for everything or for the tags picked, with Copy and
 * Download beside it. Import takes a file Tabularr exported, pasted or loaded, and answers
 * with the pane, the nav and the cards. Import takes at most the limit every Import from File
 * takes, `ImportLimit::MOST_BYTES`, which the dialog carries as `data-most-bytes`.
 */

import {requestJson} from "app/json-request";
import {getCombobox} from "app/combobox";
import {copyText} from "app/clipboard";
import {importTooLarge, mostBytesOf, textBytes} from "app/import-limit";
import {
    buildTagPicker,
    loadDialogOptions,
    openDialog,
    pickerOn,
    setComboValue,
    setDialogMessage,
    setValue,
} from "app/settings-title-tags-dialogs";

/**
 * The number of the export request whose answer may still fill the dialog. A slower answer
 * for a scope the user has left would otherwise overwrite the one on show.
 */
let exportRequest = 0;

/** @returns {string[]} the tag ids picked in the export dialog */
function exportTagIds() {
    return (pickerOn("ttag-export-tags")?.getSelected() || []).map(String);
}

/** @returns {string} the query string of what the dialog exports */
function exportQuery() {
    const scope = String(getCombobox("ttag-export-scope")?.getValue() || "all");
    const ids = scope === "selected" ? exportTagIds() : [];

    return ids.length > 0 ? "?tag_ids=" + encodeURIComponent(ids.join(",")) : "";
}

/**
 * Fetches the file for the current scope and shows it.
 * @returns {Promise<void>}
 */
export async function refreshExport() {
    const output = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("ttag-export-json"));
    const modal = document.getElementById("ttag-export-modal");
    if (!output) {
        return;
    }
    const request = ++exportRequest;
    const scope = String(getCombobox("ttag-export-scope")?.getValue() || "all");
    const field = document.getElementById("ttag-export-tags-field");
    if (field) {
        field.hidden = scope !== "selected";
    }
    if (scope === "selected" && exportTagIds().length === 0) {
        output.value = "";
        setDialogMessage(modal, "Pick at least one tag.", "error");
        return;
    }
    setDialogMessage(modal, "Building the export…");
    const response = await requestJson("/ui/tags/export" + exportQuery(), {headers: {Accept: "application/json"}});
    if (request !== exportRequest) {
        return;
    }
    if (!response.ok) {
        output.value = "";
        setDialogMessage(modal, response.message, "error");
        return;
    }
    // The endpoint answers compact JSON, and the dialog is there to be read.
    output.value = JSON.stringify(response.data, null, 2);
    setDialogMessage(modal, "");
}

/**
 * Opens Export on everything, or on the tags given.
 * @param {number[]} tagIds
 * @returns {Promise<void>}
 */
export async function openExportDialog(tagIds) {
    const scoped = tagIds.length > 0;
    setComboValue("ttag-export-scope", scoped ? "selected" : "all");
    const field = document.getElementById("ttag-export-tags-field");
    if (field) {
        field.hidden = !scoped;
    }
    const modal = openDialog("ttag-export-modal");
    try {
        const options = await loadDialogOptions();
        // An archived tag can be exported, because the file is a record.
        buildTagPicker("ttag-export-tags", "export_tag_ids[]", options.tags, {
            selected: tagIds,
            includeArchived: true,
            onChange: () => void refreshExport(),
        });
    } catch (error) {
        setDialogMessage(modal, error instanceof Error ? error.message : "Could not load the tags.", "error");
        return;
    }
    await refreshExport();
}

/** Opens Import with an empty file. */
export function openImportDialog() {
    setValue("ttag-import-json", "");
    const name = document.getElementById("ttag-import-file-name");
    if (name) {
        name.textContent = "";
    }
    openDialog("ttag-import-modal");
}

/**
 * Why an import of this many bytes is refused, or "" when it is not.
 *
 * @param {number} bytes
 * @param {string} named what the sentence starts with, such as the file's name
 * @returns {string}
 */
function importRefusal(bytes, named) {
    return importTooLarge(bytes, mostBytesOf(document.getElementById("ttag-import-modal")), named, "a tag configuration");
}

/**
 * Reads the file the import's file picker chose into the dialog. A file past the limit is
 * refused by its name and size and never read, because a box of tens of megabytes stops the tab.
 * @param {HTMLInputElement} picker
 */
function loadImportFile(picker) {
    const file = picker.files && picker.files[0];
    if (!file) {
        return;
    }
    const name = document.getElementById("ttag-import-file-name");
    const refused = importRefusal(file.size, file.name);
    if (refused !== "") {
        if (name) {
            name.textContent = "";
        }
        setDialogMessage(document.getElementById("ttag-import-modal"), refused, "error");
        picker.value = "";
        return;
    }
    file.text().then((text) => {
        setValue("ttag-import-json", text);
        if (name) {
            name.textContent = "Loaded " + file.name + ".";
        }
    }, () => {
        if (name) {
            name.textContent = "Could not read " + file.name + ".";
        }
    }).finally(() => {
        // The same file can then be chosen again after an edit.
        picker.value = "";
    });
}

/** Binds Export, Import and their controls, once, as delegated handlers. */
export function initTitleTagTransfer() {
    if (document.body.dataset.ttagTransferBound === "1") {
        return;
    }
    document.body.dataset.ttagTransferBound = "1";
    document.body.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (target?.closest("[data-ttag-export]")) {
            void openExportDialog([]);
        } else if (target?.closest("[data-ttag-import]")) {
            openImportDialog();
        } else if (target?.closest("#ttag-import-choose-file")) {
            document.getElementById("ttag-import-file")?.click();
        } else if (target?.closest("#ttag-export-copy")) {
            const output = /** @type {HTMLTextAreaElement|null} */ (document.getElementById("ttag-export-json"));
            if (output && output.value !== "") {
                // The shared helper works over plain HTTP, where the Clipboard API does not exist.
                void copyText(output.value).then((ok) => {
                    setDialogMessage(
                        document.getElementById("ttag-export-modal"),
                        ok ? "Copied to the clipboard." : "Could not copy. Select the text and copy it by hand.",
                        ok ? "success" : "error",
                    );
                });
            }
        } else if (target?.closest("#ttag-export-download")) {
            // The browser's own download saves the server's file, not a copy of the text box.
            const query = exportQuery();
            window.location.href = "/ui/tags/export" + (query === "" ? "?" : query + "&") + "download=1";
        }
    });
    // A pasted text past the limit is refused before htmx sends it.
    document.body.addEventListener("htmx:beforeRequest", (event) => {
        const form = event.target instanceof Element ? event.target.closest("#ttag-import-form") : null;
        const box = document.getElementById("ttag-import-json");
        if (!form || !(box instanceof HTMLTextAreaElement)) {
            return;
        }
        const refused = importRefusal(textBytes(box.value), "The text in the box");
        if (refused !== "") {
            event.preventDefault();
            setDialogMessage(document.getElementById("ttag-import-modal"), refused, "error");
        }
    });
    // The scope combobox's hidden input reports a choice with a bubbling change.
    document.body.addEventListener("change", (event) => {
        const target = event.target;
        if (target instanceof HTMLInputElement && target.id === "ttag-import-file") {
            loadImportFile(target);
        } else if (target instanceof Element && target.closest("#ttag-export-scope")) {
            void refreshExport();
        }
    });
}
