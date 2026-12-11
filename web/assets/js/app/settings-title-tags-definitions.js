/**
 * The Auto Tagging and Safety policies panes of the Title Tags page: New Rule, New Policy,
 * their dialogs, and each row's menu.
 *
 * A dialog reads the row's server-rendered `data-ttag-rule-*` or `data-ttag-policy-*`
 * attributes every time it opens, and its tags from `/ui/tags/options`. Preview opens the dry
 * run of the rule in a dialog of its own, and Run Now and Delete answer with the pane. The rule
 * dialog's conditions belong to `title-tag-rule-conditions.js`.
 */

import {isolate} from "app/core";
import {registerActions} from "app/actions";
import {getCombobox} from "app/combobox";
import {confirmDialog} from "app/confirm";
import {requestJson} from "app/json-request";
import {getTokenField} from "app/token-field";
import {gateFormCommit} from "app/dialog-commit";
import {
    buildTagPicker,
    loadDialogOptions,
    openDialog,
    paneState,
    pickerOn,
    postToPane,
    registerRowMenu,
    setComboOptions,
    setComboValue,
    setDialogMessage,
    setToggle,
    setValue,
    splitIds,
} from "app/settings-title-tags-dialogs";
import {bindTitleTagRuleConditions, openTitleTagRuleConditions, showPreview} from "app/title-tag-rule-conditions";

/** The starting point of a new rule, in the shape the conditions builder writes. */
const DEFAULT_CONDITIONS = JSON.stringify([{
    id: "rule_1",
    source: "title",
    field: "kind",
    operator: "eq",
    values: ["movie"],
    connector: "and",
    enabled: true,
}], null, 4);

/**
 * Opens a dialog, then fills its tag picker once the tags are read. A failed read says so in
 * the footer, and the rest of the dialog stays usable. An edit holds Save until a field
 * changes from what the dialog then shows.
 * @param {string} modalId
 * @param {string} pickerHostId
 * @param {number[]} selected
 * @param {boolean} editing
 * @returns {Promise<void>}
 */
async function openWithTags(modalId, pickerHostId, selected, editing) {
    const modal = openDialog(modalId);
    try {
        const options = await loadDialogOptions();
        // The rule dialog lists the sends of the tags it holds after each change of them, and
        // Edit Rule names the tags among them that are archived.
        const onTagsChange = modalId !== "ttag-rule-modal" ? undefined : () => {
            loadRuleSends();
            if (editing) {
                showArchivedOutputs(options.tags);
            }
        };
        buildTagPicker(pickerHostId, "tag_ids[]", options.tags, {selected: selected, onChange: onTagsChange});
        onTagsChange?.();
    } catch (error) {
        setDialogMessage(modal, error instanceof Error ? error.message : "Could not load the tags.", "error");
    }
    gateFormCommit(modal?.querySelector("form") || null, editing);
}

/**
 * Names a dialog in its heading and keeps the heading's icon.
 * @param {HTMLElement|null} title
 * @param {string} text
 */
function setTitleText(title, text) {
    if (!title) {
        return;
    }
    const words = Array.from(title.childNodes).filter((node) => node.nodeType === Node.TEXT_NODE);
    words.forEach((node) => node.remove());
    title.append(text);
}

/** The files a new rule looks at, as `TitleTagFileScope::NEW_RULE` names them. */
const NEW_RULE_FILE_EXTENSIONS = "@video";

/**
 * Fills the File Extensions field with a stored list, its extensions and groups joined by ", ".
 * @param {string} list
 */
function setFileExtensions(list) {
    getTokenField("ttag-rule-file-extensions")?.setValues(list.split(",").map((value) => value.trim()).filter((value) => value !== ""));
}

/**
 * @param {HTMLElement|null} row the rule's row, or null for a new rule
 * @returns {Promise<void>}
 */
