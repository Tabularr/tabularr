/**
 * The Delete Tag and Unlink confirms of the Title Tags page.
 *
 * The server writes each question as `app/confirm` options, in `App\Web\Presenters\TagConfirm`,
 * because it knows what a delete or an unlink takes with it. This module asks the question
 * and posts the answer. A delete and a pane unlink, of one row or of the rows selected on a
 * connection's Imported list, post with the pane's state, so the answer is the pane again,
 * which carries a refusal in its notice. The tag editor's unlink answers with the editor's
 * link section.
 */

import {registerActions} from "app/actions";
import {confirmAsk} from "app/confirm";
import {csrfToken} from "app/csrf";
import {requestJson} from "app/json-request";
import {postToPane} from "app/settings-title-tags-dialogs";
import {toast} from "app/toast";

/** The prefix of a toggle that clears one pushing link's titles there, followed by the link id. */
const CLEAR_REMOTE_TOGGLE = "clear_remote:";

/**
 * Asks to delete a tag, and deletes it on a yes. A tag something matches on cannot be
 * deleted, so its confirm names what does and its OK opens Merge Into instead.
 *
 * @param {string} tagId
 * @returns {Promise<void>}
 */
export async function confirmTagDelete(tagId) {
    const response = await requestJson("/ui/tags/delete-preview?id=" + encodeURIComponent(tagId));
    if (!response.ok) {
        toast.error(response.message || "The tag could not be loaded.");
        return;
    }
    const preview = /** @type {any} */ (response.data);
    const answer = await confirmAsk(preview.confirm);
    if (!answer.confirmed) {
        return;
    }
    if (preview.blocked) {
        openInDialogAnchor(String(preview.merge_url || ""));
        return;
    }
    const clear = Object.entries(answer.toggles)
        .filter(([name, on]) => on && name.startsWith(CLEAR_REMOTE_TOGGLE))
        .map(([name]) => name.slice(CLEAR_REMOTE_TOGGLE.length));
    void postToPane("/ui/tags/delete", {id: tagId, "clear_remote[]": clear});
}

/**
 * Asks to unlink one imported connection tag from the page's app view, and unlinks it on a yes.
 *
 * @param {string} connectionId
 * @param {string} remoteKey
 * @returns {Promise<void>}
 */
export async function confirmUnlink(connectionId, remoteKey) {
    const query = new URLSearchParams({connection_id: connectionId, remote_key: remoteKey});
    const response = await requestJson("/ui/tags/unlink-preview?" + query.toString());
    if (!response.ok) {
        toast.error(response.message || "The link could not be loaded.");
        return;
    }
    const answer = await confirmAsk(/** @type {any} */ (response.data).confirm);
    if (!answer.confirmed) {
        return;
    }
    void postToPane("/ui/tags/links/unlink", {
        connection_id: connectionId,
        remote_key: remoteKey,
        ...(answer.checkboxChecked ? {clear_remote: "1"} : {}),
    });
}

/**
 * Asks to unlink the links selected on a connection's Imported list, and unlinks them on a yes.
 * One link asks the question of its own row, and several ask it together.
 *
 * @param {string} connectionId
 * @param {string[]} mappingIds
 * @returns {Promise<void>}
 */
export async function confirmUnlinkSelected(connectionId, mappingIds) {
    if (mappingIds.length === 0) {
        return;
    }
    const query = new URLSearchParams({connection_id: connectionId});
    mappingIds.forEach((id) => query.append("mapping_ids[]", id));
    const response = await requestJson("/ui/tags/unlink-preview?" + query.toString());
    if (!response.ok) {
        toast.error(response.message || "The selected links could not be loaded.");
        return;
    }
    const answer = await confirmAsk(/** @type {any} */ (response.data).confirm);
    if (!answer.confirmed) {
        return;
    }
    void postToPane("/ui/tags/links/unlink", {
        connection_id: connectionId,
        "mapping_ids[]": mappingIds,
        ...(answer.checkboxChecked ? {clear_remote: "1"} : {}),
    });
}

/**
 * The links checked on the open pane's Imported list.
 *
 * @returns {string[]}
 */
function selectedLinkIds() {
    return Array.from(document.querySelectorAll("#ttag-pane-results input[data-ttag-select][name='mapping_ids[]']:checked"))
        .map((box) => /** @type {HTMLInputElement} */ (box).value);
}

/**
 * Asks to unlink one link in the tag editor, from the confirm the button carries, and posts
 * the unlink into the editor's link section on a yes.
 *
 * @param {HTMLElement} button
 * @returns {Promise<void>}
 */
export async function confirmEditorUnlink(button) {
    let options;
    try {
        options = JSON.parse(button.dataset.confirm || "");
    } catch {
        return;
    }
    const answer = await confirmAsk(options);
    const htmx = /** @type {any} */ (window).htmx;
    if (!answer.confirmed || !htmx || typeof htmx.ajax !== "function") {
        return;
    }
    htmx.ajax("POST", String(button.dataset.unlinkUrl || ""), {
        target: "#ttag-editor-links",
        swap: "outerHTML",
        values: {
            _csrf: csrfToken(),
            mapping_id: String(button.dataset.mappingId || ""),
            ...(answer.checkboxChecked ? {clear_remote: "1"} : {}),
        },
    });
}

/**
 * Opens a server dialog, such as Merge Into, in the page's dialog anchor.
 * @param {string} url
 */
function openInDialogAnchor(url) {
    const htmx = /** @type {any} */ (window).htmx;
    if (url !== "" && htmx && typeof htmx.ajax === "function") {
        htmx.ajax("GET", url, {target: "#ctx-dialog-anchor", swap: "innerHTML"});
    }
}

registerActions({
    "ttag.delete-tag": (element) => {
        void confirmTagDelete(String(element.dataset.tagId || ""));
    },
    "ttag.unlink-selected": (element) => {
        void confirmUnlinkSelected(String(element.dataset.connectionId || ""), selectedLinkIds());
    },
    "ttag.editor-unlink": (element) => {
        void confirmEditorUnlink(element);
    },
});
