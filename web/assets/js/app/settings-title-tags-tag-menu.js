/**
 * The menu of a tag row on the Title Tags page, and the workspace dialog it opens.
 *
 * The menu reads the row's server-rendered `data-ttag-*` attributes, which
 * `App\Web\Presenters\TagRowMenu` writes for every view that lists tags. Edit tag and Merge
 * Into open the server-rendered dialogs, Delete Tag asks through app/confirm, Export this tag
 * opens Export on that tag, and Archive and Delete Workspace answer with the pane. A workspace
 * is the Media Table opened on the tag with its own columns, styles and view. A connection's
 * Imported row is a link, so its menu also sets the link's direction and unlinks it, and its
 * answer is that connection's pane.
 */

import {confirmDialog} from "app/confirm";
import {gateFormCommit} from "app/dialog-commit";
import {
    loadDialogOptions,
    openDialog,
    postToPane,
    registerRowMenu,
    setComboOptions,
    setComboValue,
    setDialogMessage,
    setValue,
    splitIds,
} from "app/settings-title-tags-dialogs";
import {badgeHtml} from "app/badge";
import {HIDDEN_PRESETS_GROUP} from "app/preset-lists";
import {confirmTagDelete, confirmUnlink} from "app/settings-title-tags-confirms";
import {openExportDialog} from "app/settings-title-tags-transfer";

/**
 * Every style preset that is not hidden, as the media page reads it. It is a value rather than
 * a list, so a workspace saved with it picks up a preset added later.
 */
const ALL_STYLE_PRESETS = "__all__";

/**
 * Builds the workspace dialog's style checkboxes. All styles is exclusive, so while it is
 * checked the single presets are unchecked and disabled.
 * @param {Array<{id: string, label: string, hidden: boolean}>} styles
 * @param {string[]} selectedIds
 */
function fillStyleList(styles, selectedIds) {
    const container = document.getElementById("ttag-workspace-styles");
    if (!container) {
        return;
    }
    const selected = new Set(selectedIds);
    const all = selected.has(ALL_STYLE_PRESETS);
    container.replaceChildren();

    /**
     * @param {string} value
     * @param {string} text
     * @param {boolean} [hidden] whether the style is hidden from the toolbar's menu
     * @returns {HTMLInputElement}
     */
    const styleRow = (value, text, hidden = false) => {
        const label = document.createElement("label");
        const input = document.createElement("input");
        input.type = "checkbox";
        input.name = "style_preset_ids[]";
        input.value = value;
        label.append(input, document.createTextNode(text));
        if (hidden) {
            label.insertAdjacentHTML("beforeend", badgeHtml(HIDDEN_PRESETS_GROUP, {small: true}));
        }
        container.appendChild(label);
        return input;
    };

    const allInput = styleRow(ALL_STYLE_PRESETS, "All styles");
    allInput.checked = all;
    const presetInputs = styles.map((preset) => {
        const input = styleRow(preset.id, preset.label, preset.hidden);
        input.checked = !all && selected.has(preset.id);
        input.disabled = all;
        return input;
    });
    allInput.addEventListener("change", () => {
        presetInputs.forEach((input) => {
            input.disabled = allInput.checked;
            if (allInput.checked) {
                input.checked = false;
            }
        });
    });
}

/**
 * @param {HTMLElement} row
 * @returns {Promise<void>}
 */
export async function openWorkspaceDialog(row) {
    const data = row.dataset;
    const title = document.getElementById("ttag-workspace-modal-title");
    if (title) {
        title.textContent = data.ttagWorkspaceId ? "Edit Workspace" : "Create Workspace";
    }
    setValue("ttag-workspace-tag-key", data.ttagKey || "");
    setValue("ttag-workspace-id", data.ttagWorkspaceId || "");
    setValue("ttag-workspace-name", data.ttagWorkspaceName || "");
    setComboValue("ttag-workspace-view", data.ttagWorkspaceView || "flat");
    const modal = openDialog("ttag-workspace-modal");
    try {
        const options = await loadDialogOptions();
        setComboOptions(
            "ttag-workspace-column",
            [{value: "", label: "Current Columns"}].concat(options.columns.map((preset) => ({
                value: preset.id,
                label: preset.label,
                ...(preset.hidden ? {group: HIDDEN_PRESETS_GROUP} : {}),
            }))),
            data.ttagWorkspaceColumn || "",
        );
        fillStyleList(options.styles, splitIds(data.ttagWorkspaceStyles));
    } catch (error) {
        setDialogMessage(modal, error instanceof Error ? error.message : "Could not load the presets.", "error");
    }
    gateFormCommit(modal?.querySelector("form") || null, Boolean(data.ttagWorkspaceId));
}

/**
 * Loads one of the tag editor's dialogs into the dialog anchor.
 * @param {string} url
 */
function openEditorDialog(url) {
    const htmx = /** @type {any} */ (window).htmx;
    if (htmx && typeof htmx.ajax === "function") {
        htmx.ajax("GET", url, {target: "#ctx-dialog-anchor", swap: "innerHTML"});
    }
}

/**
 * @param {HTMLElement} row
 * @param {string} action
 * @returns {Promise<void>}
 */
export async function runTagAction(row, action) {
    const data = row.dataset;
    const id = data.ttagTagId || "";
    const label = data.ttagLabel || "";
    switch (action) {
        case "edit":
            openEditorDialog("/partials/tags/editor?id=" + encodeURIComponent(id));
            break;
        case "browse":
            window.location.href = data.ttagBrowseUrl || "/media";
            break;
        case "workspace":
            await openWorkspaceDialog(row);
            break;
        case "export":
            await openExportDialog([Number(id)]);
            break;
        case "merge":
            openEditorDialog("/partials/tags/editor/" + encodeURIComponent(id) + "/merge");
            break;
        case "archive":
            void postToPane("/ui/tags/archive-many", {"tag_ids[]": id, archived: "1"});
            break;
        case "workspace-delete":
            if (await confirmDialog({
                title: "Delete Workspace",
                message: "Delete the workspace of “" + label + "”? The tag and its titles stay as they are.",
                variant: "danger",
                okLabel: "Delete Workspace",
            })) {
                void postToPane("/ui/tags/workspace/delete", {workspace_id: data.ttagWorkspaceId || ""});
            }
            break;
        case "delete":
            await confirmTagDelete(id);
            break;
        default:
    }
}

/** The prefix of a link menu's direction choices, followed by the direction. */
const DIRECTION_ACTION = "direction:";

/**
 * Runs a choice from the menu of a link on a connection's Imported list: a direction or Unlink
 * acts on the link, and every other choice acts on its tag.
 *
 * @param {HTMLElement} row
 * @param {string} action
 * @returns {Promise<void>}
 */
export async function runLinkAction(row, action) {
    const data = row.dataset;
    if (action.startsWith(DIRECTION_ACTION)) {
        void postToPane("/ui/tags/links/direction-many", {
            connection_id: data.connectionId || "",
            "mapping_ids[]": [data.mappingId || ""],
            direction: action.slice(DIRECTION_ACTION.length),
        });
        return;
    }
    if (action === "unlink") {
        await confirmUnlink(data.connectionId || "", data.remoteKey || "");
        return;
    }
    await runTagAction(row, action);
}

/** Registers the menus of a tag row and of a link row. */
export function initTitleTagMenu() {
    registerRowMenu("tag", (row, action) => void runTagAction(row, action));
    registerRowMenu("link", (row, action) => void runLinkAction(row, action));
}