export function openRuleDialog(row) {
    const data = row ? row.dataset : {};
    setTitleText(document.getElementById("ttag-rule-modal-title"), row ? "Edit Auto Tagging Rule" : "New Auto Tagging Rule");
    setValue("ttag-rule-id", data.ttagRuleId || "");
    setValue("ttag-rule-name", data.ttagRuleName || "");
    setComboValue("ttag-rule-assignment", data.ttagRuleAssignment || "add_only");
    setComboValue("ttag-rule-file-match", data.ttagRuleFileMatch || "any_file");
    // A new rule looks at the video files, and a rule saved before it had the field at every file.
    setFileExtensions(row ? data.ttagRuleFileExtensions || "" : NEW_RULE_FILE_EXTENSIONS);
    openTitleTagRuleConditions(data.ttagRuleConditions || DEFAULT_CONDITIONS);
    setToggle("ttag-rule-enabled", "ttag-rule-enabled-hidden", row ? data.ttagRuleEnabled === "1" : true);

    const sends = document.getElementById("ttag-rule-sends");
    sends?.replaceChildren();
    showPreview(null);
    // Start From belongs to a new rule, and a new tag waits for a starter to name one.
    document.querySelectorAll("#ttag-rule-modal [data-ttag-rule-new-only]").forEach((node) => {
        /** @type {HTMLElement} */ (node).hidden = row !== null;
    });
    showNewTag(null);
    // A starter still being read belongs to the dialog as it was, so its answer fills nothing.
    starterPick++;
    starterTags = null;
    starterTagId = STARTER_TAG;
    newTagLabel = "";
    // An edit posts no starter, so a pick from an earlier New Rule is cleared on every opening.
    setComboValue("ttag-rule-starter", "");
    if (row === null) {
        void loadStarterOptions();
    }

    return openWithTags("ttag-rule-modal", "ttag-rule-tags", splitIds(data.ttagRuleTagIds).map(Number), row !== null);
}

/** @type {Promise<void>|null} the one read of the starter list a page makes */
let starterOptions = null;

/**
 * Fills the New Rule dialog's Start From with the starters the app ships, once a page.
 * @returns {Promise<void>}
 */
function loadStarterOptions() {
    starterOptions ??= requestJson("/partials/tags/rules/starters", {headers: {Accept: "application/json"}})
        .then((result) => {
            const starters = result.ok && Array.isArray(result.data?.data) ? result.data.data : [];
            setComboOptions("ttag-rule-starter", [
                {value: "", label: "Empty Rule"},
                ...starters.map((starter) => ({value: String(starter.id), label: String(starter.name), group: String(starter.category)})),
            ], "");
        })
        .catch(() => {
            starterOptions = null;
        });

    return starterOptions;
}

/** The id the tag picker holds for a starter's tag that the rule's Save makes. */
const STARTER_TAG = -1;

/** Counts the starter picks and dialog openings, so only the latest pick's answer fills the dialog. */
let starterPick = 0;

/** @type {import("app/tag-token-picker").TagTokenOption[]|null} the library's tags while the picker holds a starter's new or archived one */
let starterTags = null;

/** The id of the starter's tag that Save makes or brings back, while the picker holds it. */
let starterTagId = STARTER_TAG;

/** The name of the tag of a starter that Save makes, which Send to Connections lists it by, or "". */
let newTagLabel = "";

/**
 * Says under Output Tags which tag Save makes or brings back, or hides the line with null.
 * @param {string|null} label
 * @param {boolean} [archived=false]
 */
function showNewTag(label, archived) {
    const note = document.getElementById("ttag-rule-new-tag");
    if (note) {
        note.textContent = label === null ? "" : label + (archived ? " is archived. Save Rule brings it back." : " is a new tag. Save Rule makes it.");
        note.hidden = label === null;
    }
}

/**
 * Says under Output Tags which of the rule's tags are archived, because the rule keeps them and
 * gives them to no title until they are restored, or hides the line when none is.
 * @param {import("app/settings-title-tags-dialogs").TagOption[]} tags every tag, archived ones included
 */
function showArchivedOutputs(tags) {
    const note = document.getElementById("ttag-rule-new-tag");
    if (!note) {
        return;
    }
    const chosen = pickerOn("ttag-rule-tags")?.getSelected() || [];
    const labels = tags.filter((tag) => tag.archived && chosen.includes(Number(tag.id))).map((tag) => tag.label);
    note.textContent = labels.length === 0 ? ""
        : labels.length === 1 ? `${labels[0]} is archived, so this rule gives it to no title until you restore the tag from the Archived list on the Title Tags page.`
            : `${listOf(labels)} are archived, so this rule gives them to no title until you restore the tags from the Archived list on the Title Tags page.`;
    note.hidden = labels.length === 0;
}

