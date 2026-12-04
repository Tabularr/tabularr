/**
 * The Extension Groups card on Settings → Scanning, which adds, edits, resets and deletes a
 * group.
 *
 * The card is a partial HTMX swaps in, so its Add and Save controls name delegated actions
 * rather than carrying a script. A script inside a swap carries a nonce the page's Content
 * Security Policy does not name and is refused. Delete and Reset are plain HTMX requests.
 *
 * Every change to a group changes the extension catalog the extension fields suggest from,
 * so a successful one forgets the fetched catalog and the next menu fetches it again.
 */

import {registerActions} from "app/actions";
import {csrfToken, csrfHeaders, postForm} from "app/csrf";
import {askWhatASaveRetires} from "app/settings-scanning";
import {forgetValueCatalog} from "app/value-catalogs";

/** The path every group request goes to, followed by a group name or nothing. */
const GROUPS_PATH = "/ui/settings/extension-groups";

/** The catalog the extension fields suggest from. */
const EXTENSION_CATALOG = "extension";

/**
 * Sends an add or an edit and puts the server's answer in place of the card.
 *
 * @param {string} url    The endpoint for this mutation.
 * @param {string} method PUT for an edit, POST for an add.
 * @param {Record<string, string>} fields The body beyond the token.
 * @returns {Promise<void>}
 */
export async function mutateExtensionGroup(url, method, fields) {
    const token = csrfToken();
    const headers = {
        // The controller answers a settings partial rather than JSON when it sees this.
        "HX-Request": "true",
    };
    const response = method === "POST"
        ? await postForm(url, new URLSearchParams(fields), headers)
        : await fetch(url, {
            method,
            headers: {
                "Content-Type": "application/x-www-form-urlencoded",
                ...csrfHeaders(token),
                ...headers,
            },
            body: new URLSearchParams({_csrf: token, ...fields}),
            credentials: "same-origin",
        });

    const html = await response.text();
    const section = document.getElementById("extension-groups-settings");
    if (!section) {
        return;
    }

    // A rejection leaves the rows alone and puts the server's alert above the table, so the
    // text being corrected stays on screen.
    if (!response.ok) {
        section.querySelector(".callout")?.remove();
        const parsed = document.createElement("div");
        parsed.innerHTML = html;
        const alert = parsed.querySelector(".callout");
        if (alert) {
            section.insertBefore(alert, section.querySelector("table"));
        }
        return;
    }

    forgetValueCatalog(EXTENSION_CATALOG);
    // The whole card is replaced, because a saved group changes its row and the badges
    // beside it, which the server renders together.
    section.outerHTML = html;
    const replaced = document.getElementById("extension-groups-settings");
    if (replaced) {
        window.htmx.process(replaced);
    }
}

/** @param {string} id @returns {string} */
function fieldValue(id) {
    const input = document.getElementById(id);

    return input instanceof HTMLInputElement ? input.value : "";
}

/** The group whose save waits for its question, so a second press asks nothing. */
let askingAbout = "";

/**
 * Saves a group's list. The rules under Indexing Scope name groups, so a list that takes indexed
 * files out of the library asks first.
 *
 * @param {string} group
 * @returns {Promise<void>}
 */
async function saveGroup(group) {
    if (askingAbout === group) {
        return;
    }
    const extensions = fieldValue(`extension-group-edit-exts-${group}`);
    askingAbout = group;
    let save = false;
    try {
        save = await askWhatASaveRetires("/ui/settings/scanning/extension-group-preview", {name: group, extensions}, "Save Extension Group");
    } finally {
        askingAbout = "";
    }
    if (save) {
        await mutateExtensionGroup(`${GROUPS_PATH}/${encodeURIComponent(group)}`, "PUT", {extensions});
    }
}

/**
 * Forgets the extension catalog after a Delete or a Reset of a group succeeds.
 * @param {Event} event the htmx:afterRequest event
 */
export function forgetCatalogAfterGroupRequest(event) {
    const detail = /** @type {CustomEvent} */ (event).detail;
    const path = detail?.requestConfig?.path;
    const verb = String(detail?.requestConfig?.verb || "").toLowerCase();
    if (detail?.successful && verb !== "get" && typeof path === "string" && path.startsWith(GROUPS_PATH)) {
        forgetValueCatalog(EXTENSION_CATALOG);
    }
}

registerActions({
    "extension-groups.save": (element) => {
        void saveGroup(String(element.dataset.group || ""));
    },
    "extension-groups.add": () => void mutateExtensionGroup(
        GROUPS_PATH,
        "POST",
        {name: fieldValue("extension-group-new-name"), extensions: fieldValue("extension-group-new-exts")},
    ),
});

document.addEventListener("htmx:afterRequest", forgetCatalogAfterGroupRequest);