/**
 * Joins names into one list a sentence reads, with a serial comma.
 * @param {string[]} names
 * @returns {string}
 */
function listOf(names) {
    const shown = names.map(isolate);
    return shown.length === 2 ? `${shown[0]} and ${shown[1]}` : `${shown.slice(0, -1).join(", ")}, and ${shown[shown.length - 1]}`;
}

/**
 * Fills the New Rule dialog from a starter: its name, modes, conditions, and tag. A tag the
 * library lacks joins the picker as one the rule's Save makes, and an archived one as one it
 * brings back, so picking a starter changes no tag. The rule is off and its preview shows.
 * Empty Rule drops the tag Save would make or bring back.
 * An answer that comes after a later pick, or after the dialog opened again, fills nothing.
 * @param {string} id
 * @returns {Promise<void>}
 */
export async function applyStarter(id) {
    const modal = document.getElementById("ttag-rule-modal");
    const pick = ++starterPick;
    if (!id) {
        dropStarterTag();
        return;
    }
    const result = await requestJson("/ui/tags/rules/starters/fields", {form: {id: id}, headers: {Accept: "application/json"}});
    if (pick !== starterPick) {
        return;
    }
    if (!result.ok) {
        setDialogMessage(modal, result.message || "The starter could not be read.", "error");
        return;
    }
    const starter = result.data.data;
    setValue("ttag-rule-name", starter.name);
    setComboValue("ttag-rule-assignment", starter.assignment_mode);
    setComboValue("ttag-rule-file-match", starter.file_match_mode);
    setFileExtensions(String(starter.file_extensions || ""));
    openTitleTagRuleConditions(JSON.stringify(starter.conditions.map((condition, index) => ({
        id: "rule_" + (index + 1),
        connector: "and",
        enabled: true,
        ...condition,
    })), null, 4));
    const options = await loadDialogOptions();
    if (pick !== starterPick) {
        return;
    }
    const tagId = Number(starter.tag_id) || 0;
    const archived = tagId > 0 && starter.tag_archived === true;
    const label = String(starter.tag?.label || "");
    starterTags = tagId > 0 && !archived ? null : options.tags;
    starterTagId = archived ? tagId : STARTER_TAG;
    newTagLabel = tagId === 0 ? label : "";
    const tags = tagId === 0 ? [...options.tags, {
        id: STARTER_TAG,
        label: label,
        color: String(starter.tag?.color || ""),
        icon: String(starter.tag?.icon || ""),
        archived: false,
    }] : options.tags.map((tag) => (archived && Number(tag.id) === tagId ? {...tag, archived: false} : tag));
    const pending = starterTags === null ? null : starterTagId;
    buildTagPicker("ttag-rule-tags", "tag_ids[]", tags, {selected: [tagId > 0 ? tagId : STARTER_TAG], onChange: () => {
        showNewTag(pending !== null && (pickerOn("ttag-rule-tags")?.getSelected() || []).includes(pending) ? label : null, archived);
        loadRuleSends();
    }});
    showNewTag(pending === null ? null : label, archived);
    loadRuleSends();
    setDialogMessage(modal, "");
    // A starter arrives off, with the titles it would tag shown before anything is tagged.
    setToggle("ttag-rule-enabled", "ttag-rule-enabled-hidden", false);
    document.getElementById("ttag-rule-preview-matches")?.click();
}

/**
 * Takes the starter's new or archived tag out of the rule's tags and keeps the rest, so a Save
 * after Empty Rule changes no tag.
 */
function dropStarterTag() {
    const picker = pickerOn("ttag-rule-tags");
    showNewTag(null);
    if (!picker || starterTags === null) {
        return;
    }
    const pending = starterTagId;
    picker.setOptions(starterTags.filter((tag) => !tag.archived), picker.getSelected().filter((tagId) => tagId !== pending));
    starterTags = null;
    starterTagId = STARTER_TAG;
    newTagLabel = "";
    loadRuleSends();
}

/**
 * Lists the rule dialog's Send to Connections boxes for the output tags it holds. A box the open dialog
 * shows keeps its check mark when the tags change, and a new box shows what its link does. A
 * tag of a starter that Save makes is listed by its name, because it has no id yet.
 */
export function loadRuleSends() {
    const host = document.getElementById("ttag-rule-sends");
    const htmx = /** @type {any} */ (window).htmx;
    if (!host || !htmx || typeof htmx.ajax !== "function") {
        return;
    }
    const params = new URLSearchParams();
    const selected = pickerOn("ttag-rule-tags")?.getSelected() || [];
    for (const id of selected) {
        params.append("tag_ids[]", String(id));
    }
    if (newTagLabel !== "" && selected.includes(STARTER_TAG)) {
        params.set("new_tag", newTagLabel);
    }
    if (host.querySelector('input[name="sends_shown"]')) {
        params.set("keep", "1");
        for (const box of host.querySelectorAll('input[name="sends[]"]')) {
            const input = /** @type {HTMLInputElement} */ (box);
            params.append("shown[]", input.value);
            if (input.checked && !input.disabled) {
                params.append("sends[]", input.value);
            }
        }
    }
    htmx.ajax("GET", "/partials/tags/rules/sends?" + params.toString(), {target: host, swap: "innerHTML"});
}

/**
 * @param {HTMLElement|null} row the policy's row, or null for a new policy
 * @returns {Promise<void>}
 */
export function openPolicyDialog(row) {
    const data = row ? row.dataset : {};
    const title = document.getElementById("ttag-policy-modal-title");
    if (title) {
        title.textContent = row ? "Edit Safety Policy" : "New Safety Policy";
    }
    setValue("ttag-policy-id", data.ttagPolicyId || "");
    setValue("ttag-policy-name", data.ttagPolicyName || "");
    setComboValue("ttag-policy-type", data.ttagPolicyType || "protect_destructive");
    setToggle("ttag-policy-enabled", "ttag-policy-enabled-hidden", row ? data.ttagPolicyEnabled === "1" : true);

    return openWithTags("ttag-policy-modal", "ttag-policy-tags", splitIds(data.ttagPolicyTagIds).map(Number), row !== null);
}

/**
 * @param {HTMLElement} row
 * @param {string} action
 * @returns {Promise<void>}
 */
export async function runRuleAction(row, action) {
    const id = row.dataset.ttagRuleId || "";
    const name = row.dataset.ttagRuleName || "";
    if (action === "edit") {
        await openRuleDialog(row);
    } else if (action === "preview") {
        openRulePreview(id);
    } else if (action === "run") {
        // A rule that is off runs only once it is on, so Run Now on one asks to turn it on too.
        const off = row.dataset.ttagRuleEnabled === "0";
        const confirmed = await confirmDialog({
            title: off ? "Turn On and Run Rule" : "Run Rule Now",
            message: (off ? "“" + name + "” is off. This turns it on and runs it" : "This runs “" + name + "”")
                + " against the whole library, and linked connections that get its tags from here follow at their next sync. Preview shows what it would change first.",
            variant: "warning",
            okLabel: off ? "Turn On and Run" : "Run Now",
        });
        if (confirmed) {
            void postToPane("/ui/tags/rules/run", off ? {id: id, enable: "1"} : {id: id});
        }
    } else if (action === "delete") {
        const confirmed = await confirmDialog({
            title: "Delete Rule",
            message: "This deletes “" + name + "” and takes its tags off the titles it added them to. Tags added by hand or by a connection stay. A linked connection that gets the tags from here loses them at its next sync.",
            variant: "danger",
            okLabel: "Delete",
        });
        if (confirmed) {
            void postToPane("/ui/tags/rules/delete", {id: id});
        }
    }
}

/**
 * @param {HTMLElement} row
 * @param {string} action
 * @returns {Promise<void>}
 */
export async function runPolicyAction(row, action) {
    if (action === "edit") {
        await openPolicyDialog(row);
        return;
    }
    if (action !== "delete") {
        return;
    }
    const confirmed = await confirmDialog({
        title: "Delete Policy",
        message: "Delete “" + (row.dataset.ttagPolicyName || "") + "”? The titles it protects lose that protection at once.",
        variant: "danger",
        okLabel: "Delete",
    });
    if (confirmed) {
        void postToPane("/ui/tags/policies/delete", {id: row.dataset.ttagPolicyId || ""});
    }
}

/**
 * Enable All or Disable All: every rule the pane's search matches, on every page. Turning
 * rules on asks first, with how many turn on and how many send their tags to a connection, because
 * the next Sync Title Tags run applies each one. With none to turn on it asks nothing.
 * @param {boolean} enabled
 * @returns {Promise<void>}
 */
export async function setAllRules(enabled) {
    if (enabled) {
        const search = paneState().q || "";
        const summary = await requestJson("/ui/tags/rules/enable-summary?" + new URLSearchParams({q: search}).toString(), {headers: {Accept: "application/json"}})
            .catch(() => null);
        const counted = summary?.ok && typeof summary.data?.data?.message === "string" ? summary.data.data : null;
        if (counted === null || Number(counted.rules) > 0) {
            const confirmed = await confirmDialog({
                title: "Enable All Rules",
                message: counted?.message || ((search === "" ? "This turns on every Auto Tagging rule." : "This turns on every rule that matches “" + search + "”.")
                    + " The next Sync Title Tags run applies them, and Run Now applies one at once."),
                variant: "warning",
                okLabel: "Enable All",
            });
            if (!confirmed) {
                return;
            }
        }
    }
    await postToPane("/ui/tags/rules/enabled", {enabled: enabled ? "1" : "0"});
}

/** @type {WeakSet<XMLHttpRequest>} the answers whose added rule had its preview opened */
const previewedAnswers = new WeakSet();

/**
 * Opens the dry run of a saved rule in a dialog titled with the name of the rule, which the
 * server renders into the dialog anchor of the page.
 * @param {string} id
 */
export function openRulePreview(id) {
    const htmx = /** @type {any} */ (window).htmx;
    if (htmx && typeof htmx.ajax === "function") {
        htmx.ajax("GET", "/partials/tags/rules/preview?" + new URLSearchParams({id: id}).toString(), {target: "#ctx-dialog-anchor", swap: "innerHTML"});
    }
}

/** Binds New Rule, New Policy, the Close of Preview Matches, and both row menus, once. */
export function initTitleTagDefinitions() {
    bindTitleTagRuleConditions();
    if (document.body.dataset.ttagDefinitionsBound === "1") {
        return;
    }
    document.body.dataset.ttagDefinitionsBound = "1";
    // A starter added from the page opens the preview dialog of its rule once the pane settles.
    document.body.addEventListener("htmx:afterSettle", (event) => {
        const xhr = /** @type {CustomEvent} */ (event).detail?.xhr;
        // The pane, the nav, and the cards of one answer each settle, and the dialog opens once.
        if (!(xhr instanceof XMLHttpRequest) || previewedAnswers.has(xhr)) {
            return;
        }
        previewedAnswers.add(xhr);
        const id = xhr.getResponseHeader("X-Ttag-Starter-Rule") || "";
        if (/^[1-9][0-9]*$/.test(id)) {
            openRulePreview(id);
        }
    });
    registerRowMenu("rule", (row, action) => void runRuleAction(row, action));
    registerRowMenu("policy", (row, action) => void runPolicyAction(row, action));
    document.body.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (target?.closest("[data-ttag-new-rule]")) {
            void openRuleDialog(null);
        } else if (target?.closest("[data-ttag-new-policy]")) {
            void openPolicyDialog(null);
        } else if (target?.closest("[data-ttag-run-now]")) {
            const ruleRow = /** @type {HTMLElement|null} */ (target.closest("tr[data-ttag-rule-id]"));
            if (ruleRow) {
                void runRuleAction(ruleRow, "run");
            }
        } else if (target?.closest("[data-ttag-rules-all]")) {
            void setAllRules(target.closest("[data-ttag-rules-all]")?.getAttribute("data-ttag-rules-all") === "1");
        } else if (target?.closest("[data-ttag-preview-close]")) {
            const slot = target.closest(".ttag-row-slot");
            slot?.replaceChildren();
            if (slot?.parentElement) {
                slot.parentElement.hidden = true;
            }
        }
    });
}

registerActions({
    "ttag-rule.starter": () => void applyStarter(String(getCombobox("ttag-rule-starter")?.getValue() || "")),
});
